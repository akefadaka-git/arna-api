<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionTallyService;

final class GovernanceElectionTallyController extends Controller
{
    public function index(Request $request, int $election, GovernanceElectionTallyService $service): JsonResponse
    {
        return response()->json(['data' => $service->records($this->tenantId(), $election)]);
    }

    public function prepare(Request $request, int $election, GovernanceElectionTallyService $service): JsonResponse
    {
        $data = $request->validate([
            'reconciliation' => ['required', 'array'],
            'reconciliation.issued' => ['required', 'integer', 'min:0'],
            'reconciliation.cast' => ['required', 'integer', 'min:0'],
            'reconciliation.spoiled' => ['required', 'integer', 'min:0'],
            'reconciliation.unused' => ['required', 'integer', 'min:0'],
            'reconciliation.returned' => ['required', 'integer', 'min:0'],
            'reconciliation.valid' => ['required', 'integer', 'min:0'],
            'reconciliation.invalid' => ['required', 'integer', 'min:0'],
            'reconciliation.challenged' => ['required', 'integer', 'min:0'],
            'candidate_tallies' => ['required', 'array', 'min:1'],
            'candidate_tallies.*.candidate_id' => ['required', 'integer', 'min:1'],
            'candidate_tallies.*.votes' => ['required', 'integer', 'min:0'],
            'candidate_tallies.*.voting_weight' => ['required', 'numeric', 'min:0'],
            'tally_sheet_reference' => ['required', 'string', 'max:200'],
            'teller_signature_reference' => ['required', 'string', 'max:200'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        return response()->json(['data' => $service->prepare(
            $this->tenantId(), $election, $data['reconciliation'], $data['candidate_tallies'],
            $data['tally_sheet_reference'], $data['teller_signature_reference'], $data['reason'], $this->actor($request),
        )], 201);
    }

    public function approve(Request $request, int $election, int $tally, GovernanceElectionTallyService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        return response()->json(['data' => $service->approve($this->tenantId(), $election, $tally, $data['reason'], $this->actor($request))]);
    }

    public function recount(Request $request, int $election, int $tally, GovernanceElectionTallyService $service): JsonResponse
    {
        $data = $request->validate([
            'reconciliation' => ['required', 'array'],
            'reconciliation.issued' => ['required', 'integer', 'min:0'],
            'reconciliation.cast' => ['required', 'integer', 'min:0'],
            'reconciliation.spoiled' => ['required', 'integer', 'min:0'],
            'reconciliation.unused' => ['required', 'integer', 'min:0'],
            'reconciliation.returned' => ['required', 'integer', 'min:0'],
            'reconciliation.valid' => ['required', 'integer', 'min:0'],
            'reconciliation.invalid' => ['required', 'integer', 'min:0'],
            'reconciliation.challenged' => ['required', 'integer', 'min:0'],
            'candidate_tallies' => ['required', 'array', 'min:1'],
            'candidate_tallies.*.candidate_id' => ['required', 'integer', 'min:1'],
            'candidate_tallies.*.votes' => ['required', 'integer', 'min:0'],
            'candidate_tallies.*.voting_weight' => ['required', 'numeric', 'min:0'],
            'tally_sheet_reference' => ['required', 'string', 'max:200'],
            'teller_signature_reference' => ['required', 'string', 'max:200'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        return response()->json(['data' => $service->prepare(
            $this->tenantId(), $election, $data['reconciliation'], $data['candidate_tallies'],
            $data['tally_sheet_reference'], $data['teller_signature_reference'], $data['reason'], $this->actor($request),
            'recount', $tally,
        )], 201);
    }

    public function certify(Request $request, int $election, GovernanceElectionTallyService $service): JsonResponse
    {
        $data = $request->validate([
            'tally_record_id' => ['required', 'integer', 'min:1'],
            'evidence_reference' => ['required', 'string', 'max:200'],
            'reason' => ['required', 'string', 'min:20', 'max:2000'],
        ]);
        return response()->json(['data' => $service->certify(
            $this->tenantId(), $election, (int) $data['tally_record_id'], $data['evidence_reference'], $data['reason'], $this->actor($request),
        )], 201);
    }

    public function result(Request $request, int $election, GovernanceElectionTallyService $service): JsonResponse
    {
        return response()->json(['data' => $service->publishedResult($this->tenantId(), $election)]);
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
