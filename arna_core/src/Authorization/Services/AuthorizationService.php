<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Services;

use Illuminate\Contracts\Cache\Repository as CacheContract;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
            : $this->resolvePermissionApplicationId($permissionSlug);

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

        return $this->cache->remember($cacheKey, self::CACHE_DURATION, function () use (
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

            // First-class tenant grants are deliberately evaluated separately
            // from legacy pivots. Every path requires active membership in the
            // selected tenant and an exact tenant scope; no tenant context means
            // no tenant grant can be inherited.
            if ($this->hasScopedPermissionAssignment($user, $permissionSlug, $tenantId, $applicationId)) {
                return true;
            }

            // ------------------------------------------------------------
            // Path B — permissions inherited via roles.
            // For every role the user holds, check if any of its attached
            // permissions matches the requested slug, subject to the same
            // tenant and application scoping rules as Path A.
            // ------------------------------------------------------------
            return $this->applyRoleAssignmentScope(
                $user->roles()->where('is_active', true),
                $user,
                $tenantId,
                $applicationId,
                true,
                $permissionSlug
            )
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
                ->exists()
                || $this->hasTenantAssignedRolePermission(
                    $user,
                    $permissionSlug,
                    $tenantId,
                    $applicationId
                );
        });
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

        return $this->applyRoleAssignmentScope(
            $user->roles()->where('slug', $roleSlug),
            $user,
            $tenantId,
            $applicationId,
            false,
            null
        )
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

        if ($tenantId !== null && !$this->explicitTenantMatchesTrustedContext($tenantId)) {
            return false;
        }

        $permissionSlug = sprintf('app.%s.access', $applicationSlug);
        if ($this->hasPermission($permissionSlug, $user, $tenantId, $applicationSlug)) {
            return true;
        }

        $resolvedTenantId = $tenantId ?? arna_tenant_id();

        return $this->hasApprovedPlatformAccessAssignment($user, (int) $application->id, $resolvedTenantId);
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
            return $this->canAccessApplication($application->slug, $user, $tenantId);
        })->values();
    }


    /**
     * Collect active role memberships from the legacy pivot and the new
     * tenant-scoped user, group and tenant policy assignment records.
     *
     * @return list<int>
     */
    private function effectiveRoleIdsForUser(User $user, int|string|null $tenantId, ?int $applicationId = null): array
    {
        $scope = function ($query) use ($tenantId): void {
            $query->where(function ($global): void {
                $global->where('roles.scope', 'platform')->whereNull('roles.tenant_id');
            });
            if ($tenantId !== null) {
                $query->orWhere(function ($tenant) use ($tenantId): void {
                    $tenant->where('roles.scope', 'tenant')->where('roles.tenant_id', $tenantId);
                });
            }
        };

        $ids = $user->roles()->where('roles.is_active', true)->where($scope)->pluck('roles.id')->all();

        if ($tenantId !== null) {
            $now = now();
            $ids = array_merge($ids, DB::table('tenant_user_role_assignments as tura')
                ->join('roles', 'roles.id', '=', 'tura.role_id')
                ->where('tura.tenant_id', $tenantId)->where('tura.user_id', $user->id)
                ->where('tura.status', 'active')->whereNull('tura.revoked_at')
                ->whereExists(function ($membership) use ($user, $tenantId): void {
                    $membership->selectRaw('1')->from('tenant_memberships as tm')
                        ->whereColumn('tm.tenant_id', 'tura.tenant_id')
                        ->whereColumn('tm.user_id', 'tura.user_id')
                        ->where('tm.tenant_id', $tenantId)->where('tm.user_id', $user->id)
                        ->where('tm.status', 'active');
                })
                ->where('roles.scope', 'tenant')->where('roles.tenant_id', $tenantId)->where('roles.is_active', true)
                ->where(fn ($q) => $q->whereNull('tura.starts_at')->orWhere('tura.starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull('tura.ends_at')->orWhere('tura.ends_at', '>', $now))
                ->pluck('tura.role_id')->all());

            $ids = array_merge($ids, DB::table('tenant_group_role_assignments as tgra')
                ->join('tenant_group_memberships as tgm', function ($join): void {
                    $join->on('tgm.tenant_id', '=', 'tgra.tenant_id')->on('tgm.group_id', '=', 'tgra.group_id');
                })
                ->join('tenant_groups as tg', function ($join): void {
                    $join->on('tg.tenant_id', '=', 'tgra.tenant_id')->on('tg.id', '=', 'tgra.group_id');
                })
                ->join('roles', 'roles.id', '=', 'tgra.role_id')
                ->where('tgra.tenant_id', $tenantId)->where('tgm.user_id', $user->id)
                ->where('tgra.status', 'active')->whereNull('tgra.revoked_at')
                ->where('tgm.status', 'active')->where('tg.is_active', true)->whereNull('tg.deleted_at')
                ->whereExists(function ($membership) use ($user, $tenantId): void {
                    $membership->selectRaw('1')->from('tenant_memberships as tm')
                        ->whereColumn('tm.tenant_id', 'tgra.tenant_id')
                        ->whereColumn('tm.user_id', 'tgm.user_id')
                        ->where('tm.tenant_id', $tenantId)->where('tm.user_id', $user->id)
                        ->where('tm.status', 'active');
                })
                ->where('roles.scope', 'tenant')->where('roles.tenant_id', $tenantId)->where('roles.is_active', true)
                ->where(fn ($q) => $q->whereNull('tgra.starts_at')->orWhere('tgra.starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull('tgra.ends_at')->orWhere('tgra.ends_at', '>', $now))
                ->pluck('tgra.role_id')->all());

            $ids = array_merge($ids, DB::table('tenant_policy_assignments as tpa')
                ->join('roles', 'roles.id', '=', 'tpa.role_id')
                ->where('tpa.tenant_id', $tenantId)->where('tpa.assignment_type', 'role')
                ->where('tpa.status', 'active')->whereNull('tpa.revoked_at')
                ->when($applicationId !== null, function ($query) use ($applicationId): void {
                    $query->where(function ($scope) use ($applicationId): void {
                        $scope->whereNull('tpa.application_id')->orWhere('tpa.application_id', $applicationId);
                    });
                })
                ->whereExists(function ($membership) use ($user, $tenantId): void {
                    $membership->selectRaw('1')->from('tenant_memberships as tm')
                        ->where('tm.tenant_id', $tenantId)->where('tm.user_id', $user->id)
                        ->where('tm.status', 'active');
                })
                ->where('roles.scope', 'tenant')->where('roles.tenant_id', $tenantId)->where('roles.is_active', true)
                ->where(fn ($q) => $q->whereNull('tpa.starts_at')->orWhere('tpa.starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull('tpa.ends_at')->orWhere('tpa.ends_at', '>', $now))
                ->pluck('tpa.role_id')->all());
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($applicationId !== null && $ids !== []) {
            $ids = Role::query()->whereIn('id', $ids)
                ->where(fn ($query) => $query->whereNull('application_id')->orWhere('application_id', $applicationId))
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
        }
        return $ids;
    }

    /**
     * Resolve first-class tenant-scoped direct grants and tenant permission
     * policies. Resource-specific scope types are intentionally not treated as
     * tenant-wide grants; their owning resource policy must evaluate them.
     */
    private function hasScopedPermissionAssignment(
        User $user,
        string $permissionSlug,
        int|string|null $tenantId,
        ?int $applicationId
    ): bool {
        if ($tenantId === null
            || !Schema::hasTable('scoped_permission_assignments')
            || !Schema::hasTable('tenant_memberships')) {
            return false;
        }

        $isMember = DB::table('tenant_memberships')
            ->where('tenant_id', $tenantId)->where('user_id', $user->id)
            ->where('status', 'active')->exists();
        if (!$isMember) {
            return false;
        }

        $permission = Permission::query()
            ->where('slug', $permissionSlug)->where('is_active', true)
            ->where(function ($scope) use ($tenantId): void {
                $scope->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
            })
            ->when($applicationId !== null, function ($application) use ($applicationId): void {
                $application->where(function ($scope) use ($applicationId): void {
                    $scope->whereNull('application_id')->orWhere('application_id', $applicationId);
                });
            }, fn ($application) => $application->whereNull('application_id'))
            ->first(['id']);
        if (!$permission) {
            return false;
        }

        $now = now();
        $effective = function ($query) use ($now): void {
            $query->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));
        };

        $direct = DB::table('scoped_permission_assignments as spa')
            ->where('spa.tenant_id', $tenantId)
            ->where('spa.permission_id', $permission->id)
            ->where('spa.scope_type', 'tenant')->where('spa.scope_id', $tenantId)
            ->where(function ($application) use ($applicationId): void {
                $application->whereNull('spa.application_id');
                if ($applicationId !== null) {
                    $application->orWhere('spa.application_id', $applicationId);
                }
            })
            ->where($effective)
            ->where(function ($subject) use ($user, $tenantId): void {
                $subject->where(function ($q) use ($user): void {
                    $q->where('spa.subject_type', 'user')->where('spa.subject_id', $user->id);
                })->orWhere(function ($q) use ($user, $tenantId): void {
                    $q->where('spa.subject_type', 'group')
                        ->whereExists(function ($membership) use ($user, $tenantId): void {
                            $membership->selectRaw('1')->from('tenant_group_memberships as tgm')
                                ->join('tenant_groups as tg', function ($join): void {
                                    $join->on('tg.id', '=', 'tgm.group_id')
                                        ->on('tg.tenant_id', '=', 'tgm.tenant_id');
                                })
                                ->whereColumn('tgm.group_id', 'spa.subject_id')
                                ->where('tgm.tenant_id', $tenantId)->where('tgm.user_id', $user->id)
                                ->where('tgm.status', 'active')->where('tg.is_active', true)->whereNull('tg.deleted_at');
                        });
                });
            })->exists();
        if ($direct) {
            return true;
        }

        if (!Schema::hasTable('tenant_policy_assignments')) {
            return false;
        }

        return DB::table('tenant_policy_assignments as tpa')
            ->where('tpa.tenant_id', $tenantId)->where('tpa.assignment_type', 'permission')
            ->where('tpa.permission_id', $permission->id)
            ->where('tpa.status', 'active')->whereNull('tpa.revoked_at')
            ->where(function ($application) use ($applicationId): void {
                $application->whereNull('tpa.application_id');
                if ($applicationId !== null) {
                    $application->orWhere('tpa.application_id', $applicationId);
                }
            })
            ->where(fn ($q) => $q->whereNull('tpa.starts_at')->orWhere('tpa.starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('tpa.ends_at')->orWhere('tpa.ends_at', '>', $now))
            ->exists();
    }

    /**
     * Evaluate permissions inherited through first-class tenant user, group,
     * and tenant role assignments. Only tenant-owned roles are considered
     * here; platform roles continue through the established legacy scope gate.
     */
    private function hasTenantAssignedRolePermission(
        User $user,
        string $permissionSlug,
        int|string|null $tenantId,
        ?int $applicationId
    ): bool {
        if ($tenantId === null
            || !Schema::hasTable('tenant_user_role_assignments')
            || !Schema::hasTable('tenant_memberships')) {
            return false;
        }

        // Tenant-owned role membership is never portable between tenants,
        // including legacy role pivots that predate first-class assignments.
        $isMember = DB::table('tenant_memberships')
            ->where('tenant_id', $tenantId)->where('user_id', $user->id)
            ->where('status', 'active')->exists();
        if (!$isMember) {
            return false;
        }

        $roleIds = $this->effectiveRoleIdsForUser($user, $tenantId, $applicationId);
        if ($roleIds === []) {
            return false;
        }

        return Role::query()
            ->whereIn('roles.id', $roleIds)
            ->where('roles.scope', 'tenant')->where('roles.tenant_id', $tenantId)
            ->where('roles.is_active', true)
            ->where(function ($application) use ($applicationId): void {
                $application->whereNull('roles.application_id');
                if ($applicationId !== null) {
                    $application->orWhere('roles.application_id', $applicationId);
                }
            })
            ->whereHas('permissions', function ($permission) use ($permissionSlug, $tenantId, $applicationId): void {
                $permission->where('slug', $permissionSlug)->where('is_active', true)
                    ->where(function ($scope) use ($tenantId): void {
                        $scope->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
                    })
                    ->when($applicationId !== null, function ($app) use ($applicationId): void {
                        $app->where(function ($q) use ($applicationId): void {
                            $q->whereNull('application_id')->orWhere('application_id', $applicationId);
                        });
                    });
            })->exists();
    }

    /**
     * Resolve a platform application grant only when its Owner-signed
     * challenge was independently approved and consumed. These records are
     * additive to the canonical app.{slug}.access permission path.
     */
    private function hasApprovedPlatformAccessAssignment(User $user, int $applicationId, int|string|null $tenantId): bool
    {
        $effectiveRoleIds = $this->effectiveRoleIdsForUser($user, $tenantId, $applicationId);
        // Membership state participates in the cache key so suspension,
        // revocation or removal cannot leave a previously cached tenant grant
        // effective until the ordinary authorization-cache TTL expires.
        $membership = $tenantId === null ? null : DB::table('tenant_memberships')
            ->where('tenant_id', $tenantId)->where('user_id', $user->id)
            ->first(['status', 'updated_at']);
        $membershipFingerprint = $tenantId === null
            ? 'global'
            : ($membership === null
                ? 'missing'
                : hash('sha256', (string) $membership->status.'|'.(string) $membership->updated_at));
        $cacheKey = sprintf(
            'auth:platform_access_assignment:%d:%d:%s:%s',
            $user->id,
            $applicationId,
            $tenantId ?: 'null',
            $membershipFingerprint,
        );
        $this->addUserCacheKey($user, $cacheKey);

        return $this->cache->remember($cacheKey, self::CACHE_DURATION, function () use ($user, $applicationId, $tenantId, $effectiveRoleIds): bool {
            $query = DB::table('platform_access_assignments as paa')
                ->where('paa.application_id', $applicationId)
                ->where('paa.status', 'active')
                ->where(function ($scope) use ($user): void {
                    $scope->whereNull('paa.tenant_id')->orWhereExists(function ($membership) use ($user): void {
                        $membership->selectRaw('1')->from('tenant_memberships as tm')
                            ->whereColumn('tm.tenant_id', 'paa.tenant_id')
                            ->where('tm.user_id', $user->id)->where('tm.status', 'active');
                    });
                })
                ->whereNotNull('paa.approved_by')
                ->whereColumn('paa.approved_by', '!=', 'paa.granted_by')
                ->whereNotNull('paa.approval_reference')
                ->whereNotNull('paa.owner_signature_verified_at')
                ->whereNull('paa.revoked_at')
                ->where(function ($q): void {
                    $q->whereNull('paa.starts_at')->orWhere('paa.starts_at', '<=', now());
                })
                ->where(function ($q): void {
                    $q->whereNull('paa.ends_at')->orWhere('paa.ends_at', '>', now());
                })
                ->whereExists(function ($challenge): void {
                    $challenge->selectRaw('1')->from('platform_access_approval_challenges as pac')
                        ->whereColumn('pac.assignment_id', 'paa.id')
                        ->whereColumn('pac.challenge_uuid', 'paa.approval_reference')
                        ->whereColumn('pac.requester_id', 'paa.granted_by')
                        ->whereColumn('pac.approved_by', 'paa.approved_by')
                        ->whereColumn('pac.owner_signer_id', '!=', 'pac.requester_id')
                        ->whereColumn('pac.owner_signer_id', '!=', 'pac.approved_by')
                        ->whereNotNull('pac.owner_signed_at')
                        ->whereNotNull('pac.consumed_at')
                        ->where('pac.status', 'consumed');
                })
                ->where(function ($subjects) use ($user, $tenantId, $effectiveRoleIds): void {
                    $subjects->where(function ($q) use ($user, $tenantId): void {
                        $q->where('paa.subject_type', 'user')->where('paa.subject_id', $user->id)
                            ->where(function ($scope) use ($tenantId): void {
                                $scope->whereNull('paa.tenant_id');
                                if ($tenantId !== null) {
                                    $scope->orWhere('paa.tenant_id', $tenantId);
                                }
                            });
                    });

                    if ($effectiveRoleIds !== []) {
                        $subjects->orWhere(function ($q) use ($effectiveRoleIds, $tenantId): void {
                            $q->where('paa.subject_type', 'role')
                                ->whereIn('paa.subject_id', $effectiveRoleIds)
                                ->where(function ($scope) use ($tenantId): void {
                                    $scope->whereNull('paa.tenant_id');
                                    if ($tenantId !== null) {
                                        $scope->orWhere('paa.tenant_id', $tenantId);
                                    }
                                });
                        });
                    }

                    if ($tenantId !== null) {
                        $subjects->orWhere(function ($q) use ($user, $tenantId): void {
                            $q->where('paa.subject_type', 'group')->where('paa.tenant_id', $tenantId)
                                ->whereExists(function ($members) use ($user, $tenantId): void {
                                    $members->selectRaw('1')->from('tenant_group_memberships as tgm')
                                        ->join('tenant_groups as tg', 'tg.id', '=', 'tgm.group_id')
                                        ->whereColumn('tgm.group_id', 'paa.subject_id')
                                        ->where('tgm.tenant_id', $tenantId)
                                        ->where('tgm.user_id', $user->id)
                                        ->where('tgm.status', 'active')
                                        ->where('tg.is_active', true)->whereNull('tg.deleted_at');
                                });
                        });
                        $subjects->orWhere(function ($q) use ($user, $tenantId): void {
                            $q->where('paa.subject_type', 'tenant')
                                ->where('paa.subject_id', $tenantId)
                                ->where('paa.tenant_id', $tenantId)
                                ->whereExists(function ($members) use ($user, $tenantId): void {
                                    $members->selectRaw('1')->from('tenant_memberships as tm')
                                        ->where('tm.tenant_id', $tenantId)
                                        ->where('tm.user_id', $user->id)
                                        ->where('tm.status', 'active');
                                });
                        });
                    }
                });

            return $query->exists();
        });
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
    /**
     * Apply effective assignment validity and scope to legacy role-derived grants.
     * The compatibility branch permits old pivot-only records only when no
     * first-class assignment record exists for that user/role pair.
     */
    private function applyRoleAssignmentScope(
        $query,
        User $user,
        int|string|null $tenantId,
        ?int $applicationId,
        bool $permissionCheck,
        ?string $permissionSlug
    ) {
        if (!Schema::hasTable('user_role_assignments')) {
            return $query;
        }

        $commonEntryPermissions = [
            'app.app.access', 'app.launcher.access', 'app.portal.access',
            'app.finance.access', 'app.arna.access', 'notifications.view',
            'announcement.view', 'user.profile.view',
        ];
        $isCommonEntry = $permissionCheck && in_array($permissionSlug, $commonEntryPermissions, true);

        $assignments = DB::table('user_role_assignments as ura')
            ->join('roles as assignment_role', 'assignment_role.id', '=', 'ura.role_id')
            ->where('ura.user_id', $user->id)
            ->where('ura.status', 'active')
            ->whereNull('ura.revoked_at')
            ->where(function ($q): void {
                $q->whereNull('ura.starts_at')->orWhere('ura.starts_at', '<=', now());
            })
            ->where(function ($q): void {
                $q->whereNull('ura.expires_at')->orWhere('ura.expires_at', '>', now());
            })
            ->where(function ($q): void {
                $now = now()->toIso8601String();
                $q->where('ura.scope_type', '!=', 'committee')
                    ->orWhere(function ($mandate) use ($now): void {
                        $mandate->whereNotNull('ura.mandate->authority')
                            ->where('ura.mandate->authority', '!=', '')
                            ->whereNotNull('ura.mandate->starts_at')
                            ->where('ura.mandate->starts_at', '<=', $now)
                            ->whereNotNull('ura.mandate->ends_at')
                            ->where('ura.mandate->ends_at', '>', $now);
                    });
            })
            ->where(function ($scope): void {
                $scope->where(fn ($q) => $q->where('ura.scope_type', 'platform')->whereNull('ura.tenant_id')->whereNull('ura.application_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'tenant')->whereNotNull('ura.tenant_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'application')->whereNotNull('ura.application_id')->where(function ($tenantScope): void {
                        $tenantScope->where('assignment_role.slug', 'platform_admin')->orWhereNotNull('ura.tenant_id');
                    }))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'department')->whereNotNull('ura.tenant_id')->whereNotNull('ura.department_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'financial_entity')->whereNotNull('ura.tenant_id')->whereNotNull('ura.financial_entity_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'hr_unit')->whereNotNull('ura.tenant_id')->whereNotNull('ura.hr_unit_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'governance_body')->whereNotNull('ura.tenant_id')->whereNotNull('ura.governance_body_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'position')->whereNotNull('ura.tenant_id')->whereNotNull('ura.position_id'))
                    ->orWhere(fn ($q) => $q->where('ura.scope_type', 'committee')->whereNotNull('ura.tenant_id')->whereNotNull('ura.committee_id')->whereNotNull('ura.mandate'));
            })
            ->where(function ($roleScope): void {
                $roleScope->where(fn ($q) => $q->where('assignment_role.slug', 'super_admin')->where('ura.scope_type', 'platform'))
                    ->orWhere(fn ($q) => $q->where('assignment_role.slug', 'platform_admin')->where('ura.scope_type', 'application'))
                    ->orWhere(fn ($q) => $q->where('assignment_role.slug', 'manager')->where('ura.scope_type', 'department'))
                    ->orWhere(fn ($q) => $q->whereIn('assignment_role.slug', ['finance_manager', 'cashier'])->where('ura.scope_type', 'financial_entity'))
                    ->orWhere(fn ($q) => $q->where('assignment_role.slug', 'hr_manager')->where('ura.scope_type', 'hr_unit'))
                    ->orWhere(fn ($q) => $q->where('assignment_role.slug', 'committee')->where('ura.scope_type', 'committee'))
                    ->orWhere(fn ($q) => $q->whereNotIn('assignment_role.slug', ['super_admin', 'platform_admin', 'manager', 'finance_manager', 'cashier', 'hr_manager', 'committee'])
                        ->whereColumn('ura.scope_type', 'assignment_role.scope'));
            })
            ->when($tenantId === null, fn ($q) => $q->whereNull('ura.tenant_id'))
            ->when($tenantId !== null, fn ($q) => $q->where(function ($scope) use ($tenantId): void {
                $scope->whereNull('ura.tenant_id')->orWhere('ura.tenant_id', $tenantId);
            }))
            ->when($permissionCheck, function ($q) use ($applicationId, $isCommonEntry): void {
                $q->where(function ($scope) use ($applicationId, $isCommonEntry): void {
                    // Common application entry is intentionally shared by all
                    // eligible roles. It does not grant page, action or data
                    // authority. Every non-entry permission remains restricted
                    // to the platform_admin's exact assigned application.
                    $scope->where('assignment_role.slug', '!=', 'platform_admin');
                    if ($isCommonEntry) {
                        $scope->orWhere('assignment_role.slug', 'platform_admin');
                    } else {
                        $platformApplicationId = $applicationId ?? $this->resolveApplicationId('admin');
                        if ($platformApplicationId !== null) {
                            $scope->orWhere(function ($platformScope) use ($platformApplicationId): void {
                                $platformScope->where('assignment_role.slug', 'platform_admin')
                                    ->where('ura.application_id', $platformApplicationId);
                            });
                        }
                    }
                });
            })
            ->select('ura.role_id');

        return $query->where(function ($scope) use ($assignments, $user): void {
            $scope->whereIn('roles.id', $assignments)
                ->orWhereNotExists(function ($legacy) use ($user): void {
                    $legacy->selectRaw('1')
                        ->from('user_role_assignments as legacy_assignment')
                        ->whereColumn('legacy_assignment.role_id', 'roles.id')
                        ->where('legacy_assignment.user_id', $user->id);
                });
        });
    }

    private function resolvePermissionApplicationId(string $permissionSlug): ?int
    {
        if (str_starts_with($permissionSlug, 'app.') && str_ends_with($permissionSlug, '.access')) {
            $applicationSlug = substr($permissionSlug, 4, -7);
            return $this->resolveApplicationId($applicationSlug);
        }

        $cacheKey = sprintf('auth:permission_app_id:%s', $permissionSlug);

        return $this->cache->remember($cacheKey, self::CACHE_DURATION, function () use ($permissionSlug): ?int {
            $applicationId = Permission::where('slug', $permissionSlug)->value('application_id');
            if ($applicationId !== null) {
                return (int) $applicationId;
            }

            // Domain permissions are associated with their owning platform even
            // when an older catalogue row has no explicit application_id.
            $applicationPrefixes = [
                'finance.' => 'finance',
                'hr.' => 'hr',
                'people.' => 'hr',
                'calendar.' => 'calendar',
                'task.' => 'app',
                'documents.' => 'app',
                'governance.' => 'app',
                'shareholder.' => 'portal',
                'wallet.' => 'finance',
                'loan.' => 'finance',
                'file.' => 'app',
                'organization.' => 'app',
                'platform.access.' => 'admin',
                'public-content.' => 'admin',
                'user.' => 'admin',
                'role.' => 'admin',
                'permission.' => 'admin',
                'application.' => 'admin',
                'audit.' => 'admin',
                'announcement.' => 'admin',
                'security.' => 'admin',
            ];
            if ($permissionSlug === 'audit.view') {
                return $this->resolveApplicationId('admin');
            }

            foreach ($applicationPrefixes as $prefix => $applicationSlug) {
                if (str_starts_with($permissionSlug, $prefix)) {
                    return $this->resolveApplicationId($applicationSlug);
                }
            }

            return null;
        });
    }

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