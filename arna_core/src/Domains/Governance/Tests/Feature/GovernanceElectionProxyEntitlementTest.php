<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceSeeder;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionProxyEntitlementService;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TenantSeeder;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class GovernanceElectionProxyEntitlementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        if (getenv('ARNA_MIGRATIONS_PRELOADED') === 'true') {
            RefreshDatabaseState::$migrated = true;
        }
        parent::setUp();
    }

    public function test_proxy_permissions_are_explicit_and_separated_by_role(): void
    {
        $this->seed(TenantSeeder::class);
        $this->seed(RoleSeeder::class);
        $this->seed(GovernanceSeeder::class);

        $shareholder = Role::query()->where('slug', 'shareholder')->firstOrFail();
        $shareholderPermissions = $shareholder->permissions()->pluck('slug')->all();
        foreach ([
            'governance.proxy.view_own',
            'governance.proxy.create_own',
            'governance.proxy.update_own',
            'governance.proxy.submit',
        ] as $permission) {
            self::assertContains($permission, $shareholderPermissions);
        }
        self::assertNotContains('governance.proxy.view', $shareholderPermissions);
        self::assertNotContains('governance.proxy.approve', $shareholderPermissions);
        self::assertNotContains('governance.proxy.review', $shareholderPermissions);

        $secretary = Role::query()->where('slug', 'secretary')->firstOrFail();
        $secretaryPermissions = $secretary->permissions()->pluck('slug')->all();
        self::assertContains('governance.proxy.verify_identity', $secretaryPermissions);
        self::assertContains('governance.proxy.verify_document', $secretaryPermissions);
        self::assertContains('governance.proxy.review', $secretaryPermissions);
        self::assertNotContains('governance.proxy.approve', $secretaryPermissions);

        $president = Role::query()->where('slug', 'president')->firstOrFail();
        $presidentPermissions = $president->permissions()->pluck('slug')->all();
        self::assertContains('governance.proxy.approve', $presidentPermissions);
        self::assertContains('governance.proxy.reject', $presidentPermissions);
        self::assertNotContains('governance.proxy.review', $presidentPermissions);
        self::assertNotContains('governance.proxy.verify_identity', $presidentPermissions);
    }

    public function test_technical_proxy_reservation_succeeds_while_ballot_activation_is_pending(): void
    {
        $tenant = Tenant::query()->create([
            'name_am' => 'የቴክኒክ ውክልና ሙከራ',
            'name_en' => 'Technical proxy reservation test',
            'slug' => 'proxy-technical-' . uniqid(),
            'domain' => 'proxy-technical-' . uniqid() . '.example.test',
            'is_active' => true,
        ]);

        $actors = [];
        foreach (['submitter', 'identity', 'documents', 'reviewer', 'approver'] as $role) {
            $actors[$role] = (int) DB::table('users')->insertGetId([
                'first_name_en' => 'Proxy',
                'father_name_en' => ucfirst($role),
                'email' => $role . '-' . uniqid() . '@example.test',
                'password' => bcrypt('not-used-in-test'),
                'locale' => 'am',
                'is_active' => true,
                'default_tenant_id' => $tenant->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_number' => 'PT-' . strtoupper(substr(uniqid(), -8)),
            'shareholder_type' => 'individual',
            'first_name_en' => 'Technical Holder',
            'father_name_en' => 'Proxy',
            'grandfather_name_en' => 'Test',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $electionId = (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'PT-ELECTION-' . strtoupper(substr(uniqid(), -8)),
            'election_scope' => 'board',
            'election_type' => 'board',
            'governance_model' => 'share_company',
            'electorate_basis' => 'shareholders_on_record_date',
            'vote_weight_basis' => 'eligible_shares',
            'ballot_secrecy' => 'secret',
            'status' => 'authorized',
            'rule_set_version' => 'test-v1',
            'rule_set_digest' => str_repeat('b', 64),
            'timezone' => 'Africa/Addis_Ababa',
            'scheduled_start_at' => now()->addDays(10),
            'version' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $authorizationId = (int) DB::table('governance_proxy_authorizations')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_id' => $shareholderId,
            'representative_name_en' => 'Independent technical proxy',
            'reference_code' => 'PT-PROXY-' . strtoupper(substr(uniqid(), -8)),
            'authority_scope' => 'limited',
            'appointment_scope_type' => 'election',
            'appointment_scope_id' => $electionId,
            'permitted_activities' => json_encode(['vote'], JSON_THROW_ON_ERROR),
            'effective_from' => now()->toDateString(),
            'effective_until' => now()->addDays(20)->toDateString(),
            'status' => 'approved',
            'identity_verification_status' => 'verified',
            'identity_verified_by' => $actors['identity'],
            'identity_verified_at' => now(),
            'document_verification_status' => 'verified',
            'document_verified_by' => $actors['documents'],
            'document_verified_at' => now(),
            'submitted_by' => $actors['submitter'],
            'submitted_at' => now(),
            'reviewed_by' => $actors['reviewer'],
            'reviewed_at' => now(),
            'created_by' => $actors['submitter'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('governance_proxy_events')->insert([
            'tenant_id' => $tenant->id,
            'authorization_id' => $authorizationId,
            'actor_id' => $actors['approver'],
            'event_type' => 'decision.approved',
            'from_status' => 'reviewed',
            'to_status' => 'approved',
            'payload' => json_encode(['reason' => 'Independent approval fixture'], JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
        ]);

        $service = app(GovernanceElectionProxyEntitlementService::class);
        $eligibility = $service->evaluateProxyEligibility((int) $tenant->id, $electionId, $authorizationId);

        self::assertTrue($eligibility['eligible'], 'Verified proxy workflow must be technically eligible without legal/electorate evidence.');
        self::assertFalse($eligibility['activation_eligible']);
        self::assertSame('blocked', $eligibility['activation_status']);
        self::assertNotEmpty($eligibility['activation_reasons']);
        self::assertSame('disabled_pending_legal_evidence', $eligibility['ballot_activation']);

        $reservation = $service->reserveProxy((int) $tenant->id, $electionId, $authorizationId, $actors['approver']);
        self::assertTrue($reservation['eligible']);
        self::assertSame('reserved', $reservation['status']);
        self::assertFalse($reservation['activation_eligible']);
        self::assertSame('disabled_pending_legal_evidence', $reservation['ballot_activation']);
        self::assertDatabaseHas('governance_election_entitlement_claims', [
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'shareholder_id' => $shareholderId,
            'channel' => 'proxy',
            'proxy_authorization_id' => $authorizationId,
            'source_snapshot_id' => null,
            'status' => 'reserved',
        ]);
    }

    public function test_proxy_entitlement_blocks_when_independent_approval_is_missing(): void
    {
        $tenant = Tenant::query()->create([
            'name_am' => 'የውክልና ሙከራ',
            'name_en' => 'Proxy entitlement test',
            'slug' => 'proxy-entitlement-' . uniqid(),
            'domain' => 'proxy-entitlement-' . uniqid() . '.example.test',
            'is_active' => true,
        ]);

        $actorId = (int) DB::table('users')->insertGetId([
            'first_name_en' => 'Proxy',
            'father_name_en' => 'Test',
            'email' => 'proxy-test-' . uniqid() . '@example.test',
            'password' => bcrypt('not-used-in-test'),
            'locale' => 'am',
            'is_active' => true,
            'default_tenant_id' => $tenant->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_number' => 'PX-' . strtoupper(substr(uniqid(), -8)),
            'shareholder_type' => 'individual',
            'first_name_en' => 'Proxy Holder',
            'father_name_en' => 'Test',
            'grandfather_name_en' => 'User',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $electionId = (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'PX-ELECTION-' . strtoupper(substr(uniqid(), -8)),
            'election_scope' => 'board',
            'election_type' => 'board',
            'governance_model' => 'share_company',
            'electorate_basis' => 'shareholders_on_record_date',
            'vote_weight_basis' => 'eligible_shares',
            'ballot_secrecy' => 'secret',
            'status' => 'authorized',
            'rule_set_version' => 'test-v1',
            'rule_set_digest' => str_repeat('a', 64),
            'timezone' => 'Africa/Addis_Ababa',
            'scheduled_start_at' => now()->addDays(10),
            'version' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $authorizationId = (int) DB::table('governance_proxy_authorizations')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_id' => $shareholderId,
            'representative_name_en' => 'Independent proxy',
            'reference_code' => 'PX-TEST-' . strtoupper(substr(uniqid(), -8)),
            'authority_scope' => 'limited',
            'appointment_scope_type' => 'election',
            'appointment_scope_id' => $electionId,
            'permitted_activities' => json_encode(['vote'], JSON_THROW_ON_ERROR),
            'effective_from' => now()->toDateString(),
            'effective_until' => now()->addDays(20)->toDateString(),
            'status' => 'approved',
            'identity_verification_status' => 'verified',
            'document_verification_status' => 'verified',
            'submitted_by' => $actorId,
            'created_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = app(GovernanceElectionProxyEntitlementService::class)
            ->reserveProxy((int) $tenant->id, $electionId, $authorizationId, $actorId);

        self::assertFalse($result['eligible'], 'The missing independent approval record must block technical reservation.');
        self::assertSame('blocked', $result['status']);
        self::assertFalse($result['activation_eligible']);
        self::assertSame('blocked', $result['activation_status']);
        self::assertNotEmpty($result['activation_reasons']);
        self::assertSame('disabled_pending_technical_proxy', $result['ballot_activation']);
        $personalResult = app(GovernanceElectionProxyEntitlementService::class)
            ->reserveNonProxyChannel((int) $tenant->id, $electionId, $shareholderId, 'physical', $actorId);
        self::assertFalse($personalResult['eligible']);
        self::assertSame('blocked', $personalResult['status']);
        self::assertDatabaseMissing('governance_election_entitlement_claims', [
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'shareholder_id' => $shareholderId,
        ]);
        self::assertNotEmpty($result['reasons']);
        self::assertDatabaseMissing('governance_election_entitlement_claims', [
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'shareholder_id' => $shareholderId,
        ]);



        DB::table('governance_election_entitlement_claims')->insert([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'shareholder_id' => $shareholderId,
            'channel' => 'personal',
            'status' => 'reserved',
            'reserved_by' => $actorId,
            'reserved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conflicted = app(GovernanceElectionProxyEntitlementService::class)
            ->evaluateProxyEligibility((int) $tenant->id, $electionId, $authorizationId);
        self::assertContains(
            'This shareholder already has an active entitlement claim on another voting channel or proxy assignment.',
            $conflicted['reasons']
        );
        self::assertSame('conflict', $conflicted['status']);
        self::assertTrue($conflicted['conflict']);
        self::assertSame('personal', $conflicted['existing_claim']['channel']);

        $physicalConflict = app(GovernanceElectionProxyEntitlementService::class)
            ->reserveNonProxyChannel((int) $tenant->id, $electionId, $shareholderId, 'physical', $actorId);
        self::assertFalse($physicalConflict['eligible']);
        self::assertSame('conflict', $physicalConflict['status']);
        self::assertSame('personal', $physicalConflict['existing_claim']['channel']);
        DB::table('governance_election_entitlement_claims')
            ->where('tenant_id', $tenant->id)->where('election_id', $electionId)
            ->where('shareholder_id', $shareholderId)->delete();

        DB::table('governance_election_entitlement_claims')->insert([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'shareholder_id' => $shareholderId,
            'channel' => 'proxy',
            'proxy_authorization_id' => $authorizationId,
            'status' => 'reserved',
            'reserved_by' => $actorId,
            'reserved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $revoked = app(GovernanceElectionProxyEntitlementService::class)
            ->revokeUnusedProxyEntitlements((int) $tenant->id, $authorizationId, $actorId, 'Appointment revoked before use.');
        self::assertSame(1, $revoked);
        self::assertDatabaseHas('governance_election_entitlement_claims', [
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'shareholder_id' => $shareholderId,
            'status' => 'revoked',
            'revoked_by' => $actorId,
        ]);
        self::assertDatabaseHas('governance_election_entitlement_claim_events', [
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'event_type' => 'revoked',
            'from_status' => 'reserved',
            'to_status' => 'revoked',
            'reason' => 'Appointment revoked before use.',
        ]);

        self::assertTrue(Schema::hasColumn('governance_proxy_authorizations', 'appointment_scope_type'));
        self::assertTrue(Schema::hasColumn('governance_proxy_authorizations', 'appointment_scope_id'));
        self::assertTrue(Schema::hasColumn('governance_election_entitlement_claims', 'consumed_by'));
        self::assertTrue(Schema::hasColumn('governance_election_entitlement_claims', 'revocation_reason'));
        self::assertFalse(Schema::hasColumn('governance_election_entitlement_claims', 'ballot_choice'));
        self::assertFalse(Schema::hasColumn('governance_election_entitlement_claims', 'candidate_id'));

        $revokedClaim = DB::table('governance_election_entitlement_claims')
            ->where('tenant_id', $tenant->id)->where('election_id', $electionId)
            ->where('shareholder_id', $shareholderId)->first();
        $consumeRejected = false;
        try {
            app(GovernanceElectionProxyEntitlementService::class)
                ->consumeClaim((int) $tenant->id, (int) $revokedClaim->id, $actorId);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            $consumeRejected = true;
        }
        self::assertTrue($consumeRejected, 'A revoked unused entitlement must never be consumed.');

        $duplicateRejected = false;
        try {
            DB::table('governance_election_entitlement_claims')->insert([
                'tenant_id' => $tenant->id,
                'election_id' => $electionId,
                'shareholder_id' => $shareholderId,
                'channel' => 'physical',
                'status' => 'reserved',
                'reserved_by' => $actorId,
                'reserved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $exception) {
            $duplicateRejected = true;
        }
        self::assertTrue($duplicateRejected, 'The database must enforce one entitlement row per shareholder and election even after revocation.');

    }

    public function test_personal_entitlement_reservation_requires_acceptance_of_the_exact_blocked_unverified_snapshot(): void
    {
        $tenant = Tenant::query()->create([
            'name_am' => 'የመራጮች ተቀባይነት ሙከራ',
            'name_en' => 'Accepted electorate reservation test',
            'slug' => 'accepted-electorate-' . uniqid(),
            'domain' => 'accepted-electorate-' . uniqid() . '.example.test',
            'is_active' => true,
        ]);

        $actorIds = [];
        foreach (['preparer', 'reconciler', 'acceptor', 'authority-recorder', 'authority-reviewer', 'authority-verifier'] as $role) {
            $actorIds[$role] = (int) DB::table('users')->insertGetId([
                'first_name_en' => 'Electorate',
                'father_name_en' => ucfirst($role),
                'email' => $role . '-' . uniqid() . '@example.test',
                'password' => bcrypt('not-used-in-test'),
                'locale' => 'am',
                'is_active' => true,
                'default_tenant_id' => $tenant->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_number' => 'EA-' . strtoupper(substr(uniqid(), -8)),
            'shareholder_type' => 'individual',
            'first_name_en' => 'Accepted Holder',
            'father_name_en' => 'Test',
            'grandfather_name_en' => 'User',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $digest = str_repeat('a', 64);
        $manifestDigest = str_repeat('b', 64);
        $documentId = 900001;
        $electionId = (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'EA-ELECTION-' . strtoupper(substr(uniqid(), -8)),
            'election_scope' => 'board',
            'election_type' => 'board',
            'governance_model' => 'share_company',
            'electorate_basis' => 'shareholders_on_record_date',
            'vote_weight_basis' => 'eligible_shares',
            'ballot_secrecy' => 'secret',
            'status' => 'authorized',
            'rule_set_version' => 'accepted-test-v1',
            'rule_set_digest' => $manifestDigest,
            'authority_document_id' => $documentId,
            'authority_evidence_digest' => $digest,
            'authority_verified_by' => $actorIds['authority-verifier'],
            'authority_verified_at' => now(),
            'scheduled_start_at' => now()->addDays(10),
            'version' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $authorityEvidenceId = (int) DB::table('governance_election_authority_evidence')->insertGetId([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'instrument_type' => 'election_authority',
            'instrument_reference' => 'AUTH-EA-001',
            'document_id' => $documentId,
            'storage_reference' => 'files:900001',
            'content_sha256' => $digest,
            'status' => 'verified',
            'recorded_by' => $actorIds['authority-recorder'],
            'reviewed_by' => $actorIds['authority-reviewer'],
            'reviewed_at' => now(),
            'review_reason' => 'Independent authority evidence review fixture',
            'verified_by' => $actorIds['authority-verifier'],
            'verified_at' => now(),
            'verification_reason' => 'Independent authority verification fixture',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('governance_elections')->where('id', $electionId)->update([
            'authority_evidence_id' => $authorityEvidenceId,
        ]);

        $snapshotId = (int) DB::table('governance_election_source_snapshots')->insertGetId([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'version' => 1,
            'source_schema_version' => '1.0',
            'record_date_time_utc' => now()->utc(),
            'record_date_timezone' => '+00:00',
            'database_timezone' => 'UTC',
            'captured_at_utc' => now()->utc(),
            'source_digest' => $digest,
            'manifest_digest' => $manifestDigest,
            'shareholder_count' => 1,
            'holding_count' => 0,
            'ledger_entry_count' => 0,
            'snapshot_state' => 'captured',
            'electorate_state' => 'blocked_unverified',
            'prepared_by' => $actorIds['preparer'],
            'prepared_at_utc' => now()->utc(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('governance_election_source_snapshot_holders')->insert([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'snapshot_id' => $snapshotId,
            'shareholder_id' => $shareholderId,
            'shareholder_type' => 'individual',
            'current_status' => 'active',
            'identity_temporal_state' => 'current',
            'holder_digest' => str_repeat('c', 64),
            'holding_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('governance_election_source_snapshot_reconciliations')->insert([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'snapshot_id' => $snapshotId,
            'observed_source_digest' => $digest,
            'result' => 'matched',
            'reason' => 'Independent matching source reconciliation fixture',
            'reconciled_by' => $actorIds['reconciler'],
            'reconciled_at_utc' => now()->utc(),
            'created_at' => now(),
        ]);
        DB::table('governance_election_electorate_acceptances')->insert([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'snapshot_id' => $snapshotId,
            'snapshot_version' => 1,
            'snapshot_source_digest' => $digest,
            'snapshot_manifest_digest' => $manifestDigest,
            'authority_evidence' => json_encode(['authority_evidence_id' => $authorityEvidenceId], JSON_THROW_ON_ERROR),
            'legal_evidence' => json_encode([], JSON_THROW_ON_ERROR),
            'state' => 'accepted',
            'prepared_by' => $actorIds['preparer'],
            'prepared_at_utc' => now()->utc(),
            'accepted_by' => $actorIds['acceptor'],
            'accepted_at_utc' => now()->utc(),
            'acceptance_reason' => 'Independent legal electorate acceptance fixture',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $reservation = app(GovernanceElectionProxyEntitlementService::class)
            ->reserveNonProxyChannel((int) $tenant->id, $electionId, $shareholderId, 'personal', $actorIds['acceptor']);

        self::assertTrue($reservation['eligible']);
        self::assertSame('reserved', $reservation['status']);
        self::assertSame('synthetic_only_pending_independent_production_approval', $reservation['ballot_activation']);
        self::assertSame('blocked_unverified', DB::table('governance_election_source_snapshots')->where('id', $snapshotId)->value('electorate_state'));
        self::assertDatabaseHas('governance_election_entitlement_claims', [
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'shareholder_id' => $shareholderId,
            'channel' => 'personal',
            'source_snapshot_id' => $snapshotId,
            'status' => 'reserved',
        ]);
    }

}
