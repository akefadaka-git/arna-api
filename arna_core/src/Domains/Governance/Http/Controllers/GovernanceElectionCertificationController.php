<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCertificationService;

final class GovernanceElectionCertificationController extends Controller
{
    public function show(Request $request, int $election, GovernanceElectionCertificationService $service): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $service->show($this->tenantId(), $election, $this->actor($request))]);
    }

    public function ratifications(Request $request, int $election, GovernanceElectionCertificationService $service): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $service->showRatifications($this->tenantId(), $election, $this->actor($request))]);
    }

    public function recordEvidence(Request $request, int $election, GovernanceElectionCertificationService $service): JsonResponse
    {
        $data = $request->validate([
            'evidence_type' => ['required', 'in:legal_electorate,candidate_list,voting_channel,tally,reconciliation,committee_resolution,audit_verification,ratification_authority,ratification_resolution'],
            'document_id' => ['required', 'integer', 'min:1'],
            'source_reference' => ['required', 'string', 'min:5', 'max:200'],
        ]);
        $result = $service->recordEvidence(
            $this->tenantId(), $election, $data['evidence_type'], (int) $data['document_id'],
            $data['source_reference'], $this->actor($request),
        );
        return response()->json(['success' => true, 'data' => $result], 201);
    }

    public function recordRatificationEvidence(Request $request, int $election, GovernanceElectionCertificationService $service): JsonResponse
    {
        $data = $request->validate([
            'evidence_type' => ['required', 'in:ratification_authority,ratification_resolution'],
            'document_id' => ['required', 'integer', 'min:1'],
            'source_reference' => ['required', 'string', 'min:5', 'max:200'],
        ]);
        $result = $service->recordEvidence(
            $this->tenantId(), $election, $data['evidence_type'], (int) $data['document_id'],
            $data['source_reference'], $this->actor($request),
        );
        return response()->json(['success' => true, 'data' => $result], 201);
    }

    public function verifyEvidence(Request $request, int $election, int $evidence, GovernanceElectionCertificationService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $result = $service->verifyEvidence($this->tenantId(), $election, $evidence, $data['reason'], $this->actor($request));
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function prepare(Request $request, int $election, GovernanceElectionCertificationService $service): JsonResponse
    {
        $result = $service->prepareCertification($this->tenantId(), $election, $this->actor($request));
        return response()->json(['success' => true, 'data' => $result], 201);
    }

    public function decide(Request $request, int $election, int $certification, GovernanceElectionCertificationService $service): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'decision' => ['required', 'in:certify,reject'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'quorum_required' => ['required', 'integer', 'min:1', 'max:100'],
            'approving_member_ids' => ['required', 'array', 'min:1', 'max:100'],
            'approving_member_ids.*' => ['integer', 'min:1'],
            'quorum_reference' => ['required', 'string', 'min:3', 'max:200'],
        ]);
        $result = $service->decideCertification(
            $this->tenantId(), $election, $certification, (int) $data['expected_version'],
            $data['decision'], $data['reason'], (int) $data['quorum_required'],
            array_map('intval', $data['approving_member_ids']), $data['quorum_reference'], $this->actor($request),
        );
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function verify(Request $request, int $election, int $certification, GovernanceElectionCertificationService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $result = $service->verifyCertification($this->tenantId(), $election, $certification, $data['reason'], $this->actor($request));
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function ratify(Request $request, int $election, GovernanceElectionCertificationService $service): JsonResponse
    {
        $data = $request->validate([
            'certification_id' => ['required', 'integer', 'min:1'],
            'resolution_evidence_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'max:100'],
            'resolution_reference' => ['required', 'string', 'min:3', 'max:200'],
            'decision' => ['required', 'in:ratified,rejected,deferred'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'quorum_required' => ['required', 'integer', 'min:1', 'max:100'],
            'approving_member_ids' => ['required', 'array', 'min:1', 'max:100'],
            'approving_member_ids.*' => ['integer', 'min:1'],
        ]);
        $result = $service->decideRatification(
            $this->tenantId(), $election, (int) $data['certification_id'], (int) $data['resolution_evidence_id'],
            $data['idempotency_key'], $data['resolution_reference'], $data['decision'], $data['reason'], (int) $data['quorum_required'],
            array_map('intval', $data['approving_member_ids']), $this->actor($request),
        );
        return response()->json(['success' => true, 'data' => $result], 201);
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
