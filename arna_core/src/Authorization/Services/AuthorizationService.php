<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Services;

use Illuminate\Contracts\Cache\Repository as CacheContract;
use Illuminate\Support\Facades\Cache;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Exceptions\AuthorizationException;

/**
 * Central RBAC decision service for direct and role-derived permissions.
 * Callers use this service rather than querying authorization models directly.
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
     * Check direct or role-derived permission grants within tenant and application scope.
     * Null tenant context resolves through arna_tenant_id(); HTTP context is middleware-owned.
     *
     * A null permission tenant/application is global. This service evaluates grants but
     * does not establish tenant membership; tenant.membership middleware enforces that boundary.
     * Results are cached by user, permission, tenant, and application for targeted invalidation.
     *
     * @param string $permissionSlug
     * @param User|null $user
     * @param int|string|null $tenantId
     * @param string|null $applicationSlug
     * @return bool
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

        // Register before remember() so failed loads remain invalidatable and repeat checks avoid registry writes.

        $this->addUserCacheKey($user, $cacheKey);

        return $this->cache->remember($cacheKey, self::CACHE_DURATION, function () use (
            $user,
            $permissionSlug,
            $tenantId,
            $applicationId
        ) {
            // 01. Check directly assigned permissions first.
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

            // 02. Check role-derived permissions with the same tenant/application scope.
            return $user->roles()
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

        return $user->roles()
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
     * Delete all tracked permission-result keys for a user, then forget the registry.
     * Call after direct grants, role assignments, role-permission changes, deactivation,
     * deletion, or tenant moves; role changes also require invalidating affected users.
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
     * WARNING: flush() clears the entire configured cache store (P1-A5-FLUSH-001).
     * Replace with targeted auth:app_id:* invalidation before production use.
     * @return void
     */
    public function clearApplicationCache(): void
    {
        // WARNING: flush() clears the entire configured cache store, not only authorization entries.
        $this->cache->flush(); // Heavy-handed; use with caution. See P1-A5-FLUSH-001.
    }

    // =========================================================================
    // PRIVATE HELPERS
    // =========================================================================

        /**
     * Reject explicit tenant selectors that differ from middleware-established HTTP context.
     * Non-HTTP jobs retain explicit tenant scope; missing HTTP context fails closed.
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
     * Read tracked per-user cache keys; the registry key itself is excluded and forgotten separately.
     *
     * @param User $user
     * @return array<int, string>
     */
    private function getUserCacheKeys(User $user): array
    {
        $keys = $this->cache->get($this->registryKeyFor($user), []);

        return is_array($keys) ? array_values($keys) : [];
    }

        /**
     * Register a cache key once; the registry TTL must outlive permission-result entries.
     *
     * @param User $user
     * @param string $cacheKey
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