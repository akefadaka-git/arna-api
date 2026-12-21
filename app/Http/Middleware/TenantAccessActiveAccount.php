<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class TenantAccessActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! (bool) $user->is_active) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'AUTH_ACCOUNT_INACTIVE',
                    'message' => 'An active account is required for tenant access management.',
                ],
            ], 403)->header('Cache-Control', 'private, no-store, max-age=0');
        }

        return $next($request);
    }
}
