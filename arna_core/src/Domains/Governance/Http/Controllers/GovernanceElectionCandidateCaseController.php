<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCandidateCaseService;

final class GovernanceElectionCandidateCaseController extends Controller
{
    public function mine(Request $request, GovernanceElectionCandidateCaseService $service): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $service->listMine($this->tenantId(), $this->actor($request))]);
    }

    public function windowsForMe(Request $request, int $election, GovernanceElectionCandidateCaseService $service): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $service->listWindowsForActor($this->tenantId(), $election, $this->actor($request))]);
    }

    public function index(Request $request, int $election, GovernanceElectionCandidateCaseService $service): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'windows' => $service->listWindows($this->tenantId(), $election, $this->actor($request)),
            'cases' => $service->listForElection($this->tenantId(), $election, $this->actor($request)),
        ]]);
    }

    public function configureWindow(Request $request, int $election, GovernanceElectionCandidateCaseService $service): JsonResponse
    {
        $data = $request->validate([
            'case_type' => ['required', 'in:objection,appeal'],
            'opens_at' => ['required', 'date'],
            'closes_at' => ['required', 'date', 'after:opens_at'],
            'rule_set_version' => ['required', 'string', 'max:80'],
            'rule_set_digest' => ['required', 'regex:/^[a-f0-9]{64}$/i'],
            'authority_reference' => ['required', 'string', 'max:200'],
        ]);
        $window = $service->configureWindow(
            $this->tenantId(), $election, $data['case_type'], $this->actor($request),
            $data['opens_at'], $data['closes_at'], $data['rule_set_version'],
            $data['rule_set_digest'], $data['authority_reference'],
        );
        return response()->json(['success' => true, 'data' => $window], 201);
    }

    public function transitionWindow(Request $request, int $election, string $caseType, string $action, GovernanceElectionCandidateCaseService $service): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['sometimes', 'nullable', 'string', 'min:5', 'max:2000'],
        ]);
        $window = $service->transitionWindow(
            $this->tenantId(), $election, $caseType, $this->actor($request),
            (int) $data['expected_version'], $action, $data['reason'] ?? null,
        );
        return response()->json(['success' => true, 'data' => $window]);
    }

    public function object(Request $request, int $election, int $candidate, GovernanceElectionCandidateCaseService $service): JsonResponse
    {
        return $this->file($request, $election, $candidate, 'objection', $service);
    }

    public function appeal(Request $request, int $election, int $candidate, GovernanceElectionCandidateCaseService $service): JsonResponse
    {
        return $this->file($request, $election, $candidate, 'appeal', $service);
    }

    public function review(Request $request, int $election, int $case, GovernanceElectionCandidateCaseService $service): JsonResponse
    {
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:1']]);
        $result = $service->reviewCase($this->tenantId(), $election, $case, $this->actor($request), (int) $data['expected_version']);
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function decide(Request $request, int $election, int $case, GovernanceElectionCandidateCaseService $service): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'outcome' => ['required', 'in:upheld,dismissed'],
            'rationale' => ['required', 'string', 'min:10', 'max:2000'],
            'evidence_ids' => ['required', 'array', 'min:1', 'max:10'],
            'evidence_ids.*' => ['integer', 'min:1'],
        ]);
        $result = $service->decideCase(
            $this->tenantId(), $election, $case, $this->actor($request),
            (int) $data['expected_version'], $data['outcome'], $data['rationale'],
            array_map('intval', $data['evidence_ids']),
        );
        return response()->json(['success' => true, 'data' => $result]);
    }

    private function file(Request $request, int $election, int $candidate, string $caseType, GovernanceElectionCandidateCaseService $service): JsonResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:100'],
            'grounds' => ['required', 'string', 'min:20', 'max:10000'],
            'evidence_file_ids' => ['required', 'array', 'min:1', 'max:10'],
            'evidence_file_ids.*' => ['integer', 'min:1'],
        ]);
        $result = $service->fileCase(
            $this->tenantId(), $election, $candidate, $caseType, $this->actor($request),
            $data['idempotency_key'], $data['grounds'], array_map('intval', $data['evidence_file_ids']),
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
