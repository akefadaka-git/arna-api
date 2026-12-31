<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Security;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

/**
 * Fresh, fail-closed permission checks for family and widget gates.
 *
 * Tenant permission semantics remain delegated to the central
 * AuthorizationService. Its per-user permission cache is invalidated before
 * each runtime check so a stale cached grant cannot survive a revocation.
 * Platform-scoped checks are evaluated directly against active global grants.
 */
final class DashboardRuntimePermissionGate
{
    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    public function allows(User $user, DashboardRuntimeContext $context, string $permissionSlug): bool
    {
        if ((int) $user->getAuthIdentifier() !== $context->principalId
            || !$user->is_active || $user->trashed()
            || preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D', $permissionSlug) !== 1) {
            return false;
        }

        if ($context->tenantId !== null) {
            $this->authorization->clearUserCache($user);

            return $this->authorization->hasPermission(
                permissionSlug: $permissionSlug,
                user: $user,
                tenantId: $context->tenantId,
                applicationSlug: $context->applicationSlug,
            );
        }

        // A platform context is strictly global. Never let the legacy null
        // tenant fallback widen this check to a user's default tenant.
        $applicationId = null;
        if ($context->applicationSlug !== null) {
            $application = PlatformApplication::query()
                ->where('slug', $context->applicationSlug)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->first(['id']);

            if ($application === null) {
                return false;
            }
            $applicationId = (int) $application->getKey();
        }

        $direct = $user->permissions()
            ->where('permissions.slug', $permissionSlug)
            ->where('permissions.is_active', true)
            ->whereNull('permissions.deleted_at')
            ->whereNull('permissions.tenant_id')
            ->where(function ($scope) use ($applicationId): void {
                $scope->where(function ($global): void {
                    $global->where('permissions.scope', 'global')
                        ->whereNull('permissions.application_id');
                });
                if ($applicationId !== null) {
                    $scope->orWhere(fn ($application) => $application
                        ->where('permissions.scope', 'application')
                        ->where('permissions.application_id', $applicationId));
                }
            })
            ->exists();

        if ($direct) {
            return true;
        }

        return $user->roles()
            ->where('roles.is_active', true)
            ->whereNull('roles.deleted_at')
            ->whereNull('roles.tenant_id')
            ->where('roles.scope', 'platform')
            ->whereHas('permissions', function ($query) use ($permissionSlug, $applicationId): void {
                $query->where('permissions.slug', $permissionSlug)
                    ->where('permissions.is_active', true)
                    ->whereNull('permissions.deleted_at')
                    ->whereNull('permissions.tenant_id')
                    ->where(function ($scope) use ($applicationId): void {
                        $scope->where(function ($global): void {
                            $global->where('permissions.scope', 'global')
                                ->whereNull('permissions.application_id');
                        });
                        if ($applicationId !== null) {
                            $scope->orWhere(fn ($application) => $application
                                ->where('permissions.scope', 'application')
                                ->where('permissions.application_id', $applicationId));
                        }
                    });
            })
            ->exists();
    }
}
