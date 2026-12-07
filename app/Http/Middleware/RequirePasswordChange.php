<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && (bool) $user->must_change_password) {
            if ($request->routeIs('api.auth.password.change', 'api.auth.logout', 'api.user')) {
                return $next($request);
            }

            return new JsonResponse([
                'success' => false,
                'error' => [
                    'code' => 'AUTH_PASSWORD_CHANGE_REQUIRED',
                    'message' => 'You must change your temporary password before continuing.',
                ],
                'data' => ['must_change_password' => true],
            ], 403);
        }

        return $next($request);
    }
}
