<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Security\Services\SecurityEventService;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use RuntimeException;

/**
 * Applies controlled lifecycle transitions to a tenant membership.
 *
 * The composite-key pivot is updated through the query builder because
 * Eloquent models do not natively support composite primary-key persistence.
 */
final class TenantMembershipService
{
    public function __construct(
        private readonly SecurityEventService $securityEvents,
        private readonly AuthorizationService $authorization,
    ) {
    }

    public function suspend(
        int $tenantId,
        int $userId,
        User|int|null $actor = null,
        ?string $reason = null,
    ): void {
        $this->transition($tenantId, $userId, TenantMembership::STATUS_SUSPENDED, $actor, $reason);
    }

    public function reactivate(
        int $tenantId,
        int $userId,
        User|int|null $actor = null,
        ?string $reason = null,
    ): void {
        $this->transition($tenantId, $userId, TenantMembership::STATUS_ACTIVE, $actor, $reason);
    }

    public function revoke(
        int $tenantId,
        int $userId,
        User|int|null $actor = null,
        ?string $reason = null,
    ): void {
        $this->transition($tenantId, $userId, TenantMembership::STATUS_REVOKED, $actor, $reason);
    }

    private function assertNotLastActiveTenantAdmin(int $tenantId, int $targetUserId): void
    {
        $target = User::query()->where('is_active', true)->find($targetUserId);
        if ($target === null || !$this->authorization->hasRole('tenant_admin', $target, $tenantId)) {
            return;
        }

        $otherUserIds = DB::table('tenant_memberships as tm')
            ->join('users as u', 'u.id', '=', 'tm.user_id')
            ->where('tm.tenant_id', $tenantId)
            ->where('tm.status', TenantMembership::STATUS_ACTIVE)
            ->where('u.is_active', true)
            ->where('tm.user_id', '<>', $targetUserId)
            ->orderBy('tm.user_id')
            ->pluck('tm.user_id');

        foreach ($otherUserIds as $otherUserId) {
            $other = User::query()->find((int) $otherUserId);
            if ($other !== null && $this->authorization->hasRole('tenant_admin', $other, $tenantId)) {
                return;
            }
        }

        throw new DomainException('The last active tenant administrator cannot be suspended or revoked.');
    }

    private function transition(
        int $tenantId,
        int $userId,
        string $targetStatus,
        User|int|null $actor,
        ?string $reason,
    ): void {
        if (!in_array($targetStatus, TenantMembership::STATUSES, true)) {
            throw new DomainException('Unsupported tenant membership status.');
        }

        $actorId = $actor instanceof User ? $actor->id : $actor;

        DB::transaction(function () use ($tenantId, $userId, $targetStatus, $actorId, $reason): void {
            // A tenant row is the serialization mutex for membership lifecycle
            // changes. It prevents two concurrent administrators from
            // suspending/revoking each other as the last active tenant admins.
            $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
            if ($tenant === null) {
                throw new RuntimeException('Tenant does not exist.');
            }

            $membership = DB::table('tenant_memberships')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if ($membership === null) {
                throw new RuntimeException('Tenant membership does not exist.');
            }

            $currentStatus = (string) ($membership->status ?? TenantMembership::STATUS_ACTIVE);

            if ($currentStatus === $targetStatus) {
                return;
            }

            $allowedTransitions = [
                TenantMembership::STATUS_ACTIVE => [
                    TenantMembership::STATUS_SUSPENDED,
                    TenantMembership::STATUS_REVOKED,
                ],
                TenantMembership::STATUS_SUSPENDED => [
                    TenantMembership::STATUS_ACTIVE,
                    TenantMembership::STATUS_REVOKED,
                ],
                TenantMembership::STATUS_REVOKED => [],
            ];

            if (!in_array($targetStatus, $allowedTransitions[$currentStatus] ?? [], true)) {
                throw new DomainException(
                    sprintf('Tenant membership cannot transition from "%s" to "%s".', $currentStatus, $targetStatus)
                );
            }

            if (
                $currentStatus === TenantMembership::STATUS_ACTIVE
                && in_array($targetStatus, [TenantMembership::STATUS_SUSPENDED, TenantMembership::STATUS_REVOKED], true)
            ) {
                $this->assertNotLastActiveTenantAdmin($tenantId, $userId);
            }

            DB::table('tenant_memberships')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->update([
                    'status' => $targetStatus,
                    'updated_at' => now(),
                ]);

            // Persist the security event on the same database transaction as
            // the membership state change. SecurityEventService deliberately
            // returns null when persistence fails; treating that as fatal here
            // prevents an unrecorded lifecycle transition from committing.
            $event = $this->securityEvents->log(
                'tenant.membership.status_changed',
                [
                    'tenant_id' => $tenantId,
                    'user_id' => $actorId,
                    'actor_user_id' => $actorId,
                    'member_user_id' => $userId,
                    'previous_status' => $currentStatus,
                    'new_status' => $targetStatus,
                    'reason' => $reason,
                ],
                'warning',
                'Tenant membership lifecycle state changed.',
            );

            if ($event === null) {
                throw new RuntimeException(
                    'Tenant membership transition was rolled back because its security event could not be persisted.'
                );
            }

            $member = User::query()->find($userId);
            if ($member !== null) {
                $this->authorization->clearUserCache($member);
            }
        });
    }
}
