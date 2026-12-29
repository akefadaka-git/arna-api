<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionFinalCandidateListApprovalService;

final class GovernanceElectionFinalCandidateListApprovalController extends Controller
{
    public function show(Request $request, int $election, GovernanceElectionFinalCandidateListApprovalService $service): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $service->show(
            $this->tenantId(), $election, $this->actor($request),
        )]);
    }

    public function store(Request $request, int $election, GovernanceElectionFinalCandidateListApprovalService $service): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'decision' => ['required', 'in:approved,returned,deferred'],
            'meeting_date' => ['required', 'date_format:Y-m-d'],
            'minutes_reference' => ['required', 'string', 'min:1', 'max:160'],
            'resolution_number' => ['required', 'string', 'min:1', 'max:120'],
            'authority_reference' => ['required', 'string', 'min:1', 'max:200'],
            'nomination_closure_reference' => ['required', 'string', 'min:1', 'max:200'],
            'eligibility_reference' => ['required', 'string', 'min:1', 'max:200'],
            'cases_reference' => ['required', 'string', 'min:1', 'max:200'],
            'candidate_ids' => ['required', 'array', 'min:1', 'max:500', 'distinct:strict'],
            'candidate_ids.*' => ['required', 'integer', 'min:1'],
            'attestations' => ['required', 'array'],
            'attestations.eligibility_verified' => ['required', 'boolean'],
            'attestations.cases_resolved' => ['required', 'boolean'],
            'attestations.recusals_checked' => ['required', 'boolean'],
            'attestations.authority_verified' => ['required', 'boolean'],
            'rationale' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $approval = $service->record(
            $this->tenantId(), $election, $this->actor($request),
            (int) $data['expected_version'], $data['decision'], $data['meeting_date'],
            $data['minutes_reference'], $data['resolution_number'], $data['authority_reference'],
            $data['nomination_closure_reference'], $data['eligibility_reference'], $data['cases_reference'],
            array_map('intval', $data['candidate_ids']), $data['attestations'], $data['rationale'],
        );

        return response()->json(['success' => true, 'data' => $approval], 201);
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
