<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\Route;
use Illuminate\\Support\\Facades\\Schema;
use Tests\\TestCase;

final class GovernanceElectionBallotBoxBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_ballot_box_and_custody_ledger_are_tenant_scoped_and_append_only_by_contract(): void
    {
        self::assertTrue(Schema::hasTable('governance_election_ballot_boxes'));
        self::assertTrue(Schema::hasTable('governance_election_custody_events'));
        $box = Schema::getColumnListing('governance_election_ballot_boxes');
        foreach (['tenant_id', 'election_id', 'state', 'version', 'current_custodian_user_id',
            'closure_counts', 'closure_digest', 'closure_proposed_by', 'closed_by', 'closed_at'] as $column) {
            self::assertContains($column, $box);
        }
        $events = Schema::getColumnListing('governance_election_custody_events');
        foreach (['tenant_id', 'election_id', 'ballot_box_id', 'sequence', 'event_type',
            'actor_user_id', 'previous_hash', 'event_hash', 'count_snapshot'] as $column) {
            self::assertContains($column, $events);
        }
    }

    public function test_ballot_box_routes_use_separate_view_manage_and_close_permissions(): void
    {
        $routes = [
            'api.governance.elections.ballot-box.show' => 'auth.permission:governance.election.ballot.box.view',
            'api.governance.elections.ballot-box.open' => 'auth.permission:governance.election.ballot.box.manage',
            'api.governance.elections.ballot-box.custody.transfer' => 'auth.permission:governance.election.ballot.box.manage',
            'api.governance.elections.ballot-box.closure.propose' => 'auth.permission:governance.election.ballot.box.manage',
            'api.governance.elections.ballot-box.closure.confirm' => 'auth.permission:governance.election.ballot.box.close',
        ];
        foreach ($routes as $name => $permission) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Missing route {$name}");
            self::assertContains($permission, $route->gatherMiddleware());
        }
    }

    public function test_anonymous_ballot_table_does_not_gain_custody_or_identity_columns(): void
    {
        $columns = Schema::getColumnListing('governance_election_anonymous_ballots');
        foreach (['user_id', 'shareholder_id', 'custodian_user_id', 'credential_id', 'entitlement_claim_id', 'session_id', 'ip_address'] as $forbidden) {
            self::assertNotContains($forbidden, $columns);
        }
    }
}
