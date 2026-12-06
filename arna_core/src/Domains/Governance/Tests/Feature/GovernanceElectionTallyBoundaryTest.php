<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class GovernanceElectionTallyBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_tally_recount_and_certification_records_are_separate_from_voter_identity(): void
    {
        self::assertTrue(Schema::hasTable('governance_election_tally_records'));
        self::assertTrue(Schema::hasTable('governance_election_certifications'));
        $columns = Schema::getColumnListing('governance_election_tally_records');
        foreach (['tenant_id', 'election_id', 'revision', 'record_type', 'parent_record_id',
            'reconciliation', 'candidate_tallies', 'ballot_set_digest', 'prepared_by', 'approved_by',
            'record_digest', 'state'] as $column) {
            self::assertContains($column, $columns);
        }
        foreach (['shareholder_id', 'person_id', 'voter_id', 'credential_id', 'entitlement_claim_id',
            'ballot_token', 'encrypted_choice', 'user_choice', 'session_id', 'ip_address'] as $forbidden) {
            self::assertNotContains($forbidden, $columns, "Tally aggregate must not contain {$forbidden}");
        }
        $certColumns = Schema::getColumnListing('governance_election_certifications');
        foreach (['tally_record_id', 'certified_by', 'evidence_reference', 'tally_digest', 'certificate_digest'] as $column) {
            self::assertContains($column, $certColumns);
        }
    }

    public function test_tally_recount_certification_and_result_routes_have_separate_permissions(): void
    {
        $routes = [
            'api.governance.elections.tallies.prepare' => 'auth.permission:governance.election.tally.prepare',
            'api.governance.elections.tallies.approve' => 'auth.permission:governance.election.tally.approve',
            'api.governance.elections.tallies.recount' => 'auth.permission:governance.election.tally.recount',
            'api.governance.elections.certifications.store' => 'auth.permission:governance.election.results.certify',
            'api.governance.elections.results.show' => 'auth.permission:governance.election.tally.view',
        ];
        foreach ($routes as $name => $permission) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Missing route {$name}");
            self::assertContains($permission, $route->gatherMiddleware());
        }
    }
}
