<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceOnlineVotingTestService;

final class GovernanceOnlineVotingTestController extends Controller
{
    private function tenantId(): int
    {
        return (int) (function_exists('arna_tenant_id') ? arna_tenant_id() : 0);
    }

    public function issue(int $election, Request $request, GovernanceOnlineVotingTestService $service): JsonResponse
    {
        $data = $request->validate(['shareholder_id' => ['required', 'integer', 'min:1']]);
        return response()->json(['success' => true, 'data' => $service->issueCredential(
            $this->tenantId(), $election, (int) $data['shareholder_id']
        )], 201);
    }

    public function cast(int $election, Request $request, GovernanceOnlineVotingTestService $service): JsonResponse
    {
        $data = $request->validate([
            'credential' => ['required', 'string', 'min:32', 'max:128'],
            'selections' => ['required', 'array', 'min:1', 'max:100'],
            'idempotency_key' => ['required', 'string', 'min:16', 'max:128'],
            'selections.*' => ['required', 'integer', 'min:1'],
        ]);
        $key = (string) $data['idempotency_key'];
        return response()->json(['success' => true, 'data' => $service->cast(
            $this->tenantId(), $election, $data['credential'], $key, $data['selections']
        )], 201);
    }

    public function verify(int $election, Request $request, GovernanceOnlineVotingTestService $service): JsonResponse
    {
        $data = $request->validate(['receipt' => ['required', 'string', 'min:32', 'max:128']]);
        return response()->json(['success' => true, 'data' => $service->verifyReceipt(
            $this->tenantId(), $election, $data['receipt']
        )]);
    }
}
