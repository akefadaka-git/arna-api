<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireProfileOnboarding
{
    private const ALLOWED_ROUTES = [
        'api.auth.profile',
        'api.auth.onboarding.profile',
        'api.user',
        'api.auth.onboarding.complete',
        'api.auth.logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user !== null && (bool) $user->onboarding_required) {
            $routeName = $request->route()?->getName();
            if (! in_array($routeName, self::ALLOWED_ROUTES, true)) {
                return new JsonResponse([
                    'success' => false,
                    'error' => [
                        'code' => 'AUTH_ONBOARDING_REQUIRED',
                        'message' => 'Complete your required profile information before accessing ARNA applications.',
                    ],
                ], 403);
            }
        }

        return $next($request);
    }
}
