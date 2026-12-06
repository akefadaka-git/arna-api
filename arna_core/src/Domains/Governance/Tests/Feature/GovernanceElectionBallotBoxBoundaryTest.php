<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionBallotBoxService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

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

    public function test_custody_transfer_closure_proposal_and_independent_confirmation_are_atomic_and_hash_chained(): void
    {
        $tenant = Tenant::query()->create([
            'name_am' => 'የጥበቃ ሙከራ', 'name_en' => 'Custody Test',
            'slug' => 'custody-test-' . uniqid(), 'domain' => 'custody-test-' . uniqid() . '.example.test',
            'is_active' => true,
        ]);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);
        $custodianA = $this->makeCustodyActor($tenant, 'custodian-a', ['governance.election.ballot.box.manage', 'governance.election.ballot.box.view']);
        $custodianB = $this->makeCustodyActor($tenant, 'custodian-b', ['governance.election.ballot.box.manage', 'governance.election.ballot.box.close', 'governance.election.ballot.box.view']);
        $reviewer = $this->makeCustodyActor($tenant, 'closure-reviewer', ['governance.election.ballot.box.close', 'governance.election.ballot.box.view']);

        $electionId = (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $tenant->id, 'code' => 'CUSTODY-' . $tenant->id,
            'election_scope' => 'board', 'election_type' => 'board', 'status' => 'scheduled',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $boxId = (int) DB::table('governance_election_ballot_boxes')->insertGetId([
            'tenant_id' => $tenant->id, 'election_id' => $electionId, 'state' => 'open', 'version' => 1,
            'current_custodian_user_id' => $custodianA->id, 'seal_reference' => 'SEAL-CUSTODY-001',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['custody-ballot-one', 'custody-ballot-two'] as $token) {
            DB::table('governance_election_anonymous_ballots')->insert([
                'election_id' => $electionId, 'ballot_token' => hash('sha256', $token),
                'encrypted_choice' => 'synthetic-choice', 'cast_at_utc' => now()->utc(),
                'ballot_state' => 'cast', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $service = app(GovernanceElectionBallotBoxService::class);
        $transferred = $service->transferCustody(
            (int) $tenant->id, $electionId, (int) $custodianA->id, (int) $custodianB->id,
            'SEAL-CUSTODY-002', $custodianA,
        );
        self::assertSame((int) $custodianB->id, (int) $transferred['current_custodian_user_id']);

        $unbalanced = ['issued' => 3, 'cast' => 2, 'spoiled' => 0, 'unused' => 0, 'returned' => 0];
        try {
            $service->proposeClosure((int) $tenant->id, $electionId, $unbalanced, 'Unbalanced physical ballot count', $custodianB);
            self::fail('Unbalanced physical ballot accounting must be rejected.');
        } catch (ValidationException) {
            self::assertSame('open', DB::table('governance_election_ballot_boxes')->where('id', $boxId)->value('state'));
        }

        $balanced = ['issued' => 2, 'cast' => 2, 'spoiled' => 0, 'unused' => 0, 'returned' => 0];
        $pending = $service->proposeClosure(
            (int) $tenant->id, $electionId, $balanced, 'Custodian completed physical count reconciliation', $custodianB,
        );
        self::assertSame('closure_pending', $pending['state']);
        try {
            $service->confirmClosure((int) $tenant->id, $electionId, 'Self confirmation is not allowed', $custodianB);
            self::fail('The closure proposer must not confirm their own proposal.');
        } catch (ValidationException) {
            self::assertSame('closure_pending', DB::table('governance_election_ballot_boxes')->where('id', $boxId)->value('state'));
        }

        $closed = $service->confirmClosure(
            (int) $tenant->id, $electionId, 'Independent custody and count reconciliation confirmed', $reviewer,
        );
        self::assertSame('closed', $closed['state']);
        self::assertNotNull($closed['closed_at']);

        $events = DB::table('governance_election_custody_events')->where('ballot_box_id', $boxId)->orderBy('sequence')->get();
        self::assertCount(3, $events);
        self::assertSame([1, 2, 3], $events->pluck('sequence')->map(fn ($value): int => (int) $value)->all());
        self::assertNull($events[0]->previous_hash);
        self::assertSame($events[0]->event_hash, $events[1]->previous_hash);
        self::assertSame($events[1]->event_hash, $events[2]->previous_hash);

        try {
            $service->transferCustody(
                (int) $tenant->id, $electionId, (int) $custodianB->id, (int) $custodianA->id,
                'SEAL-CUSTODY-003', $custodianB,
            );
            self::fail('A closed ballot box must reject further custody transfers.');
        } catch (ConflictHttpException) {
            self::assertSame('closed', DB::table('governance_election_ballot_boxes')->where('id', $boxId)->value('state'));
        }
    }

    private function makeCustodyActor(Tenant $tenant, string $label, array $slugs): User
    {
        $user = User::query()->create([
            'first_name_en' => $label, 'father_name_en' => 'Custody',
            'email' => $label . '-' . uniqid() . '@example.test', 'password' => bcrypt('not-used'),
            'locale' => 'am', 'is_active' => true, 'default_tenant_id' => $tenant->id,
        ]);
        $user->tenants()->attach($tenant->id, ['joined_at' => now()]);
        foreach ($slugs as $slug) {
            $permission = Permission::query()->firstOrCreate(['slug' => $slug], [
                'name_am' => $slug, 'name_en' => $slug, 'description_am' => $slug, 'description_en' => $slug,
                'category' => 'governance', 'scope' => 'tenant', 'tenant_id' => null,
                'application_id' => null, 'is_active' => true, 'is_system' => true,
            ]);
            $user->permissions()->attach($permission->id, ['assigned_at' => now()]);
        }
        return $user;
    }

}
