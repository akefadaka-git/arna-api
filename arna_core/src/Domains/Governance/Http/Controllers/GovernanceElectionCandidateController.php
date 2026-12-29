<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCandidateService;

final class GovernanceElectionCandidateController extends Controller
{
    public function showWindow(Request $request, int $election, GovernanceElectionCandidateService $service): JsonResponse
    {
        $window = $service->getNominationWindow($this->tenantId(), $election, $this->actor($request));
        return response()->json(['success' => true, 'data' => $window]);
    }

    public function configureWindow(Request $request, int $election, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate([
            'opens_at' => ['required', 'date'],
            'closes_at' => ['required', 'date', 'after:opens_at'],
            'rule_set_version' => ['required', 'string', 'max:80'],
            'rule_set_digest' => ['required', 'regex:/^[a-f0-9]{64}$/i'],
            'authority_reference' => ['required', 'string', 'max:200'],
        ]);
        $window = $service->configureNominationWindow(
            $this->tenantId(), $election, $this->actor($request),
            $data['opens_at'], $data['closes_at'], $data['rule_set_version'],
            $data['rule_set_digest'], $data['authority_reference'],
        );
        return response()->json(['success' => true, 'data' => $window], 201);
    }

    public function openWindow(Request $request, int $election, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $window = $service->openNominationWindow($this->tenantId(), $election, $this->actor($request), (int) $data['expected_version']);
        return response()->json(['success' => true, 'data' => $window]);
    }

    public function closeWindow(Request $request, int $election, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $window = $service->closeNominationWindow($this->tenantId(), $election, $this->actor($request), (int) $data['expected_version'], $data['reason']);
        return response()->json(['success' => true, 'data' => $window]);
    }

