<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class GovernanceElectionElectorateAcceptanceBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_acceptance_and_ballot_routes_have_distinct_permissions(): void
    {
        $routes = [
            'api.governance.elections.electorate-acceptances.prepare' => 'auth.permission:governance.election.register.accept.prepare',
            'api.governance.elections.electorate-acceptances.accept' => 'auth.permission:governance.election.register.accept.review',
            'api.governance.elections.ballot-credentials.issue' => 'auth.permission:governance.election.ballot.credential.issue',
            'api.governance.elections.anonymous-ballots.cast' => 'auth.permission:governance.election.ballot.cast',
        ];

        foreach ($routes as $name => $permission) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Missing route {$name}");
            self::assertContains($permission, $route->gatherMiddleware());
        }
    }

    public function test_identity_credential_and_anonymous_ballot_storage_are_separate(): void
    {
        self::assertTrue(Schema::hasTable('governance_election_electorate_acceptances'));
        self::assertTrue(Schema::hasTable('governance_election_ballot_credentials'));
        self::assertTrue(Schema::hasTable('governance_election_anonymous_ballots'));

        $credentialColumns = Schema::getColumnListing('governance_election_ballot_credentials');
        self::assertContains('entitlement_claim_id', $credentialColumns);
        self::assertContains('credential_verifier', $credentialColumns);
        self::assertContains('status', $credentialColumns);
        self::assertNotContains('choice', $credentialColumns);
        self::assertNotContains('encrypted_choice', $credentialColumns);
        self::assertNotContains('ballot_token', $credentialColumns);

        $ballotColumns = Schema::getColumnListing('governance_election_anonymous_ballots');
        self::assertContains('election_id', $ballotColumns);
        self::assertContains('ballot_token', $ballotColumns);
        self::assertContains('encrypted_choice', $ballotColumns);
        self::assertNotContains('tenant_id', $ballotColumns);
        foreach ([
            'credential_id', 'credential_verifier', 'entitlement_claim_id',
            'shareholder_id', 'person_id', 'user_id', 'proxy_authorization_id',
            'session_id', 'ip_address', 'request_id', 'request_correlation_id',
        ] as $forbidden) {
            self::assertNotContains($forbidden, $ballotColumns, "Anonymous ballot table must not contain {$forbidden}");
        }
    }

    public function test_acceptance_records_require_distinct_preparer_and_reviewer_columns(): void
    {
        $columns = Schema::getColumnListing('governance_election_electorate_acceptances');
        foreach (['snapshot_id', 'snapshot_source_digest', 'snapshot_manifest_digest', 'legal_evidence',
            'prepared_by', 'accepted_by', 'accepted_at_utc', 'acceptance_reason', 'state'] as $required) {
            self::assertContains($required, $columns);
        }
    }
}
