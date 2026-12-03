<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Authorization\ExecutiveOverviewAccessPolicy;
use MaaleArna\Arna\Core\Dashboard\Registry\DashboardFamilyRegistry;

final class DashboardRegistryController
{
    public function __construct(
        private readonly DashboardFamilyRegistry $registry,
        private readonly ExecutiveOverviewAccessPolicy $audience,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = arna_tenant_id();

        if ($user === null || $tenantId === null) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'TENANT_REQUIRED',
                    'message' => 'A verified tenant context is required.',
                ],
            ], 400)->header('Cache-Control', 'private, no-store');
        }

        // The route permission is necessary but not sufficient: retain the
        // frozen tenant-bound Executive audience policy on this discovery API.
        if (!$this->audience->allows($user, (int) $tenantId)) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'AUTH_PERMISSION_DENIED',
                    'message' => 'You are not authorized to perform this action.',
                ],
            ], 403)->header('Cache-Control', 'private, no-store');
        }

        $dashboards = array_map(
            static fn (array $family): array => [
                'id' => $family['id'],
                'key' => $family['key'],
                'label_key' => $family['label_key'],
                'description_key' => $family['description_key'],
                'delivery_status' => $family['delivery_status'],
                'path' => $family['route_path'],
            ],
            $this->registry->enabled(),
        );

        return response()->json([
            'success' => true,
            'data' => [
                'catalogue_version' => DashboardFamilyRegistry::VERSION,
                'generated_at' => now()->toIso8601String(),
                'dashboards' => $dashboards,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
