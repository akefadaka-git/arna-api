<?php
declare(strict_types=1);
namespace App\Http\Controllers\Dashboard;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Services\DashboardFamilyCompositionService;
use MaaleArna\Arna\Core\Exceptions\AuthenticationException;
final class DashboardFamilyController extends Controller {
    public function __construct(private readonly DashboardFamilyCompositionService $families) {}
    public function index(Request $request): JsonResponse {
        return response()->json(['success' => true, 'data' => $this->families->discover($this->authenticatedUser($request))]);
    }
    public function composition(Request $request, string $familyId): JsonResponse {
        return response()->json(['success' => true, 'data' => $this->families->compose($this->authenticatedUser($request), $familyId)]);
    }
    private function authenticatedUser(Request $request): User {
        $user = $request->user();
        if (!$user instanceof User) throw AuthenticationException::unauthenticated();
        return $user;
    }
}