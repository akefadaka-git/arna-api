<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use MaaleArna\Arna\Core\Dashboard\Services\UniversalDashboardV2PublicProjectionService;

final class PublicUniversalDashboardV2Controller extends Controller
{
    public function __construct(private readonly UniversalDashboardV2PublicProjectionService $publicProjection) {}

    public function index(): JsonResponse
    {
        $data = $this->publicProjection->discover();
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'public, max-age=60');
    }

    public function composition(string $nodeId): JsonResponse
    {
        $data = $this->publicProjection->compose($nodeId);
        return response()->json(['success' => true, 'data' => $data])
            ->header('Cache-Control', 'public, max-age=60');
    }
}
