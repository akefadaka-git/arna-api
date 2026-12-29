<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCommitteeSecurityService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCommitteeAppointmentService;
use RuntimeException;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\People\Models\PersonTenantAccess;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class GovernanceElectionCommitteeSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $administrator;
    private User $committeeMember;
    private Person $administratorPerson;
    private Person $committeePerson;
    private Person $candidate;
    private int $electionId;
    private int $authorityEvidenceId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::query()->create([
            'name_am' => 'የምርጫ ሙከራ',
            'name_en' => 'Election Security Test',
            'slug' => 'election-security-test',
            'domain' => 'election-security-test.example.test',
            'is_active' => true,
        ]);
        $this->withHeader('X-Tenant-ID', (string) $this->tenant->id);

        $this->administrator = $this->makeUser('election-admin@example.test');
        $this->committeeMember = $this->makeUser('committee-member@example.test');
        $this->administratorPerson = $this->makePerson($this->administrator);
        $this->committeePerson = $this->makePerson($this->committeeMember);
        $this->candidate = $this->makePerson($this->makeUser('candidate@example.test'));

        $this->grantPermission($this->administrator, 'governance.election.committee.administer');
        $this->grantPermission($this->committeeMember, 'governance.election.committee.conflict.declare');
        $this->grantPermission($this->committeeMember, 'governance.election.committee.decide');

        $this->createElectionFixtures();
    }

    public function test_administrator_grant_and_revocation_are_tenant_scoped_and_audited(): void
    {
        Sanctum::actingAs($this->administrator, ['*']);

        $this->postJson(route('api.governance.elections.committee.admins.store', ['election' => $this->electionId]), [
            'person_id' => $this->committeePerson->id,
            'user_id' => $this->committeeMember->id,
            'appointment_reference' => 'GA-RESOLUTION-TEST-001',
        ])->assertCreated()->assertJsonPath('data.status', 'active');

        $this->patchJson(route('api.governance.elections.committee.admins.revoke', [
            'election' => $this->electionId,
            'userId' => $this->committeeMember->id,
        ]), ['reason' => 'Committee administrator duties concluded'])
            ->assertOk()
            ->assertJsonPath('data.revoked', true);

        $events = DB::table('governance_election_committee_security_events')
            ->where('tenant_id', $this->tenant->id)
            ->where('election_id', $this->electionId)
            ->orderBy('sequence')
            ->get();

        $this->assertCount(2, $events);
        $this->assertSame('committee_admin.granted', $events[0]->event_type);
        $this->assertSame('committee_admin.revoked', $events[1]->event_type);
        $this->assertSame(1, (int) $events[0]->sequence);
        $this->assertSame(2, (int) $events[1]->sequence);
        $this->assertSame($events[0]->event_hash, $events[1]->previous_hash);
        $this->assertSame(64, strlen($events[0]->event_hash));
        $this->assertSame(64, strlen($events[1]->event_hash));

        $integrity = app(GovernanceElectionCommitteeSecurityService::class)
            ->verifySecurityEventChain((int) $this->tenant->id, $this->electionId);
        $this->assertTrue($integrity['valid']);
        $this->assertSame(2, $integrity['verified_events']);
        $this->assertNull($integrity['first_invalid_sequence']);

        $auditEntries = DB::table('audit_logs')->where('tenant_id', $this->tenant->id)
            ->whereIn('action', [
                'governance.election.committee.admin.granted',
                'governance.election.committee.admin.revoked',
            ])->orderBy('id')->get();
        $this->assertCount(2, $auditEntries);
        $grantMetadata = json_decode((string) $auditEntries[0]->metadata, true, 512, JSON_THROW_ON_ERROR);
        $revokeMetadata = json_decode((string) $auditEntries[1]->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($this->electionId, $grantMetadata['election_id']);
        $this->assertSame($this->electionId, $revokeMetadata['election_id']);
        $this->assertNotEmpty($grantMetadata['correlation_key']);
        $this->assertNotEmpty($revokeMetadata['correlation_key']);
        $this->assertSame($grantMetadata['correlation_key'], $auditEntries[0]->request_id);
        $this->assertSame($revokeMetadata['correlation_key'], $auditEntries[1]->request_id);
        $this->assertArrayNotHasKey('reason', $revokeMetadata);
        $this->assertStringNotContainsString('Committee administrator duties concluded', json_encode($revokeMetadata, JSON_THROW_ON_ERROR));
        $revocationPayload = json_decode((string) $events[1]->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('reason_sha256', $revocationPayload);
        $this->assertArrayNotHasKey('reason', $revocationPayload);

        DB::table('governance_election_committee_security_events')->where('id', $events[0]->id)
            ->update(['payload' => json_encode(['tampered' => true], JSON_THROW_ON_ERROR)]);
        $tamperedIntegrity = app(GovernanceElectionCommitteeSecurityService::class)
            ->verifySecurityEventChain((int) $this->tenant->id, $this->electionId);
        $this->assertFalse($tamperedIntegrity['valid']);
        $this->assertSame(1, $tamperedIntegrity['first_invalid_sequence']);
    }

    public function test_committee_audit_failure_rolls_back_admin_grant_and_security_chain_event(): void
    {
        $auditEnabled = config('arna.features.audit_enabled', true);
        config()->set('arna.features.audit_enabled', false);
        try {
            app(GovernanceElectionCommitteeSecurityService::class)->grantAdministrator(
                (int) $this->tenant->id,
                $this->electionId,
                (int) $this->committeePerson->id,
                (int) $this->committeeMember->id,
                'GA-RESOLUTION-AUDIT-FAILURE',
                $this->administrator,
            );
            $this->fail('Committee administrator grants must fail closed when central audit persistence is unavailable.');
        } catch (RuntimeException) {
            $this->assertSame(0, DB::table('governance_election_committee_admins')
                ->where('tenant_id', $this->tenant->id)->where('election_id', $this->electionId)->count());
            $this->assertSame(0, DB::table('governance_election_committee_security_events')
                ->where('tenant_id', $this->tenant->id)->where('election_id', $this->electionId)->count());
        } finally {
            config()->set('arna.features.audit_enabled', $auditEnabled);
        }
        $this->assertSame(0, DB::table('audit_logs')->where('tenant_id', $this->tenant->id)
            ->where('action', 'governance.election.committee.admin.granted')->count());
    }

    public function test_committee_appointment_and_revocation_are_centrally_audited_with_hashes(): void
    {
        $this->grantPermission($this->administrator, 'governance.election.committee.appoint');
        $this->grantPermission($this->administrator, 'governance.election.committee.revoke');
        $service = app(GovernanceElectionCommitteeAppointmentService::class);
        $member = $service->appoint(
            (int) $this->tenant->id, $this->electionId,
            (int) $this->committeePerson->id, (int) $this->committeeMember->id,
            $this->authorityEvidenceId, 'GA-RESOLUTION-APPOINTMENT-AUDIT',
            'committee_member', false, now('UTC')->toDateTimeString(), $this->administrator,
        );
        $service->revoke(
            (int) $this->tenant->id, $this->electionId, (int) $member->id,
            'Committee appointment period concluded.', $this->administrator,
        );
        $audits = DB::table('audit_logs')->where('tenant_id', $this->tenant->id)
            ->whereIn('action', [
                'governance.election.committee.member.appointed',
                'governance.election.committee.member.revoked',
            ])->orderBy('id')->get();
        $this->assertCount(2, $audits);
        foreach ($audits as $audit) {
            $metadata = json_decode((string) $audit->metadata, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($this->electionId, $metadata['election_id']);
            $this->assertNotEmpty($metadata['correlation_key']);
            $this->assertSame($metadata['correlation_key'], $audit->request_id);
            $this->assertArrayHasKey('payload_sha256', $metadata);
        }
        $revocationMetadata = json_decode((string) $audits[1]->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('reason_sha256', $revocationMetadata);
        $this->assertArrayNotHasKey('reason', $revocationMetadata);
    }

    public function test_immediate_family_conflict_is_recorded_and_blocks_candidate_decision(): void
    {
        DB::table('governance_election_committee_members')->insert([
            'tenant_id' => $this->tenant->id,
            'election_id' => $this->electionId,
            'person_id' => $this->committeePerson->id,
            'user_id' => $this->committeeMember->id,
            'member_role' => 'committee_member',
            'ex_officio' => false,
            'status' => 'active',
            'appointed_at' => now(),
            'recused_at' => null,
            'recusal_scope' => null,
            'appointment_reference' => 'GA-RESOLUTION-TEST-002',
            'appointment_evidence_id' => $this->authorityEvidenceId,
            'appointed_by' => $this->administrator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->committeeMember, ['*']);

        $this->postJson(route('api.governance.elections.committee.conflicts.store', ['election' => $this->electionId]), [
            'subject_person_id' => $this->candidate->id,
            'conflict_type' => 'immediate_family',
            'scope' => 'candidate',
            'disclosure' => 'The candidate is an immediate family member.',
            'evidence_reference' => 'DECLARATION-TEST-001',
        ])->assertCreated()->assertJsonPath('data.conflict_type', 'immediate_family');

        $conflictAudit = DB::table('audit_logs')->where('tenant_id', $this->tenant->id)
            ->where('action', 'governance.election.committee.conflict.declared')->first();
        $this->assertNotNull($conflictAudit);
        $conflictMetadata = json_decode((string) $conflictAudit->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($this->electionId, $conflictMetadata['election_id']);
        $this->assertSame(hash('sha256', 'The candidate is an immediate family member.'), $conflictMetadata['disclosure_sha256']);
        $this->assertArrayNotHasKey('disclosure', $conflictMetadata);

        $this->expectException(AuthorizationException::class);
        app(GovernanceElectionCommitteeSecurityService::class)->assertMayDecide(
            (int) $this->tenant->id,
            $this->electionId,
            (int) $this->candidate->id,
            $this->committeeMember,
        );
    }

    public function test_unscoped_legacy_recusal_fails_closed(): void
    {
        DB::table('governance_election_committee_members')->insert([
            'tenant_id' => $this->tenant->id,
            'election_id' => $this->electionId,
            'person_id' => $this->committeePerson->id,
            'user_id' => $this->committeeMember->id,
            'member_role' => 'committee_member',
            'ex_officio' => false,
            'status' => 'active',
            'appointed_at' => now(),
            'recused_at' => now(),
            'recusal_scope' => null,
            'appointment_reference' => 'GA-RESOLUTION-TEST-003',
            'appointment_evidence_id' => $this->authorityEvidenceId,
            'appointed_by' => $this->administrator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);
        app(GovernanceElectionCommitteeSecurityService::class)->assertMayDecide(
            (int) $this->tenant->id,
            $this->electionId,
            (int) $this->candidate->id,
            $this->committeeMember,
        );
    }

    private function createElectionFixtures(): void
    {
        if (!Schema::hasTable('governance_elections')) {
            Schema::create('governance_elections', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->string('code', 80);
                $table->string('title');
                $table->string('status', 24)->default('planned');
                $table->string('voting_method', 32)->default('physical');
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('governance_election_committee_members')) {
            Schema::create('governance_election_committee_members', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->index();
                $table->unsignedBigInteger('election_id')->index();
                $table->unsignedBigInteger('person_id')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('member_role', 32);
                $table->boolean('ex_officio')->default(false);
                $table->string('status', 20)->default('active');
                $table->dateTime('appointed_at');
                $table->dateTime('recused_at')->nullable();
                $table->string('recusal_scope', 80)->nullable();
                $table->string('appointment_reference', 160);
                $table->timestamps();
            });
        }

        $this->electionId = (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'code' => 'SECURITY-TEST-' . $this->tenant->id,
            'title_en' => 'Committee Security Test',
            'election_scope' => 'board',
            'election_type' => 'board',
            'status' => 'authorized',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->authorityEvidenceId = (int) DB::table('governance_election_authority_evidence')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'election_id' => $this->electionId,
            'instrument_type' => 'general_assembly_resolution',
            'instrument_reference' => 'GA-SECURITY-TEST-' . $this->electionId,
            'instrument_date' => null,
            'document_id' => 1,
            'storage_reference' => 'test-fixture:authority-document',
            'content_sha256' => str_repeat('a', 64),
            'status' => 'verified',
            'recorded_by' => $this->administrator->id,
            'reviewed_by' => $this->committeeMember->id,
            'reviewed_at' => now(),
            'review_reason' => 'Security fixture evidence was reviewed.',
            'verified_by' => $this->candidate->user_id,
            'verified_at' => now(),
            'verification_reason' => 'Security fixture evidence was verified.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('governance_elections')->where('id', $this->electionId)->update([
            'authority_evidence_id' => $this->authorityEvidenceId,
            'authority_verified_by' => $this->candidate->user_id,
            'authority_verified_at' => now(),
            'authority_verification_reason' => 'Verified security-test authority fixture.',
        ]);
    }

    private function grantPermission(User $user, string $slug): void
    {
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
            ]
        );
        $user->permissions()->attach($permission->id, ['assigned_at' => now()]);
    }

    private function makeUser(string $email): User
    {
        $user = User::query()->create([
            'first_name_en' => 'Election',
            'father_name_en' => 'Security',
            'email' => $email,
            'password' => bcrypt('not-used-in-test'),
            'locale' => 'am',
            'is_active' => true,
            'default_tenant_id' => $this->tenant->id,
        ]);
        $user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        return $user;
    }

    private function makePerson(User $user): Person
    {
        $person = new Person([
            'first_name_en' => 'Election',
            'father_name_en' => 'Security',
        ]);
        $person->user_id = $user->id;
        $person->status = 'active';
        $person->save();

        PersonTenantAccess::query()->create([
            'person_id' => $person->id,
            'tenant_id' => $this->tenant->id,
            'created_by' => $user->id,
            'status' => 'active',
        ]);

        return $person;
    }

    public function test_candidate_scoped_recusal_only_blocks_the_affected_candidate(): void
    {
        DB::table('governance_election_committee_members')->insert([
            'tenant_id' => $this->tenant->id,
            'election_id' => $this->electionId,
            'person_id' => $this->committeePerson->id,
            'user_id' => $this->committeeMember->id,
            'member_role' => 'committee_member',
            'ex_officio' => false,
            'status' => 'active',
            'appointed_at' => now(),
            'recused_at' => null,
            'recusal_scope' => null,
            'appointment_reference' => 'GA-RESOLUTION-TEST-004',
            'appointment_evidence_id' => $this->authorityEvidenceId,
            'appointed_by' => $this->administrator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('governance_election_committee_members')
            ->where('tenant_id', $this->tenant->id)
            ->where('election_id', $this->electionId)
            ->where('user_id', $this->committeeMember->id)
            ->update([
                'recused_at' => now(),
                'recusal_scope' => 'candidate:' . $this->candidate->id,
            ]);

        $security = app(GovernanceElectionCommitteeSecurityService::class);
        $unaffectedCandidate = $this->makePerson($this->makeUser('unaffected-candidate@example.test'));

        $security->assertMayDecide(
            (int) $this->tenant->id,
            $this->electionId,
            (int) $unaffectedCandidate->id,
            $this->committeeMember,
        );

        $this->expectException(AuthorizationException::class);
        $security->assertMayDecide(
            (int) $this->tenant->id,
            $this->electionId,
            (int) $this->candidate->id,
            $this->committeeMember,
        );
    }


    public function test_malformed_candidate_recusal_scope_fails_closed(): void
    {
        DB::table('governance_election_committee_members')->insert([
            'tenant_id' => $this->tenant->id,
            'election_id' => $this->electionId,
            'person_id' => $this->committeePerson->id,
            'user_id' => $this->committeeMember->id,
            'member_role' => 'committee_member',
            'ex_officio' => false,
            'status' => 'active',
            'appointed_at' => now(),
            'recused_at' => now(),
            'recusal_scope' => 'candidate:not-a-person-id',
            'appointment_reference' => 'GA-RESOLUTION-TEST-005',
            'appointment_evidence_id' => $this->authorityEvidenceId,
            'appointed_by' => $this->administrator->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(AuthorizationException::class);
        app(GovernanceElectionCommitteeSecurityService::class)->assertMayDecide(
            (int) $this->tenant->id,
            $this->electionId,
            (int) $this->candidate->id,
            $this->committeeMember,
        );
    }

}
