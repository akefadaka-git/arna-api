<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization;

use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantEffectiveAccessResolver;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Owner-frozen audience boundary for the ARNA Executive Overview.
 *
 * Entry permission and approved audience role are both resolved from the
 * tenant's canonical scope/effectivity ledger. This deliberately bypasses
 * the general authorization cache so a stale positive cache cannot preserve
 * a revoked audience grant.
 */
final class ExecutiveOverviewAccessPolicy
{
    /** @var list<string> */
    public const ROLE_SLUGS = ['ceo', 'president', 'finance_manager'];

    public function allows(User $user, int $tenantId): bool
    {
        $context = app(TenantContextService::class);
        if ((int) $context->currentTenantId() !== $tenantId) {
            return false;
        }

        try {
            $access = app(TenantEffectiveAccessResolver::class)->resolveForCurrentTenant($user);
        } catch (HttpExceptionInterface) {
            return false;
        }

        $financeApplicationId = DB::table('platform_applications')
            ->where('slug', 'finance')->where('is_active', true)->value('id');

        $hasApprovedRole = collect($access['roles'] ?? [])->contains(
            static fn (array $role): bool => in_array($role['slug'] ?? null, ['ceo', 'president'], true)
                || (($role['slug'] ?? null) === 'finance_manager'
                    && $financeApplicationId !== null
                    && (int) ($role['application_id'] ?? 0) === (int) $financeApplicationId)
        );

        $hasEntryPermission = collect($access['permissions'] ?? [])->contains(
            static fn (array $permission): bool => ($permission['slug'] ?? null) === 'dashboard.executive.view'
        );

        return $hasApprovedRole && $hasEntryPermission;
    }
}