    public function nominationFormContext(Request $request, int $election, GovernanceElectionCandidateService $service): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $service->nominationFormContext(
            $this->tenantId(), $election, $this->actor($request),
        )]);
    }

    public function searchNominationCandidates(Request $request, int $election, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        return response()->json(['success' => true, 'data' => $service->searchNominationCandidates(
            $this->tenantId(), $election, $this->actor($request), $data['q'],
        )]);
    }

    public function searchNominationShareholders(Request $request, int $election, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        return response()->json(['success' => true, 'data' => $service->searchNominationShareholders(
            $this->tenantId(), $election, $this->actor($request), $data['q'],
        )]);
    }

    public function submitNomination(Request $request, int $election, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate([
            'candidate_person_id' => ['required', 'integer', 'min:1'],
            'nominator_shareholder_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'candidate_phone' => ['nullable', 'string', 'max:20'],
            'candidate_address' => ['nullable', 'string', 'max:255'],
            'education_level' => ['nullable', 'string', 'max:160'],
            'work_experience' => ['nullable', 'string', 'max:5000'],
            'candidate_signature' => ['sometimes', 'string', 'min:2', 'max:160'],
            'candidate_signed_date' => ['sometimes', 'date_format:Y-m-d'],
            'nominator_phone' => ['sometimes', 'string', 'max:20'],
            'nominator_signature' => ['sometimes', 'string', 'min:2', 'max:160'],
            'nominator_signed_date' => ['sometimes', 'date_format:Y-m-d'],
            'idempotency_key' => ['required', 'string', 'max:100'],
            'statement' => ['nullable', 'string', 'max:10000'],
        ]);
        $formFields = ['candidate_signature', 'candidate_signed_date', 'nominator_phone', 'nominator_signature', 'nominator_signed_date'];
        $hasFormFields = count(array_intersect($formFields, array_keys($request->all()))) > 0;
        $legacySelfNomination = !$hasFormFields && !isset($data['nominator_shareholder_id']);
        if (!$legacySelfNomination) {
            $formData = $request->validate([
                'candidate_signature' => ['required', 'string', 'min:2', 'max:160'],
                'candidate_signed_date' => ['required', 'date_format:Y-m-d'],
                'nominator_phone' => ['required', 'string', 'max:20'],
                'nominator_signature' => ['required', 'string', 'min:2', 'max:160'],
                'nominator_signed_date' => ['required', 'date_format:Y-m-d'],
            ]);
            $data = array_merge($data, $formData);
        }

        $form = $legacySelfNomination ? [] : [
            'candidate_phone' => $data['candidate_phone'] ?? null,
            'candidate_address' => $data['candidate_address'] ?? null,
            'education_level' => $data['education_level'] ?? null,
            'work_experience' => $data['work_experience'] ?? null,
            'candidate_signature' => $data['candidate_signature'],
            'candidate_signed_date' => $data['candidate_signed_date'],
            'nominator_phone' => $data['nominator_phone'],
            'nominator_signature' => $data['nominator_signature'],
            'nominator_signed_date' => $data['nominator_signed_date'],
        ];
        $submission = $service->submitNomination(
            $this->tenantId(),
            $election,
            $this->actor($request),
            (int) $data['candidate_person_id'],
            $data['idempotency_key'],
            $data['statement'] ?? null,
            isset($data['nominator_shareholder_id']) ? (int) $data['nominator_shareholder_id'] : null,
            $form,
        );
        return response()->json(['success' => true, 'data' => $submission], 201);
    }

    public function updateCommitteeStatus(Request $request, int $election, int $submission, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate([
            'committee_status' => ['required', 'in:received,evidence_required,not_accepted,ineligible,approved_for_election'],
            'committee_remarks' => ['nullable', 'string', 'max:4000'],
            'committee_head_name' => ['sometimes', 'nullable', 'string', 'min:2', 'max:160'],
            'committee_signature' => ['required', 'string', 'min:2', 'max:160'],
            'committee_signed_date' => ['required', 'date_format:Y-m-d'],
        ]);
        $actor = $this->actor($request);
        $result = $service->updateNominationCommitteeStatus(
            $this->tenantId(), $election, $submission, $actor,
            $data['committee_status'], $data['committee_remarks'] ?? null,
            $data['committee_head_name'] ?? (string) ($actor->full_name ?? $actor->name ?? ''),
            $data['committee_signature'], $data['committee_signed_date'],
        );
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function withdrawNomination(Request $request, int $election, int $submission, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);
        $result = $service->withdrawNomination($this->tenantId(), $election, $submission, $this->actor($request), $data['reason']);
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function correctNomination(Request $request, int $election, int $submission, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate([
            'statement' => ['required', 'string', 'min:1', 'max:10000'],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $result = $service->correctNomination(
            $this->tenantId(), $election, $submission, $this->actor($request),
            $data['statement'], $data['reason'],
        );
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function mine(Request $request, GovernanceElectionCandidateService $service): JsonResponse
    {
        $candidacies = $service->listMyCandidacies($this->tenantId(), $this->actor($request));
        return response()->json(['success' => true, 'data' => $candidacies]);
    }

    public function index(Request $request, int $election, GovernanceElectionCandidateService $service): JsonResponse
    {
        $candidates = $service->listCandidates($this->tenantId(), $election, $this->actor($request));
        return response()->json(['success' => true, 'data' => $candidates]);
    }

    public function consent(Request $request, int $election, int $candidate, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate([
            'method' => ['required', 'in:direct,documented'],
            'evidence_file_ids' => ['sometimes', 'array', 'max:10'],
            'evidence_file_ids.*' => ['integer', 'min:1'],
        ]);
        $result = $service->recordConsent(
            $this->tenantId(), $election, $candidate, $this->actor($request),
            $data['method'], array_map('intval', $data['evidence_file_ids'] ?? []),
        );
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function declarations(Request $request, int $election, int $candidate, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate([
            'method' => ['required', 'in:direct,documented'],
            'declarations' => ['required', 'array', 'min:1', 'max:50'],
            'evidence_file_ids' => ['sometimes', 'array', 'max:10'],
            'evidence_file_ids.*' => ['integer', 'min:1'],
        ]);
        $result = $service->recordDeclarations(
            $this->tenantId(), $election, $candidate, $this->actor($request),
            $data['declarations'], $data['method'],
            array_map('intval', $data['evidence_file_ids'] ?? []),
        );
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function evidence(Request $request, int $election, int $candidate, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate([
            'file_id' => ['required', 'integer', 'min:1'],
            'evidence_type' => ['required', 'in:identity,qualification,declaration,consent,other'],
        ]);
        $result = $service->attachEvidence(
            $this->tenantId(), $election, $candidate, $this->actor($request),
            (int) $data['file_id'], $data['evidence_type'],
        );
        return response()->json(['success' => true, 'data' => $result], 201);
    }

    public function reviewEvidence(Request $request, int $election, int $candidate, int $evidence, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:accepted,rejected'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $result = $service->reviewEvidence(
            $this->tenantId(), $election, $candidate, $evidence, $this->actor($request),
            $data['decision'], $data['reason'],
        );
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function decide(Request $request, int $election, int $candidate, GovernanceElectionCandidateService $service): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'outcome' => ['required', 'in:eligible,ineligible,deferred_unresolved'],
            'rationale' => ['required', 'string', 'min:5', 'max:2000'],
            'evidence_ids' => ['required', 'array', 'min:1', 'max:30'],
            'evidence_ids.*' => ['integer', 'min:1'],
        ]);
        $result = $service->decideEligibility(
            $this->tenantId(), $election, $candidate, $this->actor($request),
            (int) $data['expected_version'], $data['outcome'], $data['rationale'],
            array_map('intval', $data['evidence_ids']),
        );
        return response()->json(['success' => true, 'data' => $result]);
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
