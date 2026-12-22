<?php

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Services\UniversalDashboardV2RuntimeService;
use MaaleArna\Arna\Core\Exceptions\AuthenticationException;

final class UniversalDashboardV2Controller extends Controller
{
    public function __construct(private readonly UniversalDashboardV2RuntimeService $runtime) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->runtime->discover($this->authenticatedUser($request)),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function composition(Request $request, string $nodeId): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->runtime->compose($this->authenticatedUser($request), $nodeId),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        if (!$user instanceof User) throw AuthenticationException::unauthenticated();
        return $user;
    }
}
