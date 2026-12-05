<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionElectorateAcceptanceService;

final class GovernanceElectionElectorateAcceptanceController extends Controller
{
    public function prepare(Request $request, int $election, GovernanceElectionElectorateAcceptanceService $service): JsonResponse
    {
        $data = $request->validate([
            'snapshot_id' => ['required', 'integer', 'min:1'],
            'legal_evidence' => ['required', 'array', 'min:4'],
            'legal_evidence.*.type' => ['required', 'string'],
            'legal_evidence.*.file_id' => ['required', 'integer', 'min:1'],
            'legal_evidence.*.sha256' => ['required', 'regex:/^[a-f0-9]{64}$/i'],
        ]);
        return response()->json(['data' => $service->prepare(
            $this->tenantId(), $election, (int) $data['snapshot_id'], $data['legal_evidence'], $this->actor($request),
        )], 201);
    }

    public function accept(Request $request, int $election, int $acceptance, GovernanceElectionElectorateAcceptanceService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:20', 'max:2000']]);
        return response()->json(['data' => $service->accept(
            $this->tenantId(), $election, $acceptance, $data['reason'], $this->actor($request),
        )]);
    }

    public function issue(Request $request, int $election, GovernanceElectionElectorateAcceptanceService $service): JsonResponse
    {
        $data = $request->validate(['entitlement_claim_id' => ['required', 'integer', 'min:1']]);
        return response()->json(['data' => $service->issueCredential(
            $this->tenantId(), $election, (int) $data['entitlement_claim_id'], $this->actor($request),
        )], 201);
    }

    public function cast(Request $request, int $election, GovernanceElectionElectorateAcceptanceService $service): JsonResponse
    {
        $data = $request->validate([
            'credential' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
            'choice' => ['required', 'array', 'min:1'],
        ]);
        return response()->json(['data' => $service->castSyntheticBallot($election, $data['credential'], $data['choice'])], 201);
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
