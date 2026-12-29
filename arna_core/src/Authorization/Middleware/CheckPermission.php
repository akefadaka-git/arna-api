<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

/** Checks a user's permission before allowing route access.
 *
 * Requires the permission slug from auth.permission and should follow
 * authentication and, where needed, tenant-context middleware.
 *
 * @package MaaleArna\Arna\Core\Authorization\Middleware
 */
final class CheckPermission
{
    /**
     * The authorization service used to perform the permission check.
     *
     * @var AuthorizationService
     */
    private AuthorizationService $authService;

    /**
     * Create a new CheckPermission instance.
     *
     * @param AuthorizationService $authService
     */
    public function __construct(AuthorizationService $authService)
    {
        $this->authService = $authService;
    }

    /**
     * Handle an incoming request.
     *
     * @param Request $request
     * @param Closure $next
     * @param string $permissionSlug The required permission slug.
     * @return mixed
     */
    public function handle(Request $request, Closure $next, string $permissionSlug): mixed
    {
        // 1. Require an authenticated user.
        $user = $request->user();
        if (!$user) {
            Log::warning('CheckPermission: Unauthenticated request blocked.', [
                'permission' => $permissionSlug,
                'ip' => $request->ip(),
                'url' => $request->fullUrl(),
            ]);

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'AUTH_REQUIRED',
                    'message' => 'Authentication required.',
                ],
            ], 401);
        }

        // 2. Check direct and role-derived grants in the current context.
        $hasPermission = $this->authService->hasPermission($permissionSlug, $user);

        // 3. Reject users without the required permission.
        if (!$hasPermission) {
            Log::warning('CheckPermission: Permission denied.', [
                'user_id' => $user->id,
                'permission' => $permissionSlug,
                'ip' => $request->ip(),
                'url' => $request->fullUrl(),
            ]);

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'AUTH_PERMISSION_DENIED',
                    'message' => 'You are not authorized to perform this action.',
                ],
            ], 403);
        }

        // 4. Log the grant and continue.
        Log::debug('CheckPermission: Permission granted.', [
            'user_id' => $user->id,
            'permission' => $permissionSlug,
        ]);

        return $next($request);
    }
}