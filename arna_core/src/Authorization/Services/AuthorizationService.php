<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Services;

use Illuminate\Contracts\Cache\Repository as CacheContract;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Exceptions\AuthorizationException;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantEffectiveAccessResolver;

/**
 * =============================================================================
 * AuthorizationService
 * =============================================================================
 *
 * Central authorization service for the ARNA platform.
 *
 * This class is the single entry point for every authorization decision made
 * by the platform. Middleware, policies, controllers, and other services
 * should never query the Role / Permission / PlatformApplication models
 * directly for the purposes of a permission check. They should call a method
 * on this service instead.
 *
 * -----------------------------------------------------------------------------
 * Resolve effective permissions against current tenant and grant state.
 * @package MaaleArna\Arna\Core\Authorization\Services
 * @version 1.1.0
 */
final class AuthorizationService
{
    /**
     * Cache duration for permission and application-ID lookups, in seconds.
     *
     * Five minutes is a deliberate compromise:
     *
     *   - Long enough that the DB load from permission checks is negligible
     *     under normal traffic.
     *   - Short enough that even if a caller forgets to invoke
     *     `clearUserCache()` after a mutation, the stale value self-corrects
     *     within a bounded window.
     *
     * Correct callers always call `clearUserCache()` after mutation, so in
     * practice the TTL is only a safety net.
     *
     * @var int
     */
    private const CACHE_DURATION = 300;

    /**
     * Cache duration for the per-user key registry, in seconds.
     *
     * MUST be greater than CACHE_DURATION. See the class docblock section
     * "Registry lifetime" for the reasoning.
     *
     * @var int
     */
    private const REGISTRY_DURATION = 600;

    /**
     * The cache repository instance.
     *
     * Injected via constructor so tests can substitute an in-memory or
     * fake implementation. When null, resolves the default cache store
     * from the framework (which on this deployment is `database`).
     *
     * @var CacheContract
     */
    private CacheContract $cache;

    /**
     * Create a new AuthorizationService instance.
     *
     * @param CacheContract|null $cache Optional cache repository. When null,
     *                                  the framework's default cache store is
     *                                  used. Production code normally passes
     *                                  null and lets the container provide the
     *                                  default. Tests inject a fake.
     */
    public function __construct(?CacheContract $cache = null)
    {
        $this->cache = $cache ?? Cache::store();
    }

    // =========================================================================
    // PUBLIC API — Permission checks
    // =========================================================================

    /**
     * Check whether a user has a specific permission.
     *
     * For non-tenant scopes, legacy direct-permission pivots and non-tenant
     * role grants remain supported. Tenant-scoped permissions are effective
     * only through scoped-permission assignments or ledger-backed tenant
     * role/group/policy assignments. Legacy user_has_permissions and
     * user_has_roles pivots cannot independently authorize tenant access.
     *
     * Tenant scoping:
     *   When `$tenantId` is supplied and non-null, the check matches
     *   permissions whose `tenant_id` equals that value OR whose
     *   `tenant_id` is NULL. A NULL tenant on a permission means "global"
     *   — it applies in every tenant. A non-NULL tenant means "scoped to
     *   that tenant only".
     *
     *   When `$tenantId` is null (the default for callers that do not
     *   supply one), the value is resolved through `arna_tenant_id()`.
     *   In HTTP context, that helper returns the tenant resolved by the
     *   middleware pipeline (via `TenantContextService`); it does not
     *   read the request body, query string, or header. In non-HTTP
     *   context it falls back to the user default, then the config
     *   default, then null. See `arna_tenant_id()`'s own docblock for
     *   the full contract.
     *
     *   Resolving the tenant through this fallback does NOT verify the
     *   caller's membership in that tenant. Membership enforcement is a
     *   separate concern handled by `TenantMembershipMiddleware` on
     *   routes whose middleware stack includes the `tenant.membership`
     *   alias. This service evaluates the caller's permission set within
     *   the resolved tenant; it does not authorize the caller's right to
     *   that tenant.
     *
     * Application scoping:
     *   When $applicationSlug is provided, the application is resolved to an
     *   ID, and only permissions whose `application_id` equals that ID OR
     *   whose `application_id` is NULL are considered. A NULL application
     *   means "not specific to one application".
     *
     * Cache behaviour:
     *   The result is cached under a key that embeds user, permission, tenant,
     *   and application — so different contexts do not collide. The key is
     *   registered with the per-user registry so `clearUserCache()` can find
     *   and remove it later. See the class docblock.
     *
     * @param string          $permissionSlug    Permission slug, e.g. 'finance.transaction.create'.
     * @param User|null       $user              User to check. Null = current authenticated user.
     * @param int|string|null $tenantId          Tenant context. When null (the default), the
     *                                          tenant is resolved through `arna_tenant_id()`.
     *                                          When a concrete value is supplied, it is used
     *                                          verbatim and the helper is not consulted.
     *                                          Resolving the tenant does not verify the caller's
     *                                          membership; see the paragraph above.
     * @param string|null     $applicationSlug   Application slug, e.g. 'finance'. Null = no scoping.
     *
     * @return bool  True if the user holds the permission through a valid scope-specific source.
     */
    public function hasPermission(
        string $permissionSlug,
        ?User $user = null,
        int|string|null $tenantId = null,
        ?string $applicationSlug = null
    ): bool {
        $user = $this->resolveUser($user);
        if (!$user || ! $user->is_active || $user->deleted_at !== null) {
            return false;
        }

        // A caller-supplied tenant is a scope selector, not authority to
        // switch away from the trusted request tenant. Validate it before
        // resolving permissions or consulting the permission cache.
        if ($tenantId !== null && !$this->explicitTenantMatchesTrustedContext($tenantId)) {
            return false;
        }

        $tenantId      = $tenantId ?? arna_tenant_id();
        $applicationId = $applicationSlug
            ? $this->resolveApplicationId($applicationSlug)
            : Permission::query()->where('slug', $permissionSlug)->value('application_id');

        // Build the fully-qualified cache key for this specific check.
        // Every dimension of the check appears in the key, so different
        // contexts (same user, different tenant) never collide.
        $cacheKey = sprintf(
            'auth:permission:v2:%d:%s:%s:%s',
            $user->id,
            $permissionSlug,
            $tenantId ?: 'null',
            $applicationId ?: 'null'
        );

        // Register the key BEFORE the remember() call. Two reasons:
        //   1. If the closure throws (e.g. DB error), the key was still
        //      tracked, so an invalidation later will still attempt to
        //      remove it — harmless if it never got written.
        //   2. The registry is consulted by addUserCacheKey() to decide
        //      whether a write is needed; registering first means the very
        //      first check on a cold cache performs one write, subsequent
        //      checks on the same key perform zero writes.
        $this->addUserCacheKey($user, $cacheKey);

        $legacyAllowed = $this->cache->remember($cacheKey, self::CACHE_DURATION, function () use (
            $user,
            $permissionSlug,
            $tenantId,
            $applicationId
        ) {
            // Tenant-scoped role grants must come from the tenant assignment
            // ledger, never from the legacy/global user_has_roles pivot.
            // Legacy direct pivots are considered only for non-tenant scopes; tenant-scoped grants must be ledger-backed.
            $hasTenantBoundRoleGrant = $tenantId !== null && Role::query()
                ->where('tenant_id', $tenantId)->whereIn('scope', ['tenant', 'application'])
                ->where('is_active', true)->whereNull('deleted_at')
                ->whereHas('permissions', function ($query) use ($permissionSlug): void {
                    $query->where('slug', $permissionSlug)->where('is_active', true)->whereNull('deleted_at');
                })->exists();

            $isTenantScopedPermission = $hasTenantBoundRoleGrant || Permission::query()
                ->where('slug', $permissionSlug)
                ->where(function ($scope) use ($tenantId, $applicationId): void {
                    $scope->where('scope', 'tenant');
                    if ($tenantId !== null && $applicationId !== null) {
                        $scope->orWhere(fn ($q) => $q->where('scope', 'application')->where('application_id', $applicationId));
                    }
                })
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->exists();
            $isTenantSpecificPermission = $tenantId !== null && Permission::query()
                ->where('slug', $permissionSlug)
                ->where('scope', 'tenant')
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->exists();

            // ------------------------------------------------------------
            // Path A — direct permissions.
            // Direct legacy pivots remain valid only for non-tenant scopes.
            // Tenant-scoped direct grants are resolved below from the ledger.
            // ------------------------------------------------------------
            $hasDirect = ! $isTenantScopedPermission && $user->permissions()
                ->where('slug', $permissionSlug)
                ->where('is_active', true)
                ->when(
                    $isTenantScopedPermission,
                    fn ($query) => $query->where('scope', 'tenant')->where('tenant_id', $tenantId),
                    function ($query) use ($tenantId) {
                        $query->when(
                            $tenantId !== null,
                            function ($nested) use ($tenantId) {
                                $nested->where(function ($q) use ($tenantId) {
                                    $q->where('tenant_id', $tenantId)->orWhereNull('tenant_id');
                                });
                            },
                            fn ($nested) => $nested->whereNull('tenant_id')
                        );
                    }
                )
                ->when($applicationId !== null, function ($query) use ($applicationId) {
                    $query->where(function ($q) use ($applicationId) {
                        $q->where('application_id', $applicationId)
                            ->orWhereNull('application_id');
                    });
                })
                ->exists();

            if ($hasDirect) {
                if (! $isTenantScopedPermission) {
                    return true;
                }

                return $tenantId !== null
                    && $user->is_active
                    && $user->deleted_at === null
                    && $this->hasActiveTenantMembership($user, $tenantId);
            }

            if ($isTenantScopedPermission) {
                $hasActiveMembership = $tenantId !== null
                    && $this->hasActiveTenantMembership($user, $tenantId);
                if (! $hasActiveMembership) {
                    return false;
                }
            }

            // Tenant-bound roles are resolved only by the tenant assignment ledger.
            $roles = $user->roles()->where('is_active', true);
            if ($isTenantScopedPermission) {
                $roles->where(function ($scope) use ($isTenantSpecificPermission, $applicationId): void {
                    if (! $isTenantSpecificPermission) {
                        $scope->whereIn('scope', ['platform', 'global'])->whereNull('tenant_id');
                        if ($applicationId !== null) {
                            $scope->orWhere(fn ($application) => $application->where('scope', 'application')
                                ->where('application_id', $applicationId)->whereNull('tenant_id'));
                        }
                    } else {
                        $scope->whereRaw('1 = 0');
                    }
                });
            } else {
                $roles->whereNull('tenant_id')->where(function ($scope) use ($applicationId): void {
                    if ($applicationId !== null) {
                        $scope->where('scope', 'application')->where('application_id', $applicationId);
                    } else {
                        $scope->whereIn('scope', ['platform', 'global']);
                    }
                });
            }

            // A pivot row alone never grants a platform/global role: it must have
            // a matching active scope/effectivity record in user_role_assignments.
            return $roles->whereNull('roles.tenant_id')
                ->whereExists(function ($assignment): void {
                    $assignment->selectRaw('1')->from('user_role_assignments as ura')
                        ->whereColumn('ura.user_id', 'user_has_roles.user_id')
                        ->whereColumn('ura.role_id', 'user_has_roles.role_id')
                        ->whereNull('ura.tenant_id')
                        ->whereColumn('ura.scope_type', 'roles.scope')
                        ->where('ura.status', 'active')->whereNull('ura.revoked_at')->whereNull('ura.expired_at')
                        ->where(fn ($q) => $q->whereNull('ura.starts_at')->orWhere('ura.starts_at', '<=', now()))
                        ->where(fn ($q) => $q->whereNull('ura.expires_at')->orWhere('ura.expires_at', '>', now()))
                        ->where(function ($scope): void {
                            $scope->where(fn ($q) => $q->whereNull('ura.application_id')->whereNull('roles.application_id'))
                                ->orWhereColumn('ura.application_id', 'roles.application_id');
                        })
                        ->where(function ($scope): void {
                            $scope->where(fn ($q) => $q->where('roles.scope', 'platform')->whereNull('ura.scope_id'))
                                ->orWhere(fn ($q) => $q->where('roles.scope', 'application')->whereColumn('ura.scope_id', 'roles.application_id'));
                        });
                })
                ->whereHas('permissions', function ($query) use ($permissionSlug, $tenantId, $applicationId) {
                    $query->where('slug', $permissionSlug)->where('is_active', true)
                        ->when(
                            $tenantId !== null,
                            fn ($permissionQuery) => $permissionQuery->where(fn ($q) => $q->where('tenant_id', $tenantId)->orWhereNull('tenant_id')),
                            fn ($permissionQuery) => $permissionQuery->whereNull('tenant_id')
                        )
                        ->when($applicationId !== null, fn ($permissionQuery) => $permissionQuery->where(fn ($q) => $q->where('application_id', $applicationId)->orWhereNull('application_id')));
                })
                ->exists();
        });

        // Tenant-ledger grants are resolved on every check, outside the
        // shared legacy permission cache, so expiry/revocation takes effect
        // immediately and new direct/group/policy assignments are honored.
        if ($legacyAllowed) {
            return true;
        }

        return $tenantId !== null && $this->hasTenantPermission($permissionSlug, $user);
    }

