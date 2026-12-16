<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

/** Checks authenticated access to a platform application.
 *
 * Requires the application slug used by the auth.application route alias.
 * Place after authentication and, when applicable, tenant-context middleware.
 *
 * @package MaaleArna\Arna\Core\Authorization\Middleware
 */
final class CheckApplicationAccess
{
    /**
     * The authorization service used to perform the access check.
     *
     * @var AuthorizationService
     */
    private AuthorizationService $authService;

    /**
     * Create a new CheckApplicationAccess instance.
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
     * @param string $applicationSlug The slug of the platform application.
     * @return mixed
     */
    public function handle(Request $request, Closure $next, string $applicationSlug): mixed
    {
        // 1. Require an authenticated user.
        $user = $request->user();
        if (!$user) {
            Log::warning('CheckApplicationAccess: Unauthenticated request blocked.', [
                'application' => $applicationSlug,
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

        // 2. Check application access in the resolved authorization context.
        $canAccess = $this->authService->canAccessApplication(
            $applicationSlug,
            $user
        );

        // 3. Reject users without application access.
        if (!$canAccess) {
            Log::warning('CheckApplicationAccess: Access denied.', [
                'user_id' => $user->id,
                'application' => $applicationSlug,
                'ip' => $request->ip(),
                'url' => $request->fullUrl(),
            ]);

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'AUTH_APPLICATION_DENIED',
                    'message' => sprintf(
                        'Access to application "%s" is required.',
                        $applicationSlug
                    ),
                ],
            ], 403);
        }

        // 4. Log the grant and continue.
        Log::debug('CheckApplicationAccess: Access granted.', [
            'user_id' => $user->id,
            'application' => $applicationSlug,
        ]);

        return $next($request);
    }
}