<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionVoterRegisterService;

final class GovernanceElectionVoterRegisterController extends Controller
{
    public function index(Request $request, int $election, GovernanceElectionVoterRegisterService $service): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $service->list($this->tenantId(), $election, $this->actor($request))]);
    }

    public function store(Request $request, int $election, GovernanceElectionVoterRegisterService $service): JsonResponse
    {
        $data = $request->validate([
            'source_snapshot_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        return response()->json([
            'success' => true,
            'data' => $service->prepare($this->tenantId(), $election, (int) $data['source_snapshot_id'], $data['reason'], $this->actor($request)),
        ], 201);
    }

    public function show(Request $request, int $election, int $register, GovernanceElectionVoterRegisterService $service): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $service->get($this->tenantId(), $election, $register, $this->actor($request))]);
    }

    public function reconcile(Request $request, int $election, int $register, GovernanceElectionVoterRegisterService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        return response()->json([
            'success' => true,
            'data' => $service->reconcile($this->tenantId(), $election, $register, $data['reason'], $this->actor($request)),
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        return $actor;
    }

    private function tenantId(): int
    {
        abort_unless(function_exists('arna_tenant_id'), 404);
        $tenantId = arna_tenant_id();
        abort_if($tenantId === null || (int) $tenantId < 1, 404);
        return (int) $tenantId;
    }
}
