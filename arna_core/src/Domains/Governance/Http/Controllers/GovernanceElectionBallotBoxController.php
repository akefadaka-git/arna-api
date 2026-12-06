<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Http\\Controllers;

use App\\Http\\Controllers\\Controller;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Domains\\Governance\\Services\\GovernanceElectionBallotBoxService;

final class GovernanceElectionBallotBoxController extends Controller
{
    public function show(Request $request, int $election, GovernanceElectionBallotBoxService $service): JsonResponse
    {
        return response()->json(['data' => $service->show($this->tenantId(), $election)]);
    }

    public function open(Request $request, int $election, GovernanceElectionBallotBoxService $service): JsonResponse
    {
        $data = $request->validate([
            'custodian_user_id' => ['required', 'integer', 'min:1'],
            'seal_reference' => ['required', 'string', 'max:160'],
        ]);
        return response()->json(['data' => $service->open(
            $this->tenantId(), $election, (int) $data['custodian_user_id'], $data['seal_reference'], $this->actor($request),
        )], 201);
    }

    public function transfer(Request $request, int $election, GovernanceElectionBallotBoxService $service): JsonResponse
    {
        $data = $request->validate([
            'from_custodian_user_id' => ['required', 'integer', 'min:1'],
            'to_custodian_user_id' => ['required', 'integer', 'different:from_custodian_user_id', 'min:1'],
            'seal_reference' => ['required', 'string', 'max:160'],
        ]);
        return response()->json(['data' => $service->transferCustody(
            $this->tenantId(), $election, (int) $data['from_custodian_user_id'], (int) $data['to_custodian_user_id'],
            $data['seal_reference'], $this->actor($request),
        )]);
    }

    public function proposeClosure(Request $request, int $election, GovernanceElectionBallotBoxService $service): JsonResponse
    {
        $data = $request->validate([
            'counts' => ['required', 'array'],
            'counts.issued' => ['required', 'integer', 'min:0'],
            'counts.cast' => ['required', 'integer', 'min:0'],
            'counts.spoiled' => ['required', 'integer', 'min:0'],
            'counts.unused' => ['required', 'integer', 'min:0'],
            'counts.returned' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        return response()->json(['data' => $service->proposeClosure(
            $this->tenantId(), $election, $data['counts'], $data['reason'], $this->actor($request),
        )]);
    }

    public function confirmClosure(Request $request, int $election, GovernanceElectionBallotBoxService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        return response()->json(['data' => $service->confirmClosure(
            $this->tenantId(), $election, $data['reason'], $this->actor($request),
        )]);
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
