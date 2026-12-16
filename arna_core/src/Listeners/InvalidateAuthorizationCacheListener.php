<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Listeners;

use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Events\RolePermissionsChanged;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

/** Clears permission caches for users holding a role whose grants changed.
 *
 * Invalidation is synchronous and chunked. Failures are logged and swallowed
 * so committed role changes do not fail; the 300-second cache TTL is fallback.
 *
 * The listener only invalidates per-user permission caches. It does not mutate
 * grants, write audit/security events, or clear the application-ID cache.
 *
 * Registered explicitly by CoreServiceProvider because this class is outside
 * Laravel's default listener discovery directory.
 *
 * @package MaaleArna\Arna\Core\Listeners
 */
final class InvalidateAuthorizationCacheListener
{
    /** Users processed per cache-invalidation query. */
    private const CHUNK_SIZE = 500;

    /**
     * The authorization service whose per-user caches are being cleared.
     *
     * @var AuthorizationService
     */
    private AuthorizationService $authorizationService;

    /**
     * Create a new listener instance.
     *
     * @param AuthorizationService $authorizationService
     */
    public function __construct(AuthorizationService $authorizationService)
    {
        $this->authorizationService = $authorizationService;
    }

    /** Invalidate tracked caches for users holding the changed role. */
    public function handle(RolePermissionsChanged $event): void
    {
        try {
            User::query()
                ->whereHas('roles', function ($query) use ($event): void {
                    $query->where('roles.id', $event->roleId);
                })
                ->chunkById(self::CHUNK_SIZE, function ($users): void {
                    foreach ($users as $user) {
                        $this->authorizationService->clearUserCache($user);
                    }
                });
        } catch (\Throwable $e) {
            // The listener must never break the request lifecycle.
            // A failed invalidation degrades to the pre-listener state:
            // stale cache entries self-correct within the 300-second TTL.
            Log::error(
                'Failed to invalidate authorization caches after role permission change',
                [
                    'error'         => $e->getMessage(),
                    'role_id'       => $event->roleId,
                    'role_slug'     => $event->roleSlug,
                    'permission_count' => count($event->permissionIds),
                ]
            );
        }
    }
}