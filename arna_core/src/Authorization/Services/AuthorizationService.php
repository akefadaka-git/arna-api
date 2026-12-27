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
        if (!$user) {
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

            // Tenant-scoped roles are always resolved from the tenant
            // assignment ledger. Tenant-bound application roles may grant
            // tenant permissions; platform/global roles may grant only the
            // shared catalogue form (tenant_id NULL), never tenant-owned rows.
            $roles = $user->roles()->where('is_active', true);
            if ($isTenantScopedPermission) {
                // Tenant-bound roles are resolved only by the assignment ledger.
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
                        ->where('ura.status', 'active')->whereNull('ura.revoked_at')
                        ->where(fn ($q) => $q->whereNull('ura.starts_at')->orWhere('ura.starts_at', '<=', now()))
                        ->where(fn ($q) => $q->whereNull('ura.expires_at')->orWhere('ura.expires_at', '>', now()))
                        ->where(function ($scope): void {
                            $scope->where(fn ($q) => $q->whereNull('ura.application_id')->whereNull('roles.application_id'))
                                ->orWhereColumn('ura.application_id', 'roles.application_id');
                        });
                })
                ->whereHas('permissions', function ($query) use ($permissionSlug, $tenantId, $applicationId) {
                    $query->where('slug', $permissionSlug)
                        ->where('is_active', true)
                        ->when(
                            $tenantId !== null,
                            function ($permissionQuery) use ($tenantId) {
                                $permissionQuery->where(function ($q) use ($tenantId) {
                                    $q->where('tenant_id', $tenantId)->orWhereNull('tenant_id');
                                });
                            },
                            fn ($permissionQuery) => $permissionQuery->whereNull('tenant_id')
                        )
                        ->when($applicationId !== null, function ($permissionQuery) use ($applicationId) {
                            $permissionQuery->where(fn ($q) => $q->where('application_id', $applicationId)->orWhereNull('application_id'));
                        });
                })
                ->when(
                    $tenantId !== null,
                    function ($query) use ($tenantId) {
                        $query->where(function ($q) use ($tenantId) {
                            $q->where('tenant_id', $tenantId)
                                ->orWhereNull('tenant_id');
                        });
                    },
                    fn ($query) => $query->whereNull('tenant_id')
                )
                ->when($applicationId !== null, function ($query) use ($applicationId) {
                    $query->where(function ($q) use ($applicationId) {
                        $q->where('application_id', $applicationId)
                            ->orWhereNull('application_id');
                    });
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
        if (!$user) {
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
            ->when($applicationId !== null, fn ($query) => $query->where('application_id', $applicationId))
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
            ->when($applicationId !== null, fn ($query) => $query->where('application_id', $applicationId))
            ->whereExists(function ($assignment): void {
                $assignment->selectRaw('1')->from('user_role_assignments as ura')
                    ->whereColumn('ura.user_id', 'user_has_roles.user_id')
                    ->whereColumn('ura.role_id', 'user_has_roles.role_id')
                    ->whereNull('ura.tenant_id')
                    ->whereColumn('ura.scope_type', 'roles.scope')
                    ->where('ura.status', 'active')->whereNull('ura.revoked_at')
                    ->where(fn ($q) => $q->whereNull('ura.starts_at')->orWhere('ura.starts_at', '<=', now()))
                    ->where(fn ($q) => $q->whereNull('ura.expires_at')->orWhere('ura.expires_at', '>', now()))
                    ->where(function ($scope): void {
                        $scope->where(fn ($q) => $q->whereNull('ura.application_id')->whereNull('roles.application_id'))
                            ->orWhereColumn('ura.application_id', 'roles.application_id');
                    });
            })->exists();
    }

    /**
     * Check whether a user can access a specific platform application.
     *
     * Application access is defined by convention as the permission with
     * the slug `app.{applicationSlug}.access`. The application must also
     * exist and be active; an inactive application denies everyone,
     * regardless of assigned permissions.
     *
     * This is deliberately a thin wrapper around `hasPermission()` so that
     * the same caching and invalidation rules apply.
     *
     * @param string          $applicationSlug  e.g. 'finance'.
     * @param User|null       $user
     * @param int|string|null $tenantId
     *
     * @return bool
     */
    public function canAccessApplication(
        string $applicationSlug,
        ?User $user = null,
        int|string|null $tenantId = null
    ): bool {
        $user = $this->resolveUser($user);
        if (!$user) {
            return false;
        }

        // The application must exist and be active. An inactive application
        // is treated as "does not exist" for access purposes: nobody can
        // reach it, even with a permission grant.
        $application = PlatformApplication::where('slug', $applicationSlug)
            ->where('is_active', true)
            ->first();

        if (!$application) {
            return false;
        }

        $permissionSlug = sprintf('app.%s.access', $applicationSlug);

        return $this->hasPermission($permissionSlug, $user, $tenantId, $applicationSlug);
    }

    /**
     * Return every active platform application the user can access.
     *
     * Iterates the active applications and includes those for which the
     * user holds the corresponding `app.{slug}.access` permission. Ordering
     * follows the underlying `PlatformApplication` query (default: insertion
     * order). No pagination — the set of platform applications is small
     * and static; if that ever changes, this method should be revisited.
     *
     * @param User|null       $user
     * @param int|string|null $tenantId
     *
     * @return \Illuminate\Support\Collection<int, PlatformApplication>
     */
    public function getAccessibleApplications(
        ?User $user = null,
        int|string|null $tenantId = null
    ): \Illuminate\Support\Collection {
        $user = $this->resolveUser($user);
        if (!$user) {
            return collect();
        }

        $tenantId = $tenantId ?? arna_tenant_id();

        $applications = PlatformApplication::where('is_active', true)->get();

        return $applications->filter(function (PlatformApplication $application) use ($user, $tenantId) {
            $permissionSlug = sprintf('app.%s.access', $application->slug);
            return $this->hasPermission($permissionSlug, $user, $tenantId, $application->slug);
        })->values();
    }

    // =========================================================================
    // PUBLIC API — Enforcing variants (throw on denial)
    // =========================================================================

    /**
     * Assert that a user holds a permission. Throws on denial.
     *
     * Semantically identical to `hasPermission()` except that it throws an
     * `AuthorizationException` (HTTP 403, code `AUTH_PERMISSION_DENIED`) on
     * failure. Use this when a denied check must abort the request rather
     * than branch in caller code.
     *
     * The exception is caught by the canonical renderer in
     * `bootstrap/app.php` and converted into the ARNA error envelope.
     *
     * @throws AuthorizationException
     */
    public function requirePermission(
        string $permissionSlug,
        ?User $user = null,
        int|string|null $tenantId = null,
        ?string $applicationSlug = null
    ): void {
        if (!$this->hasPermission($permissionSlug, $user, $tenantId, $applicationSlug)) {
            throw new AuthorizationException(
                sprintf('Permission "%s" is required.', $permissionSlug),
                'AUTH_PERMISSION_DENIED',
                403
            );
        }
    }

    /**
     * Assert that a user holds a role. Throws on denial.
     *
     * @throws AuthorizationException
     */
    public function requireRole(
        string $roleSlug,
        ?User $user = null,
        int|string|null $tenantId = null,
        ?string $applicationSlug = null
    ): void {
        if (!$this->hasRole($roleSlug, $user, $tenantId, $applicationSlug)) {
            throw new AuthorizationException(
                sprintf('Role "%s" is required.', $roleSlug),
                'AUTH_ROLE_DENIED',
                403
            );
        }
    }

    /**
     * Assert that a user can access an application. Throws on denial.
     *
     * @throws AuthorizationException
     */
    public function requireApplicationAccess(
        string $applicationSlug,
        ?User $user = null,
        int|string|null $tenantId = null
    ): void {
        if (!$this->canAccessApplication($applicationSlug, $user, $tenantId)) {
            throw new AuthorizationException(
                sprintf('Access to application "%s" is required.', $applicationSlug),
                'AUTH_APPLICATION_DENIED',
                403
            );
        }
    }

    // =========================================================================
    // PUBLIC API — Cache invalidation
    // =========================================================================

    /**
     * Invalidate cached permission decisions for every user affected by a role lifecycle change.
     * Tenant-ledger reads bypass this cache; legacy role holders still require targeted invalidation.
     */
    public function clearRoleCache(Role $role): void
    {
        $userIds = DB::table('user_has_roles')->where('role_id', $role->id)->pluck('user_id')->all();
        $userIds = array_merge($userIds, DB::table('user_role_assignments')
            ->where('tenant_id', $role->tenant_id)->where('role_id', $role->id)->pluck('user_id')->all());
        $groupUsers = DB::table('tenant_group_role_assignments as ga')
            ->join('tenant_group_memberships as gm', function ($join): void {
                $join->on('gm.tenant_id', '=', 'ga.tenant_id')->on('gm.group_id', '=', 'ga.group_id');
            })->where('ga.tenant_id', $role->tenant_id)->where('ga.role_id', $role->id)
            ->where('gm.status', 'active')->pluck('gm.user_id')->all();
        $this->clearUserCachesById(array_merge($userIds, $groupUsers));
    }

    /**
     * Invalidate cached permission decisions for every user affected by a permission lifecycle change.
     */
    public function clearPermissionCache(Permission $permission): void
    {
        $userIds = DB::table('user_has_permissions')->where('permission_id', $permission->id)->pluck('user_id')->all();
        $legacyRoleUsers = DB::table('user_has_roles as ur')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'ur.role_id')
            ->where('rp.permission_id', $permission->id)->pluck('ur.user_id')->all();

        $directUsers = DB::table('scoped_permission_assignments')->where('tenant_id', $permission->tenant_id)
            ->where('permission_id', $permission->id)->where('subject_type', 'user')->pluck('subject_id')->all();
        $groupUsers = DB::table('scoped_permission_assignments as a')
            ->join('tenant_group_memberships as gm', function ($join): void {
                $join->on('gm.tenant_id', '=', 'a.tenant_id')->on('gm.group_id', '=', 'a.subject_id');
            })->where('a.tenant_id', $permission->tenant_id)->where('a.permission_id', $permission->id)
            ->where('a.subject_type', 'group')->where('gm.status', 'active')->pluck('gm.user_id')->all();
        $policyUsers = DB::table('tenant_policy_assignments as pa')
            ->join('tenant_memberships as tm', 'tm.tenant_id', '=', 'pa.tenant_id')
            ->where('pa.tenant_id', $permission->tenant_id)->where('pa.assignment_type', 'permission')
            ->where('pa.permission_id', $permission->id)->where('tm.status', 'active')->pluck('tm.user_id')->all();

        $roleIds = DB::table('role_has_permissions')->where('permission_id', $permission->id)->pluck('role_id')->all();
        $tenantRoleUsers = [];
        if ($roleIds !== []) {
            $tenantRoleUsers = DB::table('user_role_assignments')->where('tenant_id', $permission->tenant_id)
                ->whereIn('role_id', $roleIds)->pluck('user_id')->all();
            $tenantGroupRoleUsers = DB::table('tenant_group_role_assignments as ga')
                ->join('tenant_group_memberships as gm', function ($join): void {
                    $join->on('gm.tenant_id', '=', 'ga.tenant_id')->on('gm.group_id', '=', 'ga.group_id');
                })->where('ga.tenant_id', $permission->tenant_id)->whereIn('ga.role_id', $roleIds)
                ->where('gm.status', 'active')->pluck('gm.user_id')->all();
            $tenantRoleUsers = array_merge($tenantRoleUsers, $tenantGroupRoleUsers);
        }

        $this->clearUserCachesById(array_merge($userIds, $legacyRoleUsers, $directUsers, $groupUsers, $policyUsers, $tenantRoleUsers));
    }

    private function clearUserCachesById(array $userIds): void
    {
        foreach (array_unique(array_filter(array_map('intval', $userIds))) as $userId) {
            $user = User::query()->find($userId);
            if ($user !== null) {
                $this->clearUserCache($user);
            }
        }
    }

    /**
     * Clear every tracked authorization cache entry belonging to a user.
     * Call after direct grants, legacy role changes, membership transitions,
     * or any other mutation that changes the user's effective permissions.
     */
    public function clearUserCache(User $user): void
    {
        $registryKey = $this->registryKeyFor($user);
        $keys        = $this->getUserCacheKeys($user);

        if (!empty($keys)) {
            $this->cache->deleteMultiple($keys);
        }

        $this->cache->forget($registryKey);
    }

    /**
     * Clear cached application-ID lookups.
     *
     * Intended for the rare case where an application's slug is changed or
     * an application is deactivated. In practice this is close to never.
     *
     * -----------------------------------------------------------------------------
     * DEFERRED FINDING — P1-A5-FLUSH-001
     * -----------------------------------------------------------------------------
     * The current implementation calls `$this->cache->flush()`, which on the
     * database cache driver deletes EVERY row from the `cache` table. That
     * includes:
     *
     *   - Every `auth:permission:*` entry (forcing re-query for every user).
     *   - Every `auth:app_id:*` entry (forcing re-query for every app slug).
     *   - Every `auth:user_keys:*` registry.
     *   - EVERY OTHER CACHED VALUE written by ANY other service on the platform.
     *
     * This is a hazard. It was acknowledged and NOT fixed in A5 because A5's
     * approved scope was limited to per-user cache invalidation. A separate
     * Change Request should replace `flush()` with a targeted loop over
     * `PlatformApplication::pluck('slug')` forgetting each `auth:app_id:*` key.
     *
     * Do not call this method casually in production code.
     * -----------------------------------------------------------------------------
     *
     * @return void
     */
    public function clearApplicationCache(): void
    {
        // We can't easily wildcard delete with all cache drivers, but we can
        // flush the entire cache or rely on expiration. For simplicity,
        // we'll leave this method as a placeholder; implement as needed.
        // A possible approach is to keep a list of known application slugs.
        // For now, we simply flush all cached app IDs.
        $this->cache->flush(); // Heavy-handed; use with caution. See P1-A5-FLUSH-001.
    }

    // =========================================================================
    // PRIVATE HELPERS
    // =========================================================================

    /**
     * Validate an explicit tenant selector against trusted tenant context.
     *
     * In a routed HTTP request, trusted context must already have been set by
     * the tenant middleware. Missing context or a mismatch denies the check.
     * Non-HTTP execution retains the existing explicit-tenant behavior for
     * commands and queued work that deliberately supplies its tenant scope.
     */
    private function explicitTenantMatchesTrustedContext(int|string $tenantId): bool
    {
        try {
            $trustedTenantId = app(\MaaleArna\Arna\Core\Tenancy\Services\TenantContextService::class)
                ->getTenantId();
        } catch (\Throwable) {
            return false;
        }

        if ($trustedTenantId !== null) {
            return (string) $trustedTenantId === (string) $tenantId;
        }

        // A matched route indicates an HTTP authorization path. Do not let an
        // explicit argument fill a missing middleware-established context.
        if (app()->bound('request') && app('request')->route() !== null) {
            return false;
        }

        // Preserve the existing explicit-scope contract for non-HTTP jobs and
        // console commands, where callers are responsible for choosing scope.
        return app()->runningInConsole();
    }

    /**
     * Resolve the user instance to check against.
     *
     * When null, falls back to the currently authenticated user via
     * `auth()->user()`. Returns null if no user is authenticated and none
     * was provided. Callers of the public methods treat a null return as
     * "deny everything" — the standard fail-closed behaviour for
     * authorization.
     *
     * @param User|null $user
     *
     * @return User|null
     */
    private function resolveUser(?User $user): ?User
    {
        return $user ?? auth()->user();
    }

    /**
     * Resolve an application slug to its platform application ID, caching
     * the result.
     *
     * Application slugs are effectively immutable in ARNA. Caching the
     * lookup avoids one DB round trip on every permission check that scopes
     * to an application. The cache key is NOT registered with the user
     * registry, because the application-ID mapping is not user-specific —
     * it is shared across every check. Invalidation of these entries is the
     * responsibility of `clearApplicationCache()`.
     *
     * Returns null if no application exists with that slug. A null
     * application ID passed into `hasPermission()` means "no application
     * scoping", which is not equivalent to "any application" — the caller
     * should decide how to interpret an unknown slug.
     *
     * @param string $slug
     *
     * @return int|null
     */
    private function resolveApplicationId(string $slug): ?int
    {
        $cacheKey = sprintf('auth:app_id:%s', $slug);

        return $this->cache->remember($cacheKey, self::CACHE_DURATION, function () use ($slug) {
            return PlatformApplication::where('slug', $slug)->value('id');
        });
    }

    /**
     * Build the cache key of the per-user invalidation registry.
     *
     * Format: `auth:user_keys:{userId}`. One registry per user.
     *
     * @param User $user
     *
     * @return string
     */
    private function registryKeyFor(User $user): string
    {
        return sprintf('auth:user_keys:%d', $user->id);
    }

    /**
     * Read the registry of cache keys belonging to a user.
     *
     * Returns an empty array if the registry does not exist (i.e. this user
     * has never had a permission check performed against them, or their
     * registry has already been cleared).
     *
     * The registry key itself is NOT included in the returned array. This is
     * a deliberate difference from the pre-A5 version of this method, which
     * appended the registry key into the list of keys to delete. Including
     * it was harmless but blurred the separation of concerns between
     * "these are the tracked keys" and "this is the registry"; the new
     * version keeps them distinct and lets `clearUserCache()` explicitly
     * forget the registry after deleting the tracked keys.
     *
     * @param User $user
     *
     * @return array<int, string>
     */
    private function getUserCacheKeys(User $user): array
    {
        $keys = $this->cache->get($this->registryKeyFor($user), []);

        return is_array($keys) ? array_values($keys) : [];
    }

    /**
     * Register a cache key in the user's invalidation registry.
     *
     * Idempotent: if the key is already present in the registry, nothing is
     * written. This keeps the hot path cheap — a repeated `hasPermission()`
     * call for the same (user, permission, tenant, application) tuple does
     * exactly one cache read (for the registry) and one cache read (for the
     * boolean result), and zero writes.
     *
     * If the registry does not yet exist, it is created with a single-entry
     * list. If it exists but is not an array (possible if something else
     * wrote to the same key), it is overwritten with a fresh array — this
     * is defensive against cache-key collisions but should never trigger
     * given the `auth:` namespace prefix.
     *
     * TTL is REGISTRY_DURATION (longer than CACHE_DURATION) so the registry
     * always outlives the keys it tracks.
     *
     * @param User   $user
     * @param string $cacheKey
     *
     * @return void
     */
    private function addUserCacheKey(User $user, string $cacheKey): void
    {
        $registryKey = $this->registryKeyFor($user);
        $keys        = $this->cache->get($registryKey, []);

        if (!is_array($keys)) {
            $keys = [];
        }

        if (!in_array($cacheKey, $keys, true)) {
            $keys[] = $cacheKey;
            $this->cache->put($registryKey, array_values($keys), self::REGISTRY_DURATION);
        }
    }

    /**
     * A tenant-scoped authorization result requires both an active tenant
     * and an active membership row for the user.
     */
    private function hasActiveTenantMembership(User $user, int $tenantId): bool
    {
        return DB::table('tenant_memberships as tm')
            ->join('tenants as t', 't.id', '=', 'tm.tenant_id')
            ->where('tm.tenant_id', $tenantId)
            ->where('tm.user_id', $user->id)
            ->where('tm.status', 'active')
            ->where('t.is_active', true)
            ->exists();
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
