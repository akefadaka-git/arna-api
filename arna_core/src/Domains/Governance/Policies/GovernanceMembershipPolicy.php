<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Policies;

use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService;
use MaaleArna\\Arna\\Core\\Domains\\Governance\\Models\\GovernanceBody;
use MaaleArna\\Arna\\Core\\Domains\\Governance\\Models\\GovernanceMembership;
use MaaleArna\\Arna\\Core\\Domains\\Governance\\Services\\GovernanceAuthorityGrantService;

final class GovernanceMembershipPolicy
{
    private const PERMISSION_VIEW = 'governance.body.view';
    private const PERMISSION_MANAGE = 'governance.body.manage';

    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly GovernanceAuthorityGrantService $authorityGrants,
    ) {
    }

    public function viewAny(User $user, GovernanceBody $body): bool
    {
        $tenantId = $this->tenantId();
        if ($tenantId === null || (int) $body->tenant_id !== $tenantId
            || !$this->allows($user, self::PERMISSION_VIEW, $tenantId)) {
            return false;
        }

        return !$this->isCommitteeScoped($user, $tenantId)
            || $this->hasActiveMembership($user, (int) $body->id, null, $user->hasRole('committee_chair', $tenantId));
    }

    public function view(User $user, GovernanceMembership $membership): bool
    {
        $tenantId = $this->tenantId();
        if ($tenantId === null || (int) $membership->tenant_id !== $tenantId
            || !$this->allows($user, self::PERMISSION_VIEW, $tenantId)) {
            return false;
        }

        return !$this->isCommitteeScoped($user, $tenantId)
            || $this->hasActiveMembership(
                $user,
                (int) $membership->governance_body_id,
                null,
                $user->hasRole('committee_chair', $tenantId),
            );
    }

    /**
     * Membership creation is a body-administration operation. A position-bound
     * authority grant cannot authorize a body-level create with no target
     * membership/position yet; it must not be widened into general manage.
     */
    public function create(User $user, GovernanceBody $body): bool
    {
        $tenantId = $this->tenantId();

        return $tenantId !== null
            && (int) $body->tenant_id === $tenantId
            && $this->allows($user, self::PERMISSION_MANAGE, $tenantId);
    }

    public function update(User $user, GovernanceMembership $membership): bool
    {
        $tenantId = $this->tenantId();
        if ($tenantId === null || (int) $membership->tenant_id !== $tenantId) {
            return false;
        }

        if ($this->allows($user, self::PERMISSION_MANAGE, $tenantId)) {
            return true;
        }

        if ((int) $membership->user_id === (int) $user->getKey()
            || !$user->hasRole('committee_chair', $tenantId)
            || !$this->hasActiveMembership(
                $user,
                (int) $membership->governance_body_id,
                (int) $membership->governance_position_id,
                true,
            )) {
            return false;
        }

        return $this->authorityGrants->allows(
            $user,
            $tenantId,
            (int) $membership->governance_body_id,
            (int) $membership->governance_position_id,
            'governance.membership.manage',
        );
    }

    public function delete(User $user, GovernanceMembership $membership): bool
    {
        $tenantId = $this->tenantId();

        return $tenantId !== null
            && (int) $membership->tenant_id === $tenantId
            && $this->allows($user, self::PERMISSION_MANAGE, $tenantId);
    }

    private function hasActiveMembership(
        User $user,
        int $bodyId,
        ?int $positionId,
        bool $requireChairAppointment,
    ): bool {
        $tenantId = $this->tenantId();
        if ($tenantId === null || !$user->is_active) {
            return false;
        }

        $today = now()->toDateString();
        $query = GovernanceMembership::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->getKey())
            ->where('governance_body_id', $bodyId)
            ->where('status', 'active')
            ->whereDate('start_date', '<=', $today)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $today));

        if ($positionId !== null) {
            $query->where('governance_position_id', $positionId);
        }

        if ($requireChairAppointment) {
            $query->whereNotNull('governance_appointment_id')
                ->whereHas('appointment', function ($q) use ($today): void {
                    $q->where('status', 'active')
                        ->whereDate('effective_date', '<=', $today)
                        ->whereColumn('governance_appointments.governance_body_id', 'governance_memberships.governance_body_id')
                        ->whereColumn('governance_appointments.governance_position_id', 'governance_memberships.governance_position_id');
                });
        }

        return $query->exists();
    }

    private function isCommitteeScoped(User $user, int $tenantId): bool
    {
        return $user->hasRole('committee', $tenantId)
            || $user->hasRole('committee_chair', $tenantId);
    }

    private function allows(User $user, string $permission, int $tenantId): bool
    {
        return $this->authorization->hasPermission($permission, $user, $tenantId);
    }

    private function tenantId(): ?int
    {
        if (!function_exists('arna_tenant_id') || arna_tenant_id() === null) {
            return null;
        }

        return (int) arna_tenant_id();
    }
}