    /**
     * Check whether a user has a specific role.
     *
     * Role scoping follows the same tenant/application rules as
     * `hasPermission()`. Unlike `hasPermission()`, this method is currently
     * NOT cached — see "Known limitations" note in the class docblock if
     * one is added in future. The reason: roles are queried less frequently
     * than permissions on the hot path, and caching them consistently with
     * `clearUserCache()` would require extending the registry to track both
     * kinds of keys. That is out of A5's approved scope.
     *
     * @param string          $roleSlug
     * @param User|null       $user
     * @param int|string|null $tenantId
     * @param string|null     $applicationSlug
     *
     * @return bool
     */
    public function hasRole(
        string $roleSlug,
        ?User $user = null,
        int|string|null $tenantId = null,
        ?string $applicationSlug = null
    ): bool {
        $user = $this->resolveUser($user);
        if (!$user || ! $user->is_active || $user->deleted_at !== null) {
            return false;
        }

        // Keep role checks aligned with permission checks: an explicit
        // tenant must not bypass the trusted tenant context.
        if ($tenantId !== null && !$this->explicitTenantMatchesTrustedContext($tenantId)) {
            return false;
        }

        $tenantId      = $tenantId ?? arna_tenant_id();
        $applicationId = $applicationSlug
            ? $this->resolveApplicationId($applicationSlug)
            : null;

        $tenantRoleExists = $tenantId !== null && Role::query()
            ->where('slug', $roleSlug)->whereIn('scope', ['tenant', 'application'])->where('tenant_id', $tenantId)
            ->where('is_active', true)->whereNull('deleted_at')
            ->when($applicationId !== null, fn ($query) => $query->where(fn ($scope) => $scope->where('application_id', $applicationId)->orWhereNull('application_id')))
            ->exists();

        if ($tenantRoleExists) {
            $tenantContext = app(TenantContextService::class);
            if (! $tenantContext->hasTenant()
                || (int) $tenantContext->getTenantId() !== (int) $tenantId
                || ! $user->is_active
                || $user->deleted_at !== null
                || ! $this->hasActiveTenantMembership($user, (int) $tenantId)) {
                return false;
            }

            $access = app(TenantEffectiveAccessResolver::class)->resolveForCurrentTenant($user);
            foreach ($access['roles'] as $role) {
                if ($role['slug'] === $roleSlug) {
                    return true;
                }
            }

            return false;
        }

        return $user->roles()
            ->where('slug', $roleSlug)->where('is_active', true)->where('scope', '<>', 'tenant')
            ->whereNull('roles.tenant_id')
            ->when($applicationId !== null, fn ($query) => $query->where(fn ($scope) => $scope->where('application_id', $applicationId)->orWhereNull('application_id')))
            ->whereExists(function ($assignment): void {
                $assignment->selectRaw('1')->from('user_role_assignments as ura')
                    ->whereColumn('ura.user_id', 'user_has_roles.user_id')
                    ->whereColumn('ura.role_id', 'user_has_roles.role_id')
                    ->whereNull('ura.tenant_id')
                    ->whereColumn('ura.scope_type', 'roles.scope')
                    ->where('ura.status', 'active')->whereNull('ura.revoked_at')->whereNull('ura.expired_at')
                    ->where(fn ($q) => $q->whereNull('ura.starts_at')->orWhere('ura.starts_at', '<=', now()))
                    ->where(fn ($q) => $q->whereNull('ura.expires_at')->orWhere('ura.expires_at', '>', now()))
                    ->where(function ($scope): void {
                        $scope->where(fn ($q) => $q->whereNull('ura.application_id')->whereNull('roles.application_id'))
                            ->orWhereColumn('ura.application_id', 'roles.application_id');
                    })
                    ->where(function ($scope): void {
                        $scope->where(fn ($q) => $q->where('roles.scope', 'platform')->whereNull('ura.scope_id'))
                            ->orWhere(fn ($q) => $q->where('roles.scope', 'application')->whereColumn('ura.scope_id', 'roles.application_id'));
                    });
            })->exists();
    }

    /**
     * Check a permission using the tenant-specific assignment ledger.
     * This path uses trusted tenant context and bypasses shared permission cache.
     */
    public function hasTenantPermission(string $permissionSlug, ?User $user = null): bool
    {
        $user = $this->resolveUser($user);
        if ($user === null) {
            return false;
        }

        // Legacy/global permission checks may run without tenant middleware.
        // Never call requireTenant() in that context: a missing tenant means
        // there is no tenant-ledger grant to resolve, not a tenant exception.
        $tenantContext = app(TenantContextService::class);
        $tenantId = $tenantContext->getTenantId();
        if ($tenantId === null
            || ! $user->is_active
            || $user->deleted_at !== null
            || ! $this->hasActiveTenantMembership($user, (int) $tenantId)) {
            return false;
        }

        $access = app(TenantEffectiveAccessResolver::class)
            ->resolveForCurrentTenant($user);

        foreach ($access['permissions'] as $permission) {
            if ($permission['slug'] === $permissionSlug) {
                return true;
            }
        }

        return false;
    }
}
