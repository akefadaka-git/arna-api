<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Files\Models\File;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionSourceSnapshotService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionVoterRegisterService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Tests\TestCase;

final class GovernanceElectionSourceSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        if (getenv('ARNA_MIGRATIONS_PRELOADED') === 'true') {
            RefreshDatabaseState::$migrated = true;
        }
        parent::setUp();
        Storage::fake('local');
    }

    public function test_source_snapshot_routes_use_dedicated_least_privilege_permissions(): void
    {
        $routes = [
            'api.governance.elections.shareholder-source-snapshots.index' => 'auth.permission:governance.election.register.view',
            'api.governance.elections.shareholder-source-snapshots.store' => 'auth.permission:governance.election.register.prepare',
            'api.governance.elections.shareholder-source-snapshots.show' => 'auth.permission:governance.election.register.view',
            'api.governance.elections.shareholder-source-snapshots.reconcile' => 'auth.permission:governance.election.register.reconcile',
        ];

        foreach ($routes as $name => $permission) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Missing route {$name}");
            self::assertContains($permission, $route->gatherMiddleware());
        }
    }

    public function test_source_snapshot_is_immutable_evidence_only_and_reconciliation_requires_a_distinct_actor(): void
    {
        [$tenant, $preparer] = $this->makeActor('prepare', [
            'governance.election.register.view',
            'governance.election.register.prepare',
        ]);
        [, $reconciler] = $this->makeActor('reconcile', [
            'governance.election.register.view',
            'governance.election.register.reconcile',
        ], $tenant);

        $electionId = $this->makeAuthorizedElection($tenant, $preparer, $reconciler);
        $shareholderId = $this->makeShareholder($tenant);

        $service = app(GovernanceElectionSourceSnapshotService::class);
        $snapshot = $service->capture(
            (int) $tenant->id,
            $electionId,
            '2026-01-01T00:00:00+03:00',
            $preparer,
        );

        self::assertSame('captured', $snapshot['snapshot_state']);
        self::assertSame('blocked_unverified', $snapshot['electorate_state']);
        self::assertSame(1, (int) $snapshot['shareholder_count']);
        self::assertSame(0, (int) $snapshot['holding_count']);
        self::assertSame(0, (int) $snapshot['ledger_entry_count']);
        self::assertDatabaseHas('governance_election_source_snapshot_holders', [
            'snapshot_id' => $snapshot['id'],
            'shareholder_id' => $shareholderId,
            'identity_temporal_state' => 'unresolved_no_effective_dated_history',
        ]);

        $matched = $service->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Independent source digest comparison.',
            $reconciler,
        );
        self::assertSame('matched', $matched['result']);
        self::assertSame('blocked_unverified', $matched['electorate_state']);

        DB::table('shareholders')->where('id', $shareholderId)->update(['is_active' => false, 'updated_at' => now()]);
        $changed = $service->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Recheck after source identity status changed.',
            $reconciler,
        );
        self::assertSame('changed', $changed['result']);

        self::assertDatabaseHas('governance_election_source_snapshots', [
            'id' => $snapshot['id'],
            'snapshot_state' => 'captured',
            'electorate_state' => 'blocked_unverified',
            'source_digest' => $snapshot['source_digest'],
        ]);
        self::assertSame(2, DB::table('governance_election_source_snapshot_reconciliations')
            ->where('snapshot_id', $snapshot['id'])->count());

        try {
            DB::table('governance_election_source_snapshot_reconciliations')
                ->where('id', $matched['reconciliation_id'])
                ->update(['reason' => 'tampered']);
            self::fail('Direct SQL updates to reconciliation evidence must be rejected.');
        } catch (QueryException) {
            self::assertDatabaseHas('governance_election_source_snapshot_reconciliations', [
                'id' => $matched['reconciliation_id'],
                'reason' => 'Independent source digest comparison.',
            ]);
        }
        self::assertFalse(Schema::hasColumn('governance_election_source_snapshot_holders', 'voting_weight'));
        self::assertFalse(Schema::hasColumn('governance_election_source_snapshot_holders', 'voter_eligible'));

        try {
            DB::table('governance_election_source_snapshots')
                ->where('id', $snapshot['id'])
                ->update(['source_digest' => str_repeat('f', 64)]);
            self::fail('Direct SQL updates to a captured source snapshot must be rejected.');
        } catch (QueryException) {
            self::assertDatabaseHas('governance_election_source_snapshots', [
                'id' => $snapshot['id'],
                'source_digest' => $snapshot['source_digest'],
            ]);
        }

        try {
            DB::table('governance_election_source_snapshot_holders')
                ->where('snapshot_id', $snapshot['id'])
                ->delete();
            self::fail('Direct SQL deletes from captured holder rows must be rejected.');
        } catch (QueryException) {
            self::assertDatabaseHas('governance_election_source_snapshot_holders', [
                'snapshot_id' => $snapshot['id'],
                'shareholder_id' => $shareholderId,
            ]);
        }
    }

    public function test_snapshot_preparer_cannot_reconcile_own_source_snapshot(): void
    {
        [$tenant, $preparer] = $this->makeActor('self-review', [
            'governance.election.register.view',
            'governance.election.register.prepare',
            'governance.election.register.reconcile',
        ]);
        $electionId = $this->makeAuthorizedElection($tenant, $preparer, $preparer);
        $this->makeShareholder($tenant);

        $service = app(GovernanceElectionSourceSnapshotService::class);
        $snapshot = $service->capture(
            (int) $tenant->id,
            $electionId,
            '2026-01-01T00:00:00+03:00',
            $preparer,
        );

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Self-review must be rejected.',
            $preparer,
        );
    }

    private function makeActor(string $suffix, array $permissions, ?Tenant $tenant = null): array
    {
        $tenant ??= Tenant::query()->create([
            'name_am' => 'የምርጫ ሙከራ',
            'name_en' => 'Election Source Snapshot Test',
            'slug' => 'election-source-' . $suffix . '-' . uniqid(),
            'domain' => 'election-source-' . $suffix . '-' . uniqid() . '.example.test',
            'is_active' => true,
        ]);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);

        $user = User::query()->create([
            'first_name_en' => 'Snapshot',
            'father_name_en' => ucfirst($suffix),
            'email' => 'snapshot-' . $suffix . '-' . uniqid() . '@example.test',
            'password' => bcrypt('not-used-in-test'),
            'locale' => 'am',
            'is_active' => true,
            'default_tenant_id' => $tenant->id,
        ]);
        $user->tenants()->attach($tenant->id, ['joined_at' => now()]);

        foreach ($permissions as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name_am' => $slug,
                    'name_en' => $slug,
                    'description_am' => $slug,
                    'description_en' => $slug,
                    'category' => 'governance',
                    'scope' => 'tenant',
                    'tenant_id' => null,
                    'application_id' => null,
                    'is_active' => true,
                    'is_system' => true,
                ],
            );
            $user->permissions()->attach($permission->id, ['assigned_at' => now()]);
        }

        return [$tenant, $user];
    }

    private function makeAuthorizedElection(Tenant $tenant, User $preparer, User $reviewer): int
    {
        $bytes = "%PDF-1.4\nElection authority and rule evidence\n";
        $path = 'tenant_' . $tenant->id . '/snapshot-authority-' . uniqid() . '.pdf';
        Storage::disk('local')->put($path, $bytes);
        $file = File::query()->create([
            'user_id' => $preparer->id,
            'tenant_id' => $tenant->id,
            'original_name' => 'authority.pdf',
            'name' => basename($path),
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size' => strlen($bytes),
            'path' => $path,
            'disk' => 'local',
            'version' => 1,
            'status' => 'published',
            'is_public' => false,
        ]);

        $electionId = DB::table('governance_elections')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'SNAP-' . strtoupper(substr(uniqid(), -8)),
            'title_en' => 'Source snapshot test',
            'election_scope' => 'board',
            'election_type' => 'board',
            'governance_model' => 'share_company',
            'electorate_basis' => 'shareholders_on_record_date',
            'vote_weight_basis' => 'eligible_shares',
            'ballot_secrecy' => 'secret',
            'status' => 'authorized',
            'authority_reference' => 'TEST-AUTHORITY',
            'authority_document_id' => $file->id,
            'authority_evidence_digest' => hash('sha256', $bytes),
            'authority_version' => 'test-v1',
            'authority_snapshot' => json_encode(['test' => true]),
            'rule_set_version' => 'test-rule-v1',
            'rule_set_digest' => hash('sha256', 'test-rule'),
            'rule_set_document_id' => $file->id,
            'timezone' => 'Africa/Addis_Ababa',
            'authorized_at' => now(),
            'authorized_by' => $reviewer->id,
            'version' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $evidenceId = DB::table('governance_election_authority_evidence')->insertGetId([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'instrument_type' => 'test_resolution',
            'instrument_reference' => 'TEST-AUTHORITY',
            'document_id' => $file->id,
            'storage_reference' => 'file-management:' . $file->id,
            'content_sha256' => hash('sha256', $bytes),
            'status' => 'verified',
            'recorded_by' => $preparer->id,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_reason' => 'Independent test evidence review completed.',
            'verified_by' => $reviewer->id,
            'verified_at' => now(),
            'verification_reason' => 'Test evidence verified.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('governance_elections')->where('id', $electionId)->update([
            'authority_evidence_id' => $evidenceId,
            'authority_verified_by' => $reviewer->id,
            'authority_verified_at' => now(),
        ]);

        return $electionId;
    }

    private function makeShareholder(Tenant $tenant): int
    {
        return DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_number' => 'SH-' . strtoupper(substr(uniqid(), -8)),
            'shareholder_type' => 'individual',
            'first_name_en' => 'Test Holder',
            'father_name_en' => 'Source',
            'grandfather_name_en' => 'Snapshot',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_voter_register_control_requires_matched_source_and_distinct_reconciler_and_remains_blocked(): void
    {
        [$tenant, $preparer] = $this->makeActor('vreg-prepare', [
            'governance.election.register.view',
            'governance.election.register.prepare',
            'governance.election.register.reconcile',
        ]);
        [, $reconciler] = $this->makeActor('vreg-reconcile', [
            'governance.election.register.view',
            'governance.election.register.reconcile',
        ], $tenant);
        [, $approver] = $this->makeActor('vreg-approve', [
            'governance.election.register.view',
            'governance.election.register.approve',
        ], $tenant);
        [, $viewer] = $this->makeActor('vreg-view-only', [
            'governance.election.register.view',
        ], $tenant);

        $electionId = $this->makeAuthorizedElection($tenant, $preparer, $reconciler);
        $this->makeShareholder($tenant);
        $snapshotService = app(GovernanceElectionSourceSnapshotService::class);
        $snapshot = $snapshotService->capture(
            (int) $tenant->id,
            $electionId,
            '2026-01-01T00:00:00+03:00',
            $preparer,
        );

        $service = app(GovernanceElectionVoterRegisterService::class);
        try {
            $service->prepare(
                (int) $tenant->id,
                $electionId,
                (int) $snapshot['id'],
                'Preparation must wait for independent source reconciliation.',
                $preparer,
            );
            self::fail('An unmatched source snapshot must not enter voter-register preparation.');
        } catch (\Illuminate\Validation\ValidationException) {
            self::assertDatabaseCount('governance_election_voter_registers', 0);
        }

        $snapshotService->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Independent source snapshot reconciliation.',
            $reconciler,
        );

        $service = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionVoterRegisterService::class);
        $register = $service->prepare(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Prepare the register control record from the reconciled snapshot.',
            $preparer,
        );
        self::assertSame('prepared', $register['status']);
        self::assertSame('blocked_unverified', $register['electorate_state']);

        if (in_array(DB::getDriverName(), ['mysql', 'sqlite', 'pgsql'], true)) {
            // The electorate must remain blocked even against direct SQL writes.
            try {
                DB::table('governance_election_voter_registers')->where('id', $register['id'])->update([
                    'electorate_state' => 'approved',
                ]);
                self::fail('The database must reject direct promotion of an unverified electorate.');
            } catch (QueryException) {
                self::assertDatabaseHas('governance_election_voter_registers', [
                    'id' => $register['id'],
                    'electorate_state' => 'blocked_unverified',
                ]);
            }

            // Pinned source evidence must be immutable on every supported database.
            try {
                DB::table('governance_election_voter_registers')->where('id', $register['id'])->update([
                    'source_digest' => str_repeat('f', 64),
                ]);
                self::fail('Direct SQL mutation of the pinned source digest must be rejected.');
            } catch (QueryException) {
                self::assertDatabaseHas('governance_election_voter_registers', [
                    'id' => $register['id'],
                    'source_digest' => $snapshot['source_digest'],
                ]);
            }

            // A direct SQL status write must not bypass the append-only transition ledger.
            try {
                DB::table('governance_election_voter_registers')->where('id', $register['id'])->update([
                    'status' => 'reconciled',
                    'reconciled_by' => $reconciler->id,
                    'reconciled_at_utc' => now('UTC')->format('Y-m-d H:i:s.u'),
                    'reconciled_source_digest' => $snapshot['source_digest'],
                ]);
                self::fail('A direct lifecycle transition without a matching event must be rejected by the database guard.');
            } catch (QueryException) {
                self::assertDatabaseHas('governance_election_voter_registers', [
                    'id' => $register['id'],
                    'status' => 'prepared',
                    'reconciled_by' => null,
                ]);
            }
        }

        try {
            $service->reconcile(
                (int) $tenant->id,
                $electionId,
                (int) $register['id'],
                'A preparer must not reconcile their own register.',
                $preparer,
            );
            self::fail('Self-reconciliation must be rejected.');
        } catch (\Illuminate\Validation\ValidationException) {
            self::assertDatabaseCount('governance_election_voter_register_events', 1);
        }

        $reconciled = $service->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $register['id'],
            'Independent voter register source and manifest reconciliation.',
            $reconciler,
        );
        self::assertSame('reconciled', $reconciled['register']['status']);
        self::assertSame('blocked_unverified', $reconciled['electorate_state']);
        self::assertSame($snapshot['source_digest'], $reconciled['register']['reconciled_source_digest']);
        self::assertDatabaseCount('governance_election_voter_register_events', 2);

        $details = $service->get((int) $tenant->id, $electionId, (int) $register['id'], $approver);
        self::assertTrue($details['event_chain_valid']);
        self::assertCount(2, $details['events']);

        try {
            DB::table('governance_election_voter_registers')->where('id', $register['id'])->update(['status' => 'frozen']);
            self::fail('A register must not be frozen without independent approval and freeze attestations.');
        } catch (QueryException) {
            self::assertDatabaseHas('governance_election_voter_registers', [
                'id' => $register['id'],
                'status' => 'reconciled',
                'approved_by' => null,
                'frozen_by' => null,
            ]);
        }

        try {
            DB::table('governance_election_voter_register_events')
                ->where('voter_register_id', $register['id'])
                ->delete();
            self::fail('Direct SQL deletion of voter-register lifecycle events must be rejected.');
        } catch (QueryException) {
            self::assertDatabaseCount('governance_election_voter_register_events', 2);
        }

        try {
            DB::table('governance_election_voter_registers')
                ->where('id', $register['id'])
                ->delete();
            self::fail('Direct SQL deletion of voter-register control records must be rejected.');
        } catch (QueryException) {
            self::assertDatabaseHas('governance_election_voter_registers', [
                'id' => $register['id'],
                'status' => 'reconciled',
            ]);
        }

        if (in_array(DB::getDriverName(), ['mysql', 'sqlite', 'pgsql'], true)) {
            try {
                DB::table('governance_election_voter_registers')
                    ->where('id', $register['id'])
                    ->update(['status' => 'prepared']);
                self::fail('A reconciled voter register must not move backward.');
            } catch (QueryException) {
                self::assertDatabaseHas('governance_election_voter_registers', [
                    'id' => $register['id'],
                    'status' => 'reconciled',
                ]);
            }
        }

        try {
            $service->assertApprovalBlocked((int) $tenant->id, $electionId, (int) $register['id'], $approver);
            self::fail('Approval must remain blocked until holder-level legal adjudication is implemented.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            self::assertDatabaseHas('governance_election_voter_registers', [
                'id' => $register['id'],
                'status' => 'reconciled',
                'electorate_state' => 'blocked_unverified',
            ]);
        }

        try {
            $service->assertApprovalBlocked((int) $tenant->id, $electionId, (int) $register['id'], $viewer);
            self::fail('A view-only actor must not reach the approval guard.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            self::assertDatabaseHas('governance_election_voter_registers', [
                'id' => $register['id'],
                'status' => 'reconciled',
            ]);
        }

        try {
            DB::table('governance_election_voter_register_events')->where('voter_register_id', $register['id'])->update(['reason' => 'tampered']);
            self::fail('Voter register lifecycle events must be immutable.');
        } catch (QueryException) {
            self::assertDatabaseHas('governance_election_voter_register_events', [
                'voter_register_id' => $register['id'],
                'event_type' => 'reconciled',
                'reason' => 'Independent voter register source and manifest reconciliation.',
            ]);
        }
    }

    public function test_voter_register_routes_use_dedicated_permissions(): void
    {
        $routes = [
            'api.governance.elections.voter-registers.index' => 'auth.permission:governance.election.register.view',
            'api.governance.elections.voter-registers.store' => 'auth.permission:governance.election.register.prepare',
            'api.governance.elections.voter-registers.show' => 'auth.permission:governance.election.register.view',
            'api.governance.elections.voter-registers.reconcile' => 'auth.permission:governance.election.register.reconcile',
        ];

        foreach ($routes as $name => $permission) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Missing route {$name}");
            self::assertContains($permission, $route->gatherMiddleware());
        }
    }

    public function test_holder_eligibility_cases_are_one_per_snapshot_holder_and_never_infer_eligibility(): void
    {
        [$tenant, $preparer] = $this->makeActor('eligibility-case-prepare', [
            'governance.election.register.view',
            'governance.election.register.prepare',
        ]);
        [, $reconciler] = $this->makeActor('eligibility-case-reconcile', [
            'governance.election.register.view',
            'governance.election.register.reconcile',
        ], $tenant);
        [, $linkedUser] = $this->makeActor('eligibility-case-linked-user', [], $tenant);

        $electionId = $this->makeAuthorizedElection($tenant, $preparer, $reconciler);
        $holderRows = [
            [
                'shareholder_type' => 'individual',
                'user_id' => $linkedUser->id,
                'representative_user_id' => null,
                'is_active' => true,
                'deleted_at' => null,
            ],
            [
                'shareholder_type' => 'individual',
                'user_id' => null,
                'representative_user_id' => null,
                'is_active' => false,
                'deleted_at' => null,
            ],
            [
                'shareholder_type' => 'company',
                'user_id' => null,
                'representative_user_id' => $linkedUser->id,
                'is_active' => true,
                'deleted_at' => now(),
            ],
        ];

        foreach ($holderRows as $index => $row) {
            DB::table('shareholders')->insert([
                'tenant_id' => $tenant->id,
                'shareholder_number' => 'ELIG-' . strtoupper(substr(uniqid(), -8)) . '-' . $index,
                'shareholder_type' => $row['shareholder_type'],
                'first_name_en' => $row['shareholder_type'] === 'individual' ? 'Eligibility Holder ' . $index : null,
                'entity_name_en' => $row['shareholder_type'] === 'company' ? 'Eligibility Entity ' . $index : null,
                'user_id' => $row['user_id'],
                'representative_user_id' => $row['representative_user_id'],
                'is_active' => $row['is_active'],
                'deleted_at' => $row['deleted_at'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $snapshotService = app(GovernanceElectionSourceSnapshotService::class);
        $snapshot = $snapshotService->capture(
            (int) $tenant->id,
            $electionId,
            '2026-01-01T00:00:00+03:00',
            $preparer,
        );
        $snapshotService->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Independent source snapshot reconciliation for holder-case initialization.',
            $reconciler,
        );

        $registerService = app(GovernanceElectionVoterRegisterService::class);
        $register = $registerService->prepare(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Prepare the technical register before creating holder review cases.',
            $preparer,
        );
        $registerService->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $register['id'],
            'Independently reconcile the technical voter-register control.',
            $reconciler,
        );

        $caseService = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionHolderEligibilityCaseService::class);
        $result = $caseService->initializeForRegister(
            (int) $tenant->id,
            $electionId,
            (int) $register['id'],
            $preparer,
        );

        self::assertSame(3, $result['case_count']);
        self::assertSame('unadjudicated', $result['case_state']);
        self::assertSame('blocked_unverified', $result['eligibility_state']);
        self::assertCount(3, $result['cases']);

        $snapshotHolders = DB::table('governance_election_source_snapshot_holders')
            ->where('snapshot_id', $snapshot['id'])
            ->orderBy('shareholder_id')
            ->get();
        foreach ($snapshotHolders as $holder) {
            self::assertDatabaseHas('governance_election_holder_eligibility_cases', [
                'tenant_id' => $tenant->id,
                'election_id' => $electionId,
                'voter_register_id' => $register['id'],
                'source_snapshot_id' => $snapshot['id'],
                'shareholder_id' => $holder->shareholder_id,
                'holder_digest' => $holder->holder_digest,
                'source_digest' => $snapshot['source_digest'],
                'manifest_digest' => $snapshot['manifest_digest'],
                'case_state' => 'unadjudicated',
                'eligibility_state' => 'blocked_unverified',
            ]);
        }

        // Repeated initialization is idempotent and cannot duplicate cases.
        $again = $caseService->initializeForRegister(
            (int) $tenant->id,
            $electionId,
            (int) $register['id'],
            $preparer,
        );
        self::assertSame(3, $again['case_count']);
        self::assertDatabaseCount('governance_election_holder_eligibility_cases', 3);

        // Case state and source bindings cannot be altered or deleted in A3.5.
        try {
            DB::table('governance_election_holder_eligibility_cases')
                ->where('voter_register_id', $register['id'])
                ->update(['eligibility_state' => 'eligible']);
            self::fail('A3.5 must not permit an eligibility decision before the adjudication stage.');
        } catch (QueryException) {
            self::assertDatabaseCount('governance_election_holder_eligibility_cases', 3);
        }

        try {
            DB::table('governance_election_holder_eligibility_cases')
                ->where('voter_register_id', $register['id'])
                ->delete();
            self::fail('Holder eligibility case records must be append-only.');
        } catch (QueryException) {
            self::assertDatabaseCount('governance_election_holder_eligibility_cases', 3);
        }
    }

    public function test_holder_case_initialization_fails_closed_for_prepared_changed_and_unauthorized_registers(): void
    {
        [$tenant, $preparer] = $this->makeActor('eligibility-gates-prepare', [
            'governance.election.register.view',
            'governance.election.register.prepare',
        ]);
        [, $reconciler] = $this->makeActor('eligibility-gates-reconcile', [
            'governance.election.register.view',
            'governance.election.register.reconcile',
        ], $tenant);
        [, $unauthorized] = $this->makeActor('eligibility-gates-unauthorized', [
            'governance.election.register.view',
        ], $tenant);

        $electionId = $this->makeAuthorizedElection($tenant, $preparer, $reconciler);
        $shareholderId = $this->makeShareholder($tenant);
        $snapshotService = app(GovernanceElectionSourceSnapshotService::class);
        $snapshot = $snapshotService->capture(
            (int) $tenant->id,
            $electionId,
            '2026-01-01T00:00:00+03:00',
            $preparer,
        );
        $snapshotService->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Initial independent source reconciliation.',
            $reconciler,
        );

        $registerService = app(GovernanceElectionVoterRegisterService::class);
        $register = $registerService->prepare(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Prepare register for holder-case fail-closed tests.',
            $preparer,
        );
        $caseService = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionHolderEligibilityCaseService::class);

        // A prepared-but-not-reconciled register must not create even a partial case set.
        try {
            $caseService->initializeForRegister(
                (int) $tenant->id,
                $electionId,
                (int) $register['id'],
                $preparer,
            );
            self::fail('Holder cases must not initialize from a merely prepared register.');
        } catch (\Illuminate\Validation\ValidationException) {
            self::assertDatabaseCount('governance_election_holder_eligibility_cases', 0);
        }

        $registerService->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $register['id'],
            'Independent register reconciliation for holder-case gate tests.',
            $reconciler,
        );

        // Permission denial is enforced by the service, not only by HTTP middleware.
        try {
            $caseService->initializeForRegister(
                (int) $tenant->id,
                $electionId,
                (int) $register['id'],
                $unauthorized,
            );
            self::fail('An actor without register.prepare must not initialize holder cases.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            self::assertDatabaseCount('governance_election_holder_eligibility_cases', 0);
        }

        // A later source reconciliation that detects changed inputs invalidates initialization.
        DB::table('shareholders')->where('id', $shareholderId)->update([
            'is_active' => false,
            'updated_at' => now(),
        ]);
        $changed = $snapshotService->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Reconcile again after a source record changed.',
            $reconciler,
        );
        self::assertSame('changed', $changed['result']);

        try {
            $caseService->initializeForRegister(
                (int) $tenant->id,
                $electionId,
                (int) $register['id'],
                $preparer,
            );
            self::fail('Holder cases must not initialize when the latest source reconciliation is changed.');
        } catch (\Illuminate\Validation\ValidationException) {
            self::assertDatabaseCount('governance_election_holder_eligibility_cases', 0);
        }

        self::assertDatabaseHas('governance_election_voter_registers', [
            'id' => $register['id'],
            'status' => 'reconciled',
            'electorate_state' => 'blocked_unverified',
        ]);
    }

    public function test_holder_evidence_metadata_and_event_chain_are_tenant_scoped_and_append_only(): void
    {
        [$tenant, $preparer] = $this->makeActor('evidence-schema-prepare', [
            'governance.election.register.view',
            'governance.election.register.prepare',
        ]);
        [, $reconciler] = $this->makeActor('evidence-schema-reconcile', [
            'governance.election.register.view',
            'governance.election.register.reconcile',
        ], $tenant);

        $electionId = $this->makeAuthorizedElection($tenant, $preparer, $reconciler);
        $this->makeShareholder($tenant);

        $snapshotService = app(GovernanceElectionSourceSnapshotService::class);
        $snapshot = $snapshotService->capture(
            (int) $tenant->id,
            $electionId,
            '2026-01-01T00:00:00+03:00',
            $preparer,
        );
        $snapshotService->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Evidence schema fixture source reconciliation.',
            $reconciler,
        );

        $registerService = app(GovernanceElectionVoterRegisterService::class);
        $register = $registerService->prepare(
            (int) $tenant->id,
            $electionId,
            (int) $snapshot['id'],
            'Evidence schema fixture register preparation.',
            $preparer,
        );
        $registerService->reconcile(
            (int) $tenant->id,
            $electionId,
            (int) $register['id'],
            'Evidence schema fixture register reconciliation.',
            $reconciler,
        );

        $cases = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionHolderEligibilityCaseService::class)
            ->initializeForRegister((int) $tenant->id, $electionId, (int) $register['id'], $preparer);
        self::assertCount(1, $cases['cases']);
        $case = $cases['cases'][0];

        $now = now('UTC');
        $evidenceId = DB::table('governance_election_holder_evidence_items')->insertGetId([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'voter_register_id' => $register['id'],
            'source_snapshot_id' => $snapshot['id'],
            'holder_case_id' => $case->id,
            'shareholder_id' => $case->shareholder_id,
            'holder_digest' => $case->holder_digest,
            'source_digest' => $case->source_digest,
            'case_manifest_digest' => $case->manifest_digest,
            'evidence_class' => 'identity',
            'document_type_code' => 'identity_document',
            'issuer_label' => 'Fixture issuer',
            'source_reference_token' => null,
            'source_reference_hmac' => null,
            'source_reference_hmac_key_version' => null,
            'original_media_type' => 'application/pdf',
            'original_byte_length' => 3,
            'original_sha256' => hash('sha256', 'abc'),
            'manifest_profile' => 'arna-evidence-jcs-v1',
            'canonical_manifest_sha256' => hash('sha256', '{}'),
            'storage_provider' => 'minio',
            'object_key' => 'opaque-test-object-001',
            'object_version_id' => null,
            'encryption_profile' => 'AES-256-GCM',
            'encryption_nonce' => 'AAAAAAAAAAAAAAAA',
            'encryption_tag' => 'AAAAAAAAAAAAAAAA',
            'encryption_aad_version' => 'arna-evidence-aad-v1',
            'key_provider' => 'vault-transit',
            'key_version' => 'test-key-v1',
            'wrapped_data_key' => 'test-only-wrapped-key-material',
            'retention_policy_code' => 'identity-purpose-v1',
            'retention_policy_version' => '1',
            'retention_basis_date' => '2026-01-01',
            'retain_until' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $eventService = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionHolderEvidenceEventService::class);
        $first = $eventService->append(
            (int) $tenant->id,
            $evidenceId,
            (int) $preparer->id,
            'received',
            ['zeta' => 1, 'alpha' => 'accepted'],
        );
        $second = $eventService->append(
            (int) $tenant->id,
            $evidenceId,
            (int) $reconciler->id,
            'integrity_checked',
            ['digest_match' => true, 'byte_length' => 3],
        );

        self::assertSame(1, $first['sequence']);
        self::assertSame(2, $second['sequence']);
        self::assertSame($first['event_digest'], $second['prior_event_digest']);
        self::assertSame(
            '{"alpha":"accepted","zeta":1}',
            DB::table('governance_election_holder_evidence_events')->where('id', $first['id'])->value('payload_json'),
        );
        self::assertDatabaseHas('governance_election_holder_evidence_events', [
            'id' => $second['id'],
            'tenant_id' => $tenant->id,
            'evidence_item_id' => $evidenceId,
            'sequence' => 2,
            'event_type' => 'integrity_checked',
        ]);

        try {
            DB::table('governance_election_holder_evidence_items')
                ->where('id', $evidenceId)
                ->update(['original_sha256' => str_repeat('f', 64)]);
            self::fail('Evidence metadata must reject in-place updates.');
        } catch (QueryException) {
            self::assertDatabaseHas('governance_election_holder_evidence_items', [
                'id' => $evidenceId,
                'original_sha256' => hash('sha256', 'abc'),
            ]);
        }

        try {
            DB::table('governance_election_holder_evidence_events')
                ->where('id', $first['id'])
                ->update(['event_type' => 'disputed']);
            self::fail('Evidence events must reject in-place updates.');
        } catch (QueryException) {
            self::assertDatabaseHas('governance_election_holder_evidence_events', [
                'id' => $first['id'],
                'event_type' => 'received',
            ]);
        }

        try {
            DB::table('governance_election_holder_evidence_events')
                ->where('id', $first['id'])
                ->delete();
            self::fail('Evidence events must reject deletion.');
        } catch (QueryException) {
            self::assertDatabaseCount('governance_election_holder_evidence_events', 2);
        }

        try {
            DB::table('governance_election_holder_evidence_items')
                ->where('id', $evidenceId)
                ->delete();
            self::fail('Evidence metadata must reject deletion.');
        } catch (QueryException) {
            self::assertDatabaseCount('governance_election_holder_evidence_items', 1);
        }

        self::assertDatabaseHas('governance_election_holder_eligibility_cases', [
            'id' => $case->id,
            'case_state' => 'unadjudicated',
            'eligibility_state' => 'blocked_unverified',
        ]);
        self::assertDatabaseHas('governance_election_voter_registers', [
            'id' => $register['id'],
            'electorate_state' => 'blocked_unverified',
        ]);
    }

    public function test_a36_canonical_manifest_sha256_reference_vectors(): void
    {
        $vectors = [
            [
                '{}',
                '44136fa355b3678a1146ad16f7e8649e94fb4fc21fe77e8310c060f61caaff8a',
            ],
            [
                '{"evidence_class":"identity","manifest_version":"arna-evidence-jcs-v1","original_byte_length":"3","original_sha256":"ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad","tenant_id":"7"}',
                '76be2030ad069c898201ed62e57fa9dbcae976975aee215c203cfa2e58a016cf',
            ],
            [
                '{"issuer_label":"ማሌ","manifest_version":"arna-evidence-jcs-v1","source_date":"2026-12-28","tenant_id":"7"}',
                '3a260ea98cce72ec58bc23220d638e588dca29ced53f1085188e1aef9583508f',
            ],
        ];

        foreach ($vectors as [$canonicalBytes, $expectedDigest]) {
            self::assertSame($expectedDigest, hash('sha256', $canonicalBytes));
        }

        self::assertSame(
            'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad',
            hash('sha256', 'abc'),
        );
    }

}
