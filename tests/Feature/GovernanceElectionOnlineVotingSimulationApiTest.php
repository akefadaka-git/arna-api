<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Tests\\TestCase;

final class GovernanceElectionOnlineVotingSimulationApiTest extends TestCase
{
    public function test_synthetic_api_journey_issues_credentials_casts_private_ballots_and_tallies_after_close(): void
    {
        $created = $this->postJson('/api/testing/governance/elections', [
            'synthetic_voters' => ['SYNTH-VOTER-101', 'SYNTH-VOTER-102'],
            'candidate_ids' => [11, 12],
        ])->assertCreated()->assertJsonPath('data.election_id', 70001);

        $one = $this->postJson('/api/testing/governance/elections/70001/credentials', [
            'synthetic_voter_ref' => 'SYNTH-VOTER-101',
        ])->assertOk()->json('data.credential');

        $receiptOne = $this->postJson('/api/testing/governance/elections/70001/ballots', [
            'credential' => $one,
            'candidate_id' => 11,
            'idempotency_key' => 'synthetic-api-idem-101',
        ])->assertOk()->json('data.receipt');

        $this->postJson('/api/testing/governance/elections/70001/ballots', [
            'credential' => $one,
            'candidate_id' => 11,
            'idempotency_key' => 'synthetic-api-idem-101',
        ])->assertOk()->assertJsonPath('data.receipt', $receiptOne);

        $two = $this->postJson('/api/testing/governance/elections/70001/credentials', [
            'synthetic_voter_ref' => 'SYNTH-VOTER-102',
        ])->assertOk()->json('data.credential');

        $this->postJson('/api/testing/governance/elections/70001/ballots', [
            'credential' => $two,
            'candidate_id' => 12,
            'idempotency_key' => 'synthetic-api-idem-102',
        ])->assertOk();

        $this->postJson('/api/testing/governance/elections/70001/ballots', [
            'credential' => $one,
            'candidate_id' => 11,
            'idempotency_key' => 'synthetic-api-idem-101-replay',
        ])->assertUnprocessable();

        $this->postJson('/api/testing/governance/elections/70001/close')
            ->assertOk()->assertJsonPath('data.status', 'closed');

        $this->getJson('/api/testing/governance/elections/70001/tally')
            ->assertOk()
            ->assertJsonPath('data.ballot_count', 2)
            ->assertJsonPath('data.votes.11', 1)
            ->assertJsonPath('data.votes.12', 1);
    }

    public function test_synthetic_api_rejects_non_synthetic_voter_references(): void
    {
        $this->postJson('/api/testing/governance/elections', [
            'synthetic_voters' => ['shareholder-101'],
            'candidate_ids' => [11],
        ])->assertUnprocessable();
    }
}
