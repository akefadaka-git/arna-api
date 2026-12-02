<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Providers;

use MaaleArna\Arna\Core\Auth\Models\User;

/**
 * Resolves the narrow Executive widget permission set from current tenant
 * pivots on every request. It deliberately does not use a cached permission
 * snapshot supplied by the client or a stale authorization cache.
 */
final class ExecutiveTenantPermissionResolver
{
    /** @return list<string> */
    public function resolve(User $user, int $tenantId): array
    {
        $permissions = [];

        foreach ([
            'finance.report.view' => 'finance',
            'finance.entity.view' => 'finance',
            'people.workforce.view' => 'people',
        ] as $permission => $applicationSlug) {
            if ($this->allows($user, $permission, $applicationSlug, $tenantId)) {
                $permissions[] = $permission;
            }
        }

        return $permissions;
    }

    private function allows(User $user, string $permission, string $applicationSlug, int $tenantId): bool
    {
        $direct = $user->permissions()
            ->where('permissions.slug', $permission)
            ->where('permissions.scope', 'tenant')
            ->where('permissions.is_active', true)
            ->where(function ($scope) use ($tenantId): void {
                $scope->whereNull('permissions.tenant_id')
                    ->orWhere('permissions.tenant_id', $tenantId);
            })
            ->where(function ($application) use ($applicationSlug): void {
                $application->whereNull('permissions.application_id')
                    ->orWhereHas('application', static fn ($app) => $app
                        ->where('slug', $applicationSlug)
                        ->where('is_active', true));
            })
            ->exists();

        if ($direct) {
            return true;
        }

        return $user->roles()
            ->where('roles.is_active', true)
            ->whereIn('roles.scope', ['tenant', 'application'])
            ->where(function ($scope) use ($tenantId): void {
                $scope->whereNull('roles.tenant_id')
                    ->orWhere('roles.tenant_id', $tenantId);
            })
            ->where(function ($application) use ($applicationSlug): void {
                $application->whereNull('roles.application_id')
                    ->orWhereHas('application', static fn ($app) => $app
                        ->where('slug', $applicationSlug)
                        ->where('is_active', true));
            })
            ->whereHas('permissions', static function ($query) use ($permission, $applicationSlug, $tenantId): void {
                $query->where('permissions.slug', $permission)
                    ->where('permissions.scope', 'tenant')
                    ->where('permissions.is_active', true)
                    ->where(function ($scope) use ($tenantId): void {
                        $scope->whereNull('permissions.tenant_id')
                            ->orWhere('permissions.tenant_id', $tenantId);
                    })
                    ->where(function ($application) use ($applicationSlug): void {
                        $application->whereNull('permissions.application_id')
                            ->orWhereHas('application', static fn ($app) => $app
                                ->where('slug', $applicationSlug)
                                ->where('is_active', true));
                    });
            })
            ->exists();
    }
}
