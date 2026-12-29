<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

/**
 * The launcher is available to every authenticated active tenant member.
 * Its destinations are filtered by the same effective authorization resolver
 * used by destination API middleware.
 */
final class ApplicationController extends Controller
{
    public function index(Request $request, AuthorizationService $authorization): JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->is_active) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'AUTH_APPLICATION_DENIED', 'message' => 'An active account is required.'],
            ], 403)->header('Cache-Control', 'private, no-store');
        }

        $applications = PlatformApplication::query()
            ->where('is_active', true)
            ->where('is_frontend_ready', true)
            ->whereNull('deleted_at')
            ->orderBy('display_order')
            ->get()
            ->filter(fn (PlatformApplication $application): bool =>
                $authorization->canAccessApplication($application->slug, $user, arna_tenant_id())
            )
            ->values();

        return response()->json([
            'success' => true,
            'data' => $applications->map(static fn (PlatformApplication $application): array => [
                'slug' => $application->slug,
                'name_am' => $application->name_am,
                'name_en' => $application->name_en,
                'description_am' => $application->description_am,
                'description_en' => $application->description_en,
                'domain' => $application->domain,
                'is_active' => (bool) $application->is_active,
                'is_frontend_ready' => (bool) $application->is_frontend_ready,
                'icon_key' => $application->icon_key,
                'category' => $application->category,
                'display_order' => (int) $application->display_order,
            ])->all(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
