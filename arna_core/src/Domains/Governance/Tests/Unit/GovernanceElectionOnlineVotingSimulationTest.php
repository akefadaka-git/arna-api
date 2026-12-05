<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Unit;

use MaaleArna\Arna\Core\Domains\Governance\Services\Simulation\GovernanceElectionOnlineVotingSimulation;
use RuntimeException;
use Tests\TestCase;

final class GovernanceElectionOnlineVotingSimulationTest extends TestCase
{
    public function test_synthetic_election_issues_single_use_credentials_encrypts_ballots_and_tallies_after_close(): void
    {
        $simulation = new GovernanceElectionOnlineVotingSimulation();
        $simulation->createSyntheticElection(91, 7001, ['SYNTH-VOTER-001', 'SYNTH-VOTER-002'], [11, 12]);

        $one = $simulation->issueCredential(91, 7001, 'SYNTH-VOTER-001');
        $two = $simulation->issueCredential(91, 7001, 'SYNTH-VOTER-002');
        try {
            $simulation->issueCredential(91, 7001, 'SYNTH-VOTER-001');
            self::fail('A synthetic voter must not receive a second credential.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('not eligible for this open election', $exception->getMessage());
        }
        $receiptOne = $simulation->cast(91, 7001, $one, 11, 'synthetic-idem-001');
        self::assertSame($receiptOne, $simulation->cast(91, 7001, $one, 11, 'synthetic-idem-001'));
        $receiptTwo = $simulation->cast(91, 7001, $two, 12, 'synthetic-idem-002');

        self::assertNotSame($receiptOne, $receiptTwo);
        self::assertSame([['receipt', 'nonce', 'tag', 'ciphertext'], ['receipt', 'nonce', 'tag', 'ciphertext']], $simulation->ballotStorageShape(91, 7001));
        self::assertSame(['synthetic_election_opened', 'synthetic_credential_issued', 'synthetic_credential_issued', 'synthetic_ballot_cast', 'synthetic_ballot_cast'], array_column($simulation->auditEvents(91, 7001), 'type'));

        try {
            $simulation->cast(91, 7001, $one, 11, 'synthetic-idem-003');
            self::fail('A voter credential must not cast twice.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('already been used', $exception->getMessage());
        }

        try {
            $simulation->tally(91, 7001);
            self::fail('Tally must remain unavailable while voting is open.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('until the synthetic election is closed', $exception->getMessage());
        }

        $simulation->close(91, 7001);
        self::assertSame(['ballot_count' => 2, 'votes' => [11 => 1, 12 => 1]], $simulation->tally(91, 7001));
    }

    public function test_synthetic_election_rejects_realistic_or_cross_tenant_voter_references(): void
    {
        $simulation = new GovernanceElectionOnlineVotingSimulation();
        try {
            $simulation->createSyntheticElection(91, 7002, ['shareholder-1001'], [11]);
            self::fail('Only synthetic voter references may be loaded.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Only synthetic voter references', $exception->getMessage());
        }

        $simulation->createSyntheticElection(91, 7003, ['SYNTH-VOTER-003'], [11]);
        try {
            $simulation->issueCredential(92, 7003, 'SYNTH-VOTER-003');
            self::fail('Tenant boundary must be enforced.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('not found in this tenant', $exception->getMessage());
        }
    }

    public function test_synthetic_election_rejects_invalid_candidate_and_duplicate_idempotency_key(): void
    {
        $simulation = new GovernanceElectionOnlineVotingSimulation();
        $simulation->createSyntheticElection(91, 7004, ['SYNTH-VOTER-004', 'SYNTH-VOTER-005'], [11, 12]);
        $one = $simulation->issueCredential(91, 7004, 'SYNTH-VOTER-004');
        $two = $simulation->issueCredential(91, 7004, 'SYNTH-VOTER-005');

        try {
            $simulation->cast(91, 7004, $one, 99, 'synthetic-idem-004');
            self::fail('Unknown candidates must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Candidate is not on', $exception->getMessage());
        }

        $simulation->cast(91, 7004, $one, 11, 'synthetic-idem-shared');
        try {
            $simulation->cast(91, 7004, $two, 12, 'synthetic-idem-shared');
            self::fail('Idempotency keys must be unique.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Idempotency key has already', $exception->getMessage());
        }
    }
}
