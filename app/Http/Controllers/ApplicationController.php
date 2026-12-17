<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

/**
 * Returns active, frontend-ready applications accessible to the current user.
 * Tenant membership is enforced by route middleware; access includes direct
 * and role-derived permissions. The response is the launcher API envelope.
 */
final class ApplicationController extends Controller
{
    /** Returns the user's authorized launcher catalog. */
    public function index(Request $request): JsonResponse
    {

        $user = $request->user();
        $authorization = app(AuthorizationService::class);

        // The central service evaluates active grants and the trusted tenant
        // context. Readiness is a separate deployment-state filter, not a grant.
        $launchable = $authorization->getAccessibleApplications($user)
            ->filter(static fn (PlatformApplication $application): bool => (bool) $application->is_frontend_ready)
            ->sortBy('display_order')
            ->values();

        return response()->json([
            'success' => true,
            'data'    => $launchable->map(static fn (PlatformApplication $application): array => [
                'slug'              => $application->slug,
                'name_am'           => $application->name_am,
                'name_en'           => $application->name_en,
                'description_am'    => $application->description_am,
                'description_en'    => $application->description_en,
                'domain'            => $application->domain,
                'is_active'         => $application->is_active,
                'is_frontend_ready' => $application->is_frontend_ready,
                'icon_key'          => $application->icon_key,
                'category'          => $application->category,
                'display_order'     => $application->display_order,
            ])->all(),
        ]);
    }
}