<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionProxyEntitlementService;

final class GovernanceElectionProxyEntitlementController extends Controller
{
    private function tenantId(): int
    {
        return (int) (function_exists('arna_tenant_id') ? arna_tenant_id() : 0);
    }

    public function index(int $election, Request $request): JsonResponse
    {
        $rows = \Illuminate\Support\Facades\DB::table('governance_election_entitlement_claims')
            ->where('tenant_id', $this->tenantId())
            ->where('election_id', $election)
            ->orderBy('id')
            ->get([
                'id', 'election_id', 'shareholder_id', 'channel',
                'proxy_authorization_id', 'source_snapshot_id',
                'status', 'reserved_by', 'reserved_at', 'consumed_by', 'consumed_at',
                'revoked_by', 'revoked_at', 'revocation_reason',
            ]);
        $rows->each(function ($claim) {
            $claim->events = DB::table('governance_election_entitlement_claim_events')
                ->where('tenant_id', $this->tenantId())
                ->where('claim_id', $claim->id)
                ->orderBy('id')->get();
        });

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function eligibility(
        int $election,
        Request $request,
        GovernanceElectionProxyEntitlementService $service
    ): JsonResponse {
        $data = $request->validate(['authorization_id' => ['required', 'integer', 'min:1']]);
        $result = $service->evaluateProxyEligibility(
            $this->tenantId(),
            $election,
            (int) $data['authorization_id'],
        );

        return response()->json(['success' => true, 'data' => $result]);
    }


    public function reserveChannel(
        int $election,
        Request $request,
        GovernanceElectionProxyEntitlementService $service
    ): JsonResponse {
        $data = $request->validate([
            'shareholder_id' => ['required', 'integer', 'min:1'],
            'channel' => ['required', 'in:personal,physical'],
        ]);
        $result = $service->reserveNonProxyChannel(
            $this->tenantId(),
            $election,
            (int) $data['shareholder_id'],
            $data['channel'],
            (int) $request->user()->getAuthIdentifier(),
        );

        return response()->json(['success' => true, 'data' => $result], $result['eligible'] ? 201 : 409);
    }

    public function reserve(
        int $election,
        Request $request,
        GovernanceElectionProxyEntitlementService $service
    ): JsonResponse {
        $data = $request->validate(['authorization_id' => ['required', 'integer', 'min:1']]);
        $result = $service->reserveProxy(
            $this->tenantId(),
            $election,
            (int) $data['authorization_id'],
            (int) $request->user()->getAuthIdentifier(),
        );

        return response()->json(['success' => true, 'data' => $result], $result['eligible'] ? 201 : 409);
    }
}
