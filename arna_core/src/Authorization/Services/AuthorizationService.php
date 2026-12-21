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
     * The permission may be held either directly (via the `user_has_permissions`
     * pivot) or indirectly (via any role the user holds, through `roles.permissions`).
     * Both paths are considered. The method returns true if either path matches.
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
     * @return bool  True if the user holds the permission (directly or via a role).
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
            : null;

        // Build the fully-qualified cache key for this specific check.
        // Every dimension of the check appears in the key, so different
        // contexts (same user, different tenant) never collide.
        $cacheKey = sprintf(
            'auth:permission:%d:%s:%s:%s',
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

        $cacheDuration = $this->tenantAssignmentCacheDuration($tenantId);

        return $this->cache->remember($cacheKey, $cacheDuration, function () use (
            $user,
            $permissionSlug,
            $tenantId,
            $applicationId
        ) {
            // ------------------------------------------------------------
            // Path A — direct permissions.
            // A user may hold a permission without it being attached to
            // any of their roles. Check the direct pivot first.
            // ------------------------------------------------------------
            $hasDirect = $user->permissions()
                ->where('slug', $permissionSlug)
                ->where('is_active', true)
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

            if ($hasDirect) {
                return true;
            }

            // ------------------------------------------------------------
            // Path B — permissions inherited via roles.
            // For every role the user holds, check if any of its attached
            // permissions matches the requested slug, subject to the same
            // tenant and application scoping rules as Path A.
            // ------------------------------------------------------------
            $hasLegacyRolePermission = $user->roles()
                ->where('is_active', true)
                ->whereHas('permissions', function ($query) use ($permissionSlug, $tenantId) {
                    $query->where('slug', $permissionSlug)
                        ->where('is_active', true)
                        ->when(
                            $tenantId !== null,
                            function ($permissionQuery) use ($tenantId) {
                                $permissionQuery->where(function ($q) use ($tenantId) {
                                    $q->where('tenant_id', $tenantId)
                                        ->orWhereNull('tenant_id');
                                });
                            },
                            fn ($permissionQuery) => $permissionQuery->whereNull('tenant_id')
                        );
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

            return $hasLegacyRolePermission
                || $this->hasTenantScopedAssignmentPermission($user, $permissionSlug, $tenantId);
        });
    }

    /**
     * Do not let a cached permission decision outlive the next scheduled
     * start/end boundary of any tenant assignment. The tenant-wide minimum
     * is deliberately conservative: it may shorten unrelated cache entries,
     * but it prevents a temporal grant from remaining effective past expiry.
     */
    private function tenantAssignmentCacheDuration(int|string|null $tenantId): int
    {
        if ($tenantId === null) {
            return self::CACHE_DURATION;
        }

        $tenantId = (int) $tenantId;
        $queries = [];
        foreach ([
            'tenant_user_role_assignments',
            'tenant_group_role_assignments',
            'scoped_permission_assignments',
            'tenant_policy_assignments',
        ] as $table) {
            foreach (['starts_at', 'ends_at'] as $column) {
                $queries[] = DB::table($table)
                    ->select($column.' as boundary')
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'active')
                    ->whereNull('revoked_at')
                    ->whereNotNull($column);
            }
        }

        $boundaries = array_shift($queries);
        foreach ($queries as $query) {
            $boundaries->unionAll($query);
        }

        $nextBoundary = DB::query()
            ->fromSub($boundaries, 'tenant_assignment_boundaries')
            ->where('boundary', '>', now())
            ->min('boundary');

        if ($nextBoundary === null) {
            return self::CACHE_DURATION;
        }

        $seconds = (int) now()->diffInSeconds(\Illuminate\Support\Carbon::parse($nextBoundary), false);

        return max(1, min(self::CACHE_DURATION, $seconds));
    }

    /**
     * Resolve tenant access grants created by the tenant administration
     * subsystem. These rows are additive to the canonical user/role pivots.
     * Every path requires an active membership and an active tenant-scoped
     * permission; tenant IDs are taken only from the trusted context.
     */
    private function hasTenantScopedAssignmentPermission(
        User $user,
        string $permissionSlug,
        int|string|null $tenantId
    ): bool {
        if ($tenantId === null) {
            return false;
        }

        $tenantId = (int) $tenantId;
        if (!DB::table('tenant_memberships')->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)->where('status', 'active')->exists()) {
            return false;
        }

        $now = now()->toDateTimeString();
        $applyWindow = static function ($query, string $alias) use ($now) {
            return $query->where($alias.'.status', 'active')
                ->whereNull($alias.'.revoked_at')
                ->where(fn ($q) => $q->whereNull($alias.'.starts_at')->orWhere($alias.'.starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull($alias.'.ends_at')->orWhere($alias.'.ends_at', '>', $now));
        };
        $applyPermission = static function ($query, string $alias) use ($permissionSlug, $tenantId) {
            return $query->where($alias.'.slug', $permissionSlug)
                ->where($alias.'.is_active', true)
                ->whereNull($alias.'.deleted_at')
                ->where($alias.'.scope', 'tenant')
                ->where(function ($q) use ($alias, $tenantId) {
                    $q->whereNull($alias.'.tenant_id')->orWhere($alias.'.tenant_id', $tenantId);
                });
        };

        $directPermission = $applyWindow(DB::table('scoped_permission_assignments as a'), 'a')
            ->join('permissions as p', 'p.id', '=', 'a.permission_id')
            ->where('a.tenant_id', $tenantId)
            ->where('a.subject_type', 'user')
            ->where('a.subject_id', $user->id);
        if ($applyPermission($directPermission, 'p')->exists()) {
            return true;
        }

        $groupPermission = DB::table('tenant_group_memberships as gm')
            ->join('tenant_memberships as tm', function ($join): void {
                $join->on('tm.tenant_id', '=', 'gm.tenant_id')->on('tm.user_id', '=', 'gm.user_id');
            })
            ->join('tenant_groups as g', 'g.id', '=', 'gm.group_id')
            ->join('scoped_permission_assignments as a', function ($join): void {
                $join->on('a.tenant_id', '=', 'gm.tenant_id')
                    ->on('a.subject_id', '=', 'gm.group_id')
                    ->where('a.subject_type', '=', 'group');
            })
            ->join('permissions as p', 'p.id', '=', 'a.permission_id')
            ->where('gm.tenant_id', $tenantId)->where('gm.user_id', $user->id)
            ->where('gm.status', 'active')->where('tm.status', 'active')->where('g.is_active', true)->whereNull('g.deleted_at');
        if ($applyPermission($applyWindow($groupPermission, 'a'), 'p')->exists()) {
            return true;
        }

        $directRole = DB::table('tenant_user_role_assignments as a')
            ->join('tenant_memberships as tm', function ($join): void {
                $join->on('tm.tenant_id', '=', 'a.tenant_id')->on('tm.user_id', '=', 'a.user_id');
            })
            ->join('roles as r', 'r.id', '=', 'a.role_id')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('a.tenant_id', $tenantId)->where('a.user_id', $user->id)
            ->where('tm.status', 'active')->where('r.scope', 'tenant')
            ->where('r.tenant_id', $tenantId)->where('r.is_active', true)->whereNull('r.deleted_at');
        if ($applyPermission($applyWindow($directRole, 'a'), 'p')->exists()) {
            return true;
        }

        $groupRole = DB::table('tenant_group_memberships as gm')
            ->join('tenant_memberships as tm', function ($join): void {
                $join->on('tm.tenant_id', '=', 'gm.tenant_id')->on('tm.user_id', '=', 'gm.user_id');
            })
            ->join('tenant_groups as g', 'g.id', '=', 'gm.group_id')
            ->join('tenant_group_role_assignments as a', function ($join): void {
                $join->on('a.tenant_id', '=', 'gm.tenant_id')->on('a.group_id', '=', 'gm.group_id');
            })
            ->join('roles as r', 'r.id', '=', 'a.role_id')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('gm.tenant_id', $tenantId)->where('gm.user_id', $user->id)
            ->where('gm.status', 'active')->where('tm.status', 'active')->where('g.is_active', true)->whereNull('g.deleted_at')
            ->where('r.scope', 'tenant')->where('r.tenant_id', $tenantId)->where('r.is_active', true);
        if ($applyPermission($applyWindow($groupRole, 'a'), 'p')->exists()) {
            return true;
        }

        $policyRole = DB::table('tenant_policy_assignments as a')
            ->join('roles as r', 'r.id', '=', 'a.role_id')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('a.tenant_id', $tenantId)->where('a.assignment_type', 'role')
            ->where('r.scope', 'tenant')->where('r.tenant_id', $tenantId)->where('r.is_active', true);
        if ($applyPermission($applyWindow($policyRole, 'a'), 'p')->exists()) {
            return true;
        }

        $policyPermission = DB::table('tenant_policy_assignments as a')
            ->join('permissions as p', 'p.id', '=', 'a.permission_id')
            ->where('a.tenant_id', $tenantId)->where('a.assignment_type', 'permission');
        return $applyPermission($applyWindow($policyPermission, 'a'), 'p')->exists();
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

        $hasLegacyRole = $user->roles()
            ->where('slug', $roleSlug)
            ->where('is_active', true)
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

        return $hasLegacyRole || $this->hasTenantScopedAssignedRole($user, $roleSlug, $tenantId, $applicationId);
    }

    private function hasTenantScopedAssignedRole(
        User $user,
        string $roleSlug,
        int|string|null $tenantId,
        ?int $applicationId
    ): bool {
        if ($tenantId === null) {
            return false;
        }

        $tenantId = (int) $tenantId;
        if (!DB::table('tenant_memberships')->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)->where('status', 'active')->exists()) {
            return false;
        }

        $now = now()->toDateTimeString();
        $applyWindow = static function ($query, string $alias) use ($now) {
            return $query->where($alias.'.status', 'active')
                ->whereNull($alias.'.revoked_at')
                ->where(fn ($q) => $q->whereNull($alias.'.starts_at')->orWhere($alias.'.starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull($alias.'.ends_at')->orWhere($alias.'.ends_at', '>', $now));
        };
        $applyRole = static function ($query, string $alias) use ($tenantId, $roleSlug, $applicationId) {
            return $query->where($alias.'.slug', $roleSlug)
                ->where($alias.'.scope', 'tenant')
                ->where($alias.'.tenant_id', $tenantId)
                ->where($alias.'.is_active', true)
                ->whereNull($alias.'.deleted_at')
                ->when($applicationId !== null, fn ($q) => $q->where(function ($scope) use ($alias, $applicationId) {
                    $scope->whereNull($alias.'.application_id')->orWhere($alias.'.application_id', $applicationId);
                }));
        };

        $direct = DB::table('tenant_user_role_assignments as a')
            ->join('tenant_memberships as tm', function ($join): void {
                $join->on('tm.tenant_id', '=', 'a.tenant_id')->on('tm.user_id', '=', 'a.user_id');
            })
            ->join('roles as r', 'r.id', '=', 'a.role_id')
            ->where('a.tenant_id', $tenantId)->where('a.user_id', $user->id)->where('tm.status', 'active');
        if ($applyRole($applyWindow($direct, 'a'), 'r')->exists()) {
            return true;
        }

        $group = DB::table('tenant_group_memberships as gm')
            ->join('tenant_memberships as tm', function ($join): void {
                $join->on('tm.tenant_id', '=', 'gm.tenant_id')->on('tm.user_id', '=', 'gm.user_id');
            })
            ->join('tenant_groups as g', 'g.id', '=', 'gm.group_id')
            ->join('tenant_group_role_assignments as a', function ($join): void {
                $join->on('a.tenant_id', '=', 'gm.tenant_id')->on('a.group_id', '=', 'gm.group_id');
            })
            ->join('roles as r', 'r.id', '=', 'a.role_id')
            ->where('gm.tenant_id', $tenantId)->where('gm.user_id', $user->id)
            ->where('gm.status', 'active')->where('tm.status', 'active')->where('g.is_active', true)->whereNull('g.deleted_at')
            ->where('r.slug', $roleSlug)->where('r.scope', 'tenant')->where('r.tenant_id', $tenantId)->where('r.is_active', true)->whereNull('r.deleted_at')
            ->when($applicationId !== null, fn ($q) => $q->where(function ($scope) use ($applicationId) {
                $scope->whereNull('r.application_id')->orWhere('r.application_id', $applicationId);
            }));
        if ($applyWindow($group, 'a')->exists()) {
            return true;
        }

        $policy = DB::table('tenant_policy_assignments as a')
            ->join('roles as r', 'r.id', '=', 'a.role_id')
            ->where('a.tenant_id', $tenantId)->where('a.assignment_type', 'role')
            ->where('r.slug', $roleSlug)->where('r.scope', 'tenant')->where('r.tenant_id', $tenantId)->where('r.is_active', true)->whereNull('r.deleted_at')
            ->when($applicationId !== null, fn ($q) => $q->where(function ($scope) use ($applicationId) {
                $scope->whereNull('r.application_id')->orWhere('r.application_id', $applicationId);
            }));
        return $applyWindow($policy, 'a')->exists();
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
     * Clear every authorization cache entry belonging to a specific user.
     *
     * This method MUST be called by any code that changes what a user can
     * do. That includes, but is not limited to:
     *
     *   - Attaching or detaching a role from a user.
     *   - Attaching or detaching a direct permission from a user.
     *   - Modifying a role's permission set (which affects every user who
     *     holds that role — those users' caches must be cleared too; this
     *     method alone is not sufficient for that case).
     *   - Deactivating or deleting a user.
     *   - Moving a user between tenants.
     *
     * Invalidation algorithm:
     *
     *   1. Read the registry of cache keys for this user.
     *   2. Delete every key in the registry in one `deleteMultiple` call.
     *   3. Forget the registry key itself, so it does not accumulate stale
     *      entries over time.
     *
     * If the registry is empty (e.g. the user has never had a permission
     * check performed against them), step 2 is skipped and only step 3 runs.
     * Forgetting a non-existent key is a no-op on every Laravel cache driver.
     *
     * @param User $user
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
}