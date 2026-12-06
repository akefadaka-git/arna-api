<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionTallyService;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\People\Models\PersonTenantAccess;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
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
            'api.governance.elections.tallies.index' => 'auth.permission:governance.election.tally.view',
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

    public function test_dual_control_tally_linked_recount_and_independent_certification_flow(): void
    {
        $tenant = Tenant::query()->create([
            'name_am' => 'የቆጠራ ሙከራ', 'name_en' => 'Tally Test',
            'slug' => 'tally-test-' . uniqid(), 'domain' => 'tally-test-' . uniqid() . '.example.test',
            'is_active' => true,
        ]);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);
        $preparer = $this->makeActor($tenant, 'tally-preparer', [
            'governance.election.tally.prepare', 'governance.election.tally.recount', 'governance.election.tally.approve',
        ]);
        $reviewer = $this->makeActor($tenant, 'tally-reviewer', ['governance.election.tally.approve']);
        $certifier = $this->makeActor($tenant, 'tally-certifier', ['governance.election.results.certify']);

        $electionId = (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $tenant->id, 'code' => 'TALLY-' . $tenant->id,
            'election_scope' => 'board', 'election_type' => 'board', 'status' => 'scheduled',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $person = new Person(['first_name_en' => 'Candidate', 'father_name_en' => 'Tally']);
        $person->user_id = $preparer->id;
        $person->status = 'active';
        $person->save();
        PersonTenantAccess::query()->create([
            'person_id' => $person->id, 'tenant_id' => $tenant->id,
            'created_by' => $preparer->id, 'status' => 'active',
        ]);
        $candidateId = (int) DB::table('governance_election_candidates')->insertGetId([
            'tenant_id' => $tenant->id, 'election_id' => $electionId, 'person_id' => $person->id,
            'status' => 'eligible', 'consent_status' => 'accepted', 'version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('governance_election_ballot_boxes')->insert([
            'tenant_id' => $tenant->id, 'election_id' => $electionId, 'state' => 'closed', 'version' => 2,
            'current_custodian_user_id' => $preparer->id, 'seal_reference' => 'SEAL-TALLY-001',
            'closure_counts' => json_encode(['issued' => 2, 'cast' => 2, 'spoiled' => 0, 'unused' => 0, 'returned' => 0]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['synthetic-ballot-one', 'synthetic-ballot-two'] as $token) {
            DB::table('governance_election_anonymous_ballots')->insert([
                'election_id' => $electionId, 'ballot_token' => hash('sha256', $token),
                'encrypted_choice' => 'synthetic-encrypted-choice',
                'cast_at_utc' => now()->utc(), 'ballot_state' => 'cast',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $service = app(GovernanceElectionTallyService::class);
        $reconciliation = [
            'issued' => 2, 'cast' => 2, 'spoiled' => 0, 'unused' => 0, 'returned' => 0,
            'valid' => 2, 'invalid' => 0, 'challenged' => 0,
        ];
        $candidateTallies = [['candidate_id' => $candidateId, 'votes' => 2, 'voting_weight' => '2.00']];
        $tally = $service->prepare(
            (int) $tenant->id, $electionId, $reconciliation, $candidateTallies,
            'FILE:TALLY-SHEET-001', 'FILE:TELLER-SIGNATURE-001', 'Initial synthetic teller count', $preparer,
        );
        self::assertSame('pending_review', $tally['state']);
        try {
            $service->approve((int) $tenant->id, $electionId, (int) $tally['id'], 'Attempt self approval', $preparer);
            self::fail('A tally preparer must not approve their own tally.');
        } catch (ValidationException) {
            self::assertSame('pending_review', DB::table('governance_election_tally_records')->where('id', $tally['id'])->value('state'));
        }
        $approved = $service->approve((int) $tenant->id, $electionId, (int) $tally['id'], 'Independent teller review completed', $reviewer);
        self::assertSame('approved', $approved['state']);

        $recount = $service->prepare(
            (int) $tenant->id, $electionId, $reconciliation, $candidateTallies,
            'FILE:RECOUNT-SHEET-001', 'FILE:RECOUNT-SIGNATURE-001', 'Independent recount requested and completed', $preparer,
            'recount', (int) $approved['id'],
        );
        self::assertSame('recount', $recount['record_type']);
        self::assertSame((int) $approved['id'], (int) $recount['parent_record_id']);
        $recountApproved = $service->approve(
            (int) $tenant->id, $electionId, (int) $recount['id'], 'Independent recount tally verified', $reviewer,
        );
        self::assertSame('approved', $recountApproved['state']);

        $certificate = $service->certify(
            (int) $tenant->id, $electionId, (int) $recountApproved['id'],
            'FILE:CERTIFICATION-EVIDENCE-001', 'Synthetic certification after independent recount review', $certifier,
        );
        self::assertSame('certified', $certificate['state']);
        $published = $service->publishedResult((int) $tenant->id, $electionId);
        self::assertSame('recount', $published['record_type']);
        self::assertSame(2, $published['reconciliation']['cast']);
        self::assertSame(2, $published['candidate_tallies'][0]['votes']);

        self::assertArrayNotHasKey('winner', $published);

        $custodyEventId = (int) DB::table('governance_election_custody_events')->insertGetId([
            'tenant_id' => $tenant->id, 'election_id' => $electionId,
            'ballot_box_id' => DB::table('governance_election_ballot_boxes')->where('election_id', $electionId)->value('id'),
            'sequence' => 1, 'event_type' => 'test_custody_record', 'actor_user_id' => $preparer->id,
            'seal_reference' => 'SEAL-TALLY-001', 'event_hash' => hash('sha256', 'custody-event'),
            'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            DB::table('governance_election_custody_events')->where('id', $custodyEventId)->update(['event_type' => 'tampered']);
            self::fail('Custody evidence must reject updates.');
        } catch (QueryException) {
            self::assertSame('test_custody_record', DB::table('governance_election_custody_events')->where('id', $custodyEventId)->value('event_type'));
        }
        try {
            DB::table('governance_election_tally_records')->where('id', $recountApproved['id'])->update(['candidate_tallies' => '[]']);
            self::fail('Approved tally evidence must reject mutation.');
        } catch (QueryException) {
            self::assertSame('approved', DB::table('governance_election_tally_records')->where('id', $recountApproved['id'])->value('state'));
        }
        try {
            DB::table('governance_election_certifications')->where('id', $certificate['id'])->delete();
            self::fail('Certification evidence must reject deletion.');
        } catch (QueryException) {
            self::assertSame(1, DB::table('governance_election_certifications')->where('id', $certificate['id'])->count());
        }
        try {
            DB::table('governance_election_anonymous_ballots')->where('election_id', $electionId)->limit(1)->delete();
            self::fail('Anonymous ballot records must reject deletion.');
        } catch (QueryException) {
            self::assertSame(2, DB::table('governance_election_anonymous_ballots')->where('election_id', $electionId)->count());
        }
    }

    private function makeActor(Tenant $tenant, string $label, array $slugs): User
    {
        $user = User::query()->create([
            'first_name_en' => $label, 'father_name_en' => 'Tally',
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
