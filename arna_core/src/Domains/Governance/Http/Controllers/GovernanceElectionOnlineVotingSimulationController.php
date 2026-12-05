<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Http\\Controllers;

use App\\Http\\Controllers\\Controller;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use RuntimeException;
use MaaleArna\\Arna\\Core\\Domains\\Governance\\Services\\Simulation\\GovernanceElectionOnlineVotingSimulation;

final class GovernanceElectionOnlineVotingSimulationController extends Controller
{
    private const TENANT_ID = 91001;
    private const ELECTION_ID = 70001;

    public function __construct(private readonly GovernanceElectionOnlineVotingSimulation $simulation)
    {
    }

    public function create(Request $request): JsonResponse
    {
        $data = $request->validate([
            'synthetic_voters' => ['required', 'array', 'min:1', 'max:100'],
            'synthetic_voters.*' => ['required', 'string', 'regex:/^SYNTH-[A-Z0-9-]{3,48}$/'],
            'candidate_ids' => ['required', 'array', 'min:1', 'max:100'],
            'candidate_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $this->simulation->createSyntheticElection(
            self::TENANT_ID,
            self::ELECTION_ID,
            $data['synthetic_voters'],
            $data['candidate_ids']
        );

        return response()->json([
            'success' => true,
            'data' => [
                'election_id' => self::ELECTION_ID,
                'status' => 'open',
                'synthetic_only' => true,
            ],
        ], 201);
    }

    public function issueCredential(Request $request, int $election): JsonResponse
    {
        $this->assertSyntheticElection($election);
        $data = $request->validate([
            'synthetic_voter_ref' => ['required', 'string', 'regex:/^SYNTH-[A-Z0-9-]{3,48}$/'],
        ]);

        try {
            $credential = $this->simulation->issueCredential(
                self::TENANT_ID,
                self::ELECTION_ID,
                $data['synthetic_voter_ref']
            );
        } catch (RuntimeException $exception) {
            return $this->conflict($exception);
        }

        return response()->json(['success' => true, 'data' => ['credential' => $credential]]);
    }

    public function cast(Request $request, int $election): JsonResponse
    {
        $this->assertSyntheticElection($election);
        $data = $request->validate([
            'credential' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'candidate_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'min:1', 'max:128'],
        ]);

        try {
            $receipt = $this->simulation->cast(
                self::TENANT_ID,
                self::ELECTION_ID,
                $data['credential'],
                (int) $data['candidate_id'],
                $data['idempotency_key']
            );
        } catch (RuntimeException $exception) {
            return $this->conflict($exception);
        }

        return response()->json(['success' => true, 'data' => ['receipt' => $receipt]]);
    }

    public function close(int $election): JsonResponse
    {
        $this->assertSyntheticElection($election);
        try {
            $this->simulation->close(self::TENANT_ID, self::ELECTION_ID);
        } catch (RuntimeException $exception) {
            return $this->conflict($exception);
        }

        return response()->json(['success' => true, 'data' => ['status' => 'closed']]);
    }

    public function tally(int $election): JsonResponse
    {
        $this->assertSyntheticElection($election);

        try {
            $tally = $this->simulation->tally(self::TENANT_ID, self::ELECTION_ID);
        } catch (RuntimeException $exception) {
            return $this->conflict($exception);
        }

        return response()->json(['success' => true, 'data' => $tally]);
    }

    private function assertSyntheticElection(int $election): void
    {
        abort_unless($election === self::ELECTION_ID, 404);
    }

    private function conflict(RuntimeException $exception): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => ['code' => 'SYNTHETIC_VOTING_CONFLICT', 'message' => $exception->getMessage()],
        ], 409);
    }
}
