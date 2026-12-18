<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionAuthorityService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCandidateCaseService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCandidateService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionFinalCandidateListApprovalService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionLifecycleService;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\People\Models\PersonTenantAccess;
use MaaleArna\Arna\Core\Files\Models\File;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class GovernanceElectionFinalCandidateListApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $manager;
    private int $electionId;
    private string $ruleDigest;
    private int $authorityEvidenceId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->tenant = Tenant::query()->create([
            'name_am' => 'የቅጽ 04 ሙከራ',
            'name_en' => 'Form 04 Test',
            'slug' => 'form04-' . uniqid(),
            'domain' => 'form04-' . uniqid() . '.example.test',
            'is_active' => true,
        ]);
        app(TenantContextService::class)->setTenantById((int) $this->tenant->id);
        $this->manager = $this->makeUser('form04-manager');
        foreach (['governance.election.manage', 'governance.election.authorize', 'governance.election.view',
            'governance.election.authority.review', 'governance.election.authority.verify', 'file.view', 'file.download'] as $permission) {
            $this->grant($this->manager, $permission);
        }
        Auth::login($this->manager);

        $election = app(GovernanceElectionLifecycleService::class)->create((int) $this->tenant->id, $this->manager, [
            'code' => 'FORM04-' . $this->tenant->id,
            'election_scope' => 'board',
            'election_type' => 'board',
            'title_en' => 'Form 04 Approval Election',
        ]);
        $authorityBytes = "%PDF-1.4\nForm 04 authority evidence\n";
        $authorityFile = $this->makePublishedFile($this->manager, $authorityBytes);
        $ruleBytes = "%PDF-1.4\nForm 04 nomination rules\n";
        $this->ruleDigest = hash('sha256', $ruleBytes);
        $ruleFile = $this->makePublishedFile($this->manager, $ruleBytes);
        $this->authorityEvidenceId = $this->verifyAuthorityEvidence((int) $election->id, $authorityFile);
        app(GovernanceElectionLifecycleService::class)->transition(
            (int) $this->tenant->id, (int) $election->id, $this->manager,
            'authorize', 1, 'Authority and rules verified', [$this->evidenceReference()],
            [
                'authority_reference' => 'GA-RESOLUTION-FORM04',
                'authority_document_id' => (int) $authorityFile->id,
                'authority_evidence_id' => $this->authorityEvidenceId,
                'authority_evidence_digest' => hash('sha256', $authorityBytes),
                'authority_version' => '1.0',
                'rule_set_version' => 'NOM-1.0',
                'rule_set_digest' => $this->ruleDigest,
                'rule_set_document_id' => (int) $ruleFile->id,
            ],
        );
        $this->electionId = (int) $election->id;
        $candidateService = app(GovernanceElectionCandidateService::class);
        $candidateService->configureNominationWindow(
            (int) $this->tenant->id, $this->electionId, $this->manager,
            now()->subMinute()->toIso8601String(), now()->addDay()->toIso8601String(),
            'NOM-1.0', $this->ruleDigest, 'GA-RESOLUTION-FORM04',
        );
        $candidateService->openNominationWindow((int) $this->tenant->id, $this->electionId, $this->manager, 1);
    }

    public function test_authenticated_unconflicted_committee_member_can_record_an_immutable_server_validated_form04_decision(): void
    {
        $nominator = $this->makeUser('form04-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $shareholderId = $this->makeShareholder($nominator, $nominatorPerson);
        $candidate = $this->makePerson($this->makeUser('form04-candidate'));

        $candidateService = app(GovernanceElectionCandidateService::class);
        $nominationForm = $this->makePublishedFile($this->manager, "%PDF-1.4\nCompleted signed nomination form 04\n");
        $submission = $candidateService->submitNomination(
            (int) $this->tenant->id, $this->electionId, $this->manager,
            (int) $candidate->id, 'form04-nomination-001', 'Candidate nomination statement.', $shareholderId,
            [
                'physical_form_file_id' => (int) $nominationForm->id,
                'candidate_signature' => 'Candidate signed Form 04',
                'candidate_signed_date' => now()->toDateString(),
                'nominator_signature' => 'Nominator signed Form 04',
                'nominator_signed_date' => now()->toDateString(),
            ],
        );

        $excludedCandidate = $this->makePerson($this->makeUser('form04-not-yet-eligible'));
        $excludedNominationForm = $this->makePublishedFile($this->manager, "%PDF-1.4\nSecond completed signed nomination form 04\n");
        $excludedSubmission = $candidateService->submitNomination(
            (int) $this->tenant->id, $this->electionId, $this->manager,
            (int) $excludedCandidate->id, 'form04-nomination-002', 'Candidate awaiting consent and review.', $shareholderId,
            [
                'physical_form_file_id' => (int) $excludedNominationForm->id,
                'candidate_signature' => 'Candidate signed Form 04',
                'candidate_signed_date' => now()->toDateString(),
                'nominator_signature' => 'Nominator signed Form 04',
                'nominator_signed_date' => now()->toDateString(),
            ],
        );
        $candidateAccount = User::query()->findOrFail((int) $candidate->user_id);
        $candidateService->recordConsent((int) $this->tenant->id, $this->electionId, (int) $submission->candidate_id, $candidateAccount, 'direct');

        $qualification = $this->makePublishedFile($this->manager, "%PDF-1.4\nQualification evidence\n");
        $evidence = $candidateService->attachEvidence(
            (int) $this->tenant->id, $this->electionId, (int) $submission->candidate_id,
            $this->manager, (int) $qualification->id, 'qualification',
        );
        $candidateId = (int) $submission->candidate_id;
        $candidateVersion = (int) DB::table('governance_election_candidates')->where('id', $candidateId)->value('version');

        $committee = $this->makeUser('form04-committee');
        $committeePerson = $this->makePerson($committee);
        $this->grant($committee, 'governance.election.committee.decide');
        $this->appointCommitteeMember($committee, $committeePerson);

        // A nominator who also holds a committee seat must be rejected from Form 04.
        $this->grant($nominator, 'governance.election.committee.decide');
        $this->appointCommitteeMember($nominator, $nominatorPerson);

        $candidateService->decideEligibility(
            (int) $this->tenant->id, $this->electionId, $candidateId,
            $committee, $candidateVersion, 'eligible',
            'Candidate evidence was checked against the approved rules.', [(int) $evidence->id],
        );

        $candidateService->closeNominationWindow(
            (int) $this->tenant->id, $this->electionId, $this->manager, 2,
            'Nomination intake closed at the authorized deadline.',
        );
        $caseService = app(GovernanceElectionCandidateCaseService::class);
        foreach (['objection', 'appeal'] as $type) {
            $window = $caseService->configureWindow(
                (int) $this->tenant->id, $this->electionId, $type, $this->manager,
                now()->subMinute()->toIso8601String(), now()->addDay()->toIso8601String(),
                'NOM-1.0', $this->ruleDigest, 'GA-RESOLUTION-FORM04',
            );
            $opened = $caseService->transitionWindow(
                (int) $this->tenant->id, $this->electionId, $type, $this->manager,
                (int) $window->version, 'open',
            );
            $caseService->transitionWindow(
                (int) $this->tenant->id, $this->electionId, $type, $this->manager,
                (int) $opened->version, 'close', 'The statutory filing period has concluded.',
            );
        }

        $payload = [
            'expected_version' => 0,
            'decision' => 'approved',
            'meeting_date' => now()->toDateString(),
            'minutes_reference' => 'MIN-FORM04-001',
            'resolution_number' => 'RES-FORM04-001',
            'authority_reference' => 'GA-RESOLUTION-FORM04',
            'nomination_closure_reference' => 'NOM-CLOSE-001',
            'eligibility_reference' => 'FORM03-REGISTER-001',
            'cases_reference' => 'CASE-CLOSURE-001',
            'candidate_ids' => [$candidateId],
            'attestations' => [
                'eligibility_verified' => true,
                'cases_resolved' => true,
                'recusals_checked' => true,
                'authority_verified' => true,
            ],
            'rationale' => 'The complete eligible candidate register and closed case periods were verified.',
        ];

        try {
            app(GovernanceElectionFinalCandidateListApprovalService::class)->record(
                (int) $this->tenant->id, $this->electionId, $nominator,
                $payload['expected_version'], $payload['decision'], $payload['meeting_date'],
                $payload['minutes_reference'], $payload['resolution_number'], $payload['authority_reference'],
                $payload['nomination_closure_reference'], $payload['eligibility_reference'], $payload['cases_reference'],
                $payload['candidate_ids'], $payload['attestations'], $payload['rationale'],
            );
            $this->fail('A nominator must not approve a final list containing their nominee.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame(0, DB::table('governance_election_final_candidate_list_approvals')->count());
        }

        $response = $this->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->actingAs($committee, 'sanctum')
            ->postJson('/api/governance/elections/' . $this->electionId . '/final-candidate-list-approval', $payload);
        $response->assertCreated()->assertJsonPath('success', true)->assertJsonPath('data.decision', 'approved')
            ->assertJsonPath('data.version', 1)->assertJsonPath('data.recorded_by_user_id', (int) $committee->id)
            ->assertJsonPath('data.candidate_snapshot.excluded_candidates.0.candidate_id', (int) $excludedSubmission->candidate_id);

        $this->assertSame(1, DB::table('governance_election_final_candidate_list_approvals')->count());
        $this->assertSame(1, DB::table('governance_election_committee_security_events')
            ->where('tenant_id', $this->tenant->id)->where('election_id', $this->electionId)
            ->where('event_type', 'final_candidate_list.decision.recorded')->count());

        $read = $this->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->actingAs($committee, 'sanctum')
            ->getJson('/api/governance/elections/' . $this->electionId . '/final-candidate-list-approval');
        $read->assertOk()->assertJsonPath('data.latest_version', 1)->assertJsonPath('data.approval.decision', 'approved')
            ->assertJsonPath('data.excluded_candidates.0.candidate_id', (int) $excludedSubmission->candidate_id);

        $chain = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCommitteeSecurityService::class)
            ->verifySecurityEventChain((int) $this->tenant->id, $this->electionId);
        $this->assertTrue($chain['valid']);
        $this->assertSame(1, $chain['verified_events']);

        try {
            app(GovernanceElectionFinalCandidateListApprovalService::class)->record(
                (int) $this->tenant->id, $this->electionId, $committee,
                1, $payload['decision'], $payload['meeting_date'], $payload['minutes_reference'],
                $payload['resolution_number'], $payload['authority_reference'], $payload['nomination_closure_reference'],
                $payload['eligibility_reference'], $payload['cases_reference'], $payload['candidate_ids'],
                $payload['attestations'], $payload['rationale'],
            );
            $this->fail('An approved final candidate list must be immutable.');
        } catch (ConflictHttpException) {
            $this->assertSame(1, DB::table('governance_election_final_candidate_list_approvals')->count());
        }
    }

    private function appointCommitteeMember(User $user, Person $person): void
    {
        DB::table('governance_election_committee_members')->insert([
            'tenant_id' => $this->tenant->id, 'election_id' => $this->electionId,
            'person_id' => $person->id, 'user_id' => $user->id,
            'member_role' => 'committee_member', 'ex_officio' => false, 'status' => 'active',
            'appointed_at' => now(), 'appointed_by' => $this->manager->id,
            'recused_at' => null, 'recusal_scope' => null,
            'appointment_reference' => 'GA-RESOLUTION-FORM04',
            'appointment_evidence_id' => $this->authorityEvidenceId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function verifyAuthorityEvidence(int $electionId, File $document): int
    {
        $recorder = $this->makeUser('form04-authority-recorder');
        foreach (['governance.election.manage', 'file.view', 'file.download'] as $permission) $this->grant($recorder, $permission);
        $service = app(GovernanceElectionAuthorityService::class);
        $evidence = $service->recordAuthorityEvidence((int) $this->tenant->id, $electionId, 'general_assembly_resolution', 'GA-RESOLUTION-FORM04', null, (int) $document->id, $recorder);
        $service->reviewAuthorityEvidence((int) $this->tenant->id, $electionId, (int) $evidence->id, 'reviewed', 'Authority evidence reviewed.', $this->manager);
        $service->verifyAuthority((int) $this->tenant->id, $electionId, (int) $evidence->id, 'Verified authority for Form 04 test.', $this->manager);
        return (int) $evidence->id;
    }

    private function makePublishedFile(User $actor, string $bytes): File
    {
        $path = 'tenant_' . $this->tenant->id . '/form04-' . uniqid() . '.pdf';
        Storage::disk('local')->put($path, $bytes);
        return File::query()->create([
            'user_id' => $actor->id, 'tenant_id' => $this->tenant->id,
            'original_name' => 'form04-evidence.pdf', 'name' => basename($path),
            'mime_type' => 'application/pdf', 'extension' => 'pdf', 'size' => strlen($bytes),
            'path' => $path, 'disk' => 'local', 'version' => 1, 'status' => 'published', 'is_public' => false,
        ]);
    }

    private function evidenceReference(): string
    {
        $bytes = "%PDF-1.4\nForm 04 transition evidence\n";
        $file = $this->makePublishedFile($this->manager, $bytes);
        return 'file:' . $file->id . ':' . hash('sha256', $bytes);
    }

    private function makeUser(string $suffix): User
    {
        $user = User::query()->create([
            'first_name_en' => 'Form04', 'father_name_en' => 'Test',
            'email' => $suffix . '-' . uniqid() . '@example.test',
            'password' => bcrypt('not-used-in-test'), 'locale' => 'am',
            'is_active' => true, 'default_tenant_id' => $this->tenant->id,
        ]);
        $user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        return $user;
    }

    private function makePerson(User $user): Person
    {
        $person = new Person(['first_name_en' => 'Form04', 'father_name_en' => 'Test']);
        $person->user_id = $user->id;
        $person->status = 'active';
        $person->save();
        PersonTenantAccess::query()->create([
            'person_id' => $person->id, 'tenant_id' => $this->tenant->id,
            'created_by' => $user->id, 'status' => 'active',
        ]);
        return $person;
    }

    private function makeShareholder(User $user, Person $person): int
    {
        return (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $this->tenant->id, 'shareholder_type' => 'individual',
            'user_id' => $user->id, 'representative_user_id' => null, 'person_id' => $person->id,
            'is_active' => true, 'deleted_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function grant(User $user, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(['slug' => $slug], [
            'name_am' => $slug, 'name_en' => $slug, 'description_am' => $slug, 'description_en' => $slug,
            'category' => 'governance', 'scope' => 'tenant', 'tenant_id' => null,
            'application_id' => null, 'is_active' => true, 'is_system' => true,
        ]);
        $user->permissions()->attach($permission->id, ['assigned_at' => now()]);
    }
}
