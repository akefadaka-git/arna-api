<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Database\QueryException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCandidateService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCommitteeSecurityContract;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCommitteeSecurityService;
use RuntimeException;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionAuthorityService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionLifecycleService;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\People\Models\PersonTenantAccess;
use MaaleArna\Arna\Core\Files\Models\File;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class GovernanceElectionCandidateIntakeTest extends TestCase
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
            'name_am' => 'የእጩ ምርጫ ሙከራ',
            'name_en' => 'Candidate Intake Test',
            'slug' => 'candidate-intake-' . uniqid(),
            'domain' => 'candidate-intake-' . uniqid() . '.example.test',
            'is_active' => true,
        ]);
        app(TenantContextService::class)->setTenantById((int) $this->tenant->id);
        $this->manager = $this->makeUser('candidate-manager');
        $this->grant($this->manager, 'governance.election.manage');
        $this->grant($this->manager, 'governance.election.authorize');
        $this->grant($this->manager, 'governance.election.view');
        $this->grant($this->manager, 'governance.election.candidate.evidence.attach');
        $this->grant($this->manager, 'governance.election.authority.review');
        $this->grant($this->manager, 'governance.election.authority.verify');
        $this->grant($this->manager, 'file.view');
        $this->grant($this->manager, 'file.download');
        Auth::login($this->manager);

        $election = app(GovernanceElectionLifecycleService::class)->create((int) $this->tenant->id, $this->manager, [
            'code' => 'CANDIDATE-' . $this->tenant->id,
            'election_scope' => 'board',
            'election_type' => 'board',
            'title_en' => 'Candidate Intake Election',
        ]);
        $authorityBytes = "%PDF-1.4\nCandidate intake authority evidence\n";
        $authorityFile = $this->makePublishedAuthorityFile($this->tenant, $this->manager, $authorityBytes);
        $ruleBytes = "%PDF-1.4\nCandidate intake nomination rules\n";
        $this->ruleDigest = hash('sha256', $ruleBytes);
        $ruleFile = $this->makePublishedAuthorityFile($this->tenant, $this->manager, $ruleBytes);
        $this->authorityEvidenceId = $this->verifyAuthorityEvidence(
            $this->tenant, $this->manager, (int) $election->id, $authorityFile, 'GA-RESOLUTION-CANDIDATE'
        );
        app(GovernanceElectionLifecycleService::class)->transition(
            (int) $this->tenant->id,
            (int) $election->id,
            $this->manager,
            'authorize',
            1,
            'Authority and nomination rules verified',
            [$this->makeEvidenceReference($this->tenant, $this->manager)],
            [
                'authority_reference' => 'GA-RESOLUTION-CANDIDATE',
                'authority_document_id' => (int) $authorityFile->id,
                'authority_evidence_id' => $this->authorityEvidenceId,
                'authority_evidence_digest' => hash('sha256', $authorityBytes),
                'authority_version' => '1.0',
                'rule_set_version' => 'NOM-1.0',
                'rule_set_digest' => hash('sha256', $ruleBytes),
                'rule_set_document_id' => (int) $ruleFile->id,
            ],
        );
        $this->electionId = (int) $election->id;

        // Mirrors the recorded GA decision without inventing a resolution number,
        // individual signatory ID, time-of-day, or expiry date.
        $authoritySnapshot = json_decode((string) DB::table('governance_elections')
            ->where('tenant_id', $this->tenant->id)->where('id', $this->electionId)
            ->value('authority_snapshot'), true, 512, JSON_THROW_ON_ERROR);
        $authoritySnapshot['rule_set']['legal_approval'] = [
            'approval_status' => 'authenticated',
            'approval_basis' => 'project_owner_confirmation',
            'approving_authority' => 'General Assembly (GA)',
            'approval_reference' => null,
            'approved_by' => null,
            'approved_at' => '2026-12-11',
            'effective_from' => '2026-12-11',
            'effective_until' => null,
        ];
        DB::table('governance_elections')->where('tenant_id', $this->tenant->id)
            ->where('id', $this->electionId)->update([
                'authority_snapshot' => json_encode($authoritySnapshot, JSON_THROW_ON_ERROR),
            ]);
        $service = app(GovernanceElectionCandidateService::class);
        $service->configureNominationWindow(
            (int) $this->tenant->id, $this->electionId, $this->manager,
            now()->subMinute()->toIso8601String(),
            now()->addDay()->toIso8601String(),
            'NOM-1.0',
            $this->ruleDigest,
            'GA-RESOLUTION-CANDIDATE',
        );
        $service->openNominationWindow((int) $this->tenant->id, $this->electionId, $this->manager, 1);
    }

    public function test_authorized_viewer_can_reload_the_persisted_nomination_window(): void
    {
        $window = app(GovernanceElectionCandidateService::class)->getNominationWindow(
            (int) $this->tenant->id,
            $this->electionId,
            $this->manager,
        );

        $this->assertNotNull($window);
        $this->assertSame('open', $window->status);
        $this->assertSame(2, (int) $window->version);
        $this->assertSame('NOM-1.0', $window->rule_set_version);
        $this->assertSame($this->ruleDigest, $window->rule_set_digest);
        $this->assertSame('GA-RESOLUTION-CANDIDATE', $window->authority_reference);
    }

    public function test_authenticated_api_viewer_can_reload_nomination_window_over_http(): void
    {
        $response = $this->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->actingAs($this->manager, 'sanctum')
            ->getJson('/api/governance/elections/' . $this->electionId . '/nomination-window');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.rule_set_version', 'NOM-1.0')
            ->assertJsonPath('data.rule_set_digest', $this->ruleDigest)
            ->assertJsonPath('data.authority_reference', 'GA-RESOLUTION-CANDIDATE');
    }

    public function test_active_shareholder_can_nominate_a_non_shareholder_person_and_idempotency_is_immutable(): void
    {
        $nominator = $this->makeUser('nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $shareholderId = $this->makeShareholder($nominator, $nominatorPerson, 'individual');

        $candidateAccount = $this->makeUser('candidate');
        $candidatePerson = $this->makePerson($candidateAccount);

        Auth::login($nominator);
        $service = app(GovernanceElectionCandidateService::class);
        $first = $service->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $candidatePerson->id, 'nomination-request-001', 'I nominate this candidate.',
        );
        $repeat = $service->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $candidatePerson->id, 'nomination-request-001', 'I nominate this candidate.',
        );

        $this->assertSame((int) $first->id, (int) $repeat->id);
        $this->assertSame($shareholderId, (int) $first->nominated_by_shareholder_id);
        $this->assertSame(0, (int) $first->self_nomination);
        $receipt = DB::table('governance_election_nomination_submissions')->where('id', $first->id)->first();
        $this->assertSame('electronic', $receipt->submission_channel);
        $this->assertStringStartsWith('NOMINATION-RECEIPT-', $receipt->source_reference);
        $this->assertSame(1, DB::table('governance_election_nomination_submissions')
            ->where('source_reference', $receipt->source_reference)->count());
        $this->assertSame(1, DB::table('governance_election_nomination_submissions')
            ->where('candidate_id', $first->candidate_id)->count());
        $this->assertSame('intake_pending', DB::table('governance_election_candidates')
            ->where('id', $first->candidate_id)->value('status'));
        $this->assertSame('pending_receipt', $receipt->committee_status);
        $this->assertNull($receipt->committee_received_at);
        $this->assertNull($receipt->committee_received_by_user_id);

        try {
            $service->submitNomination(
                (int) $this->tenant->id, $this->electionId, $nominator,
                (int) $candidatePerson->id, 'nomination-request-001', 'Changed statement.',
            );
            $this->fail('An idempotency key must not be reused for a different payload.');
        } catch (ConflictHttpException) {
            $this->assertSame(1, DB::table('governance_election_nomination_submissions')
                ->where('candidate_id', $first->candidate_id)->count());
        }
    }

    public function test_nomination_route_requires_the_specific_candidate_nominate_permission(): void
    {
        $nominator = $this->makeUser('route-permission-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $candidatePerson = $this->makePerson($this->makeUser('route-permission-candidate'));
        $payload = [
            'candidate_person_id' => (int) $candidatePerson->id,
            'idempotency_key' => 'route-permission-nomination-001',
            'statement' => 'Candidate nomination route permission test.',
        ];

        $this->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->actingAs($nominator, 'sanctum')
            ->postJson('/api/governance/elections/' . $this->electionId . '/nominations', $payload)
            ->assertForbidden();

        $this->grant($nominator, 'governance.election.candidate.nominate');
        $this->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->actingAs($nominator, 'sanctum')
            ->postJson('/api/governance/elections/' . $this->electionId . '/nominations', $payload)
            ->assertCreated();
    }

    public function test_candidate_portal_route_requires_candidate_self_service_permission(): void
    {
        $candidateAccount = $this->makeUser('route-self-service-candidate');
        $candidatePerson = $this->makePerson($candidateAccount);

        $this->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->actingAs($candidateAccount, 'sanctum')
            ->getJson('/api/governance/elections/my/candidacies')
            ->assertForbidden();

        $this->grant($candidateAccount, 'governance.election.candidate.self-service');
        $this->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->actingAs($candidateAccount, 'sanctum')
            ->getJson('/api/governance/elections/my/candidacies')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.person_id', (int) $candidatePerson->id)
            ->assertJsonPath('data.0.election.id', $this->electionId)
            ->assertJsonPath('data.0.candidacy', null)
            ->assertJsonPath('data.0.can_self_nominate', false);
    }

    public function test_candidate_can_self_nominate_and_record_direct_consent_and_declarations_over_http(): void
    {
        $candidateAccount = $this->makeUser('portal-self-service-candidate');
        $candidatePerson = $this->makePerson($candidateAccount);
        $this->makeShareholder($candidateAccount, $candidatePerson, 'individual');
        $this->grant($candidateAccount, 'governance.election.candidate.nominate');
        $this->grant($candidateAccount, 'governance.election.candidate.self-service');
        $tenantHeader = ['X-Tenant-ID' => (string) $this->tenant->id];

        $nomination = $this->withHeaders($tenantHeader)
            ->actingAs($candidateAccount, 'sanctum')
            ->postJson('/api/governance/elections/' . $this->electionId . '/nominations', [
                'candidate_person_id' => (int) $candidatePerson->id,
                'idempotency_key' => 'portal-self-service-http-001',
                'statement' => 'I submit my own candidacy.',
            ]);

        $nomination->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.self_nomination', true);
        $candidateId = (int) $nomination->json('data.candidate_id');

        $this->withHeaders($tenantHeader)
            ->actingAs($candidateAccount, 'sanctum')
            ->postJson('/api/governance/elections/' . $this->electionId . '/candidates/' . $candidateId . '/consent', [
                'method' => 'direct',
            ])
            ->assertOk()
            ->assertJsonPath('data.consent_status', 'accepted');

        $this->withHeaders($tenantHeader)
            ->actingAs($candidateAccount, 'sanctum')
            ->postJson('/api/governance/elections/' . $this->electionId . '/candidates/' . $candidateId . '/declarations', [
                'method' => 'direct',
                'declarations' => ['conflict_of_interest' => 'None declared', 'qualification' => 'Candidate declaration test'],
            ])
            ->assertOk()
            ->assertJsonPath('data.declarations.conflict_of_interest', 'None declared');

        $this->withHeaders($tenantHeader)
            ->actingAs($candidateAccount, 'sanctum')
            ->getJson('/api/governance/elections/my/candidacies')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.person_id', (int) $candidatePerson->id)
            ->assertJsonPath('data.0.candidacy.id', $candidateId)
            ->assertJsonPath('data.0.candidacy.consent_status', 'accepted')
            ->assertJsonPath('data.0.candidacy.declarations.qualification', 'Candidate declaration test');
    }

    public function test_candidate_portal_lists_only_the_authenticated_persons_own_candidacy(): void
    {
        $nominator = $this->makeUser('portal-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $this->makeShareholder($nominator, $nominatorPerson, 'individual');

        $candidateAccount = $this->makeUser('portal-candidate');
        $candidatePerson = $this->makePerson($candidateAccount);
        $otherCandidatePerson = $this->makePerson($this->makeUser('portal-other-candidate'));
        $this->grant($candidateAccount, 'governance.election.candidate.self-service');

        Auth::login($nominator);
        $service = app(GovernanceElectionCandidateService::class);
        $ownSubmission = $service->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $candidatePerson->id, 'portal-own-candidacy-001', 'Own candidacy portal test.',
        );
        $service->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $otherCandidatePerson->id, 'portal-other-candidacy-001', 'Another candidate must remain private.',
        );

        $response = $this->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->actingAs($candidateAccount, 'sanctum')
            ->getJson('/api/governance/elections/my/candidacies');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.person_id', (int) $candidatePerson->id)
            ->assertJsonPath('data.0.election.id', $this->electionId)
            ->assertJsonPath('data.0.candidacy.id', (int) $ownSubmission->candidate_id)
            ->assertJsonPath('data.0.candidacy.person_id', (int) $candidatePerson->id)
            ->assertJsonPath('data.0.can_self_nominate', false)
            ->assertJsonMissing(['person_id' => (int) $otherCandidatePerson->id]);

        $unrelated = $this->makeUser('portal-unrelated');
        $this->grant($unrelated, 'governance.election.candidate.self-service');
        $emptyResponse = $this->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->actingAs($unrelated, 'sanctum')
            ->getJson('/api/governance/elections/my/candidacies');
        $emptyResponse->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_mysql_unique_indexes_reject_duplicate_nomination_receipts(): void
    {
        $nominator = $this->makeUser('unique-index-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $candidatePerson = $this->makePerson($this->makeUser('unique-index-candidate'));

        Auth::login($nominator);
        $submission = app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $candidatePerson->id, 'unique-index-nomination-001', 'Unique receipt test.',
        );
        $receipt = (array) DB::table('governance_election_nomination_submissions')
            ->where('id', $submission->id)->first();
        unset($receipt['id']);

        try {
            DB::table('governance_election_nomination_submissions')->insert($receipt);
            $this->fail('MySQL unique constraints must reject a duplicate nomination receipt.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('governance_election_nomination_submissions')
                ->where('tenant_id', $this->tenant->id)->where('election_id', $this->electionId)->count());
        }
    }

    public function test_candidate_declarations_are_snapshotted_and_versioned(): void
    {
        $nominator = $this->makeUser('declaration-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $candidateAccount = $this->makeUser('declaration-candidate');
        $candidatePerson = $this->makePerson($candidateAccount);

        Auth::login($nominator);
        $submission = app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $candidatePerson->id, 'declaration-nomination-001', 'Candidate nomination.',
        );

        Auth::login($candidateAccount);
        $service = app(GovernanceElectionCandidateService::class);
        $first = $service->recordDeclarations(
            (int) $this->tenant->id, $this->electionId, (int) $submission->candidate_id,
            $candidateAccount, ['qualification' => 'Declared professional qualification', 'conflicts' => []], 'direct',
        );
        $second = $service->recordDeclarations(
            (int) $this->tenant->id, $this->electionId, (int) $submission->candidate_id,
            $candidateAccount, ['qualification' => 'Updated qualification declaration', 'conflicts' => []], 'direct',
        );

        $this->assertSame('Updated qualification declaration', $second->declarations['qualification']);
        $this->assertSame(3, (int) $second->version);
        $events = DB::table('governance_election_candidate_declaration_events')
            ->where('candidate_id', $submission->candidate_id)->orderBy('sequence')->get();
        $this->assertCount(2, $events);
        $this->assertSame(1, (int) $events[0]->sequence);
        $this->assertSame(2, (int) $events[1]->sequence);
        $this->assertSame($candidateAccount->id, (int) $events[1]->actor_user_id);
        $this->assertNotSame($events[0]->declaration_digest, $events[1]->declaration_digest);
        $this->assertSame('Updated qualification declaration', json_decode($events[1]->declarations, true)['qualification']);
    }

    public function test_nominator_must_resolve_to_its_own_canonical_person_and_active_tenant_access(): void
    {
        $nominator = $this->makeUser('identity-bound-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $shareholderId = $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $candidatePerson = $this->makePerson($this->makeUser('identity-bound-candidate'));
        $otherPerson = $this->makePerson($this->makeUser('identity-bound-other'));

        DB::table('shareholders')->where('id', $shareholderId)
            ->update(['person_id' => $otherPerson->id]);
        Auth::login($nominator);

        $this->expectException(AuthorizationException::class);
        app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $candidatePerson->id, 'identity-bound-nomination-001', 'Invalid identity binding.',
        );
    }

    public function test_direct_self_nomination_is_derived_from_canonical_person_and_direct_account(): void
    {
        $candidateAccount = $this->makeUser('self-candidate');
        $candidatePerson = $this->makePerson($candidateAccount);
        $this->makeShareholder($candidateAccount, $candidatePerson, 'individual');

        Auth::login($candidateAccount);
        $submission = app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $candidateAccount,
            (int) $candidatePerson->id, 'self-nomination-001', 'I submit my own candidacy.',
        );

        $this->assertSame(1, (int) $submission->self_nomination);
    }

    public function test_nomination_correction_and_withdrawal_are_append_only(): void
    {
        $nominator = $this->makeUser('correction-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $candidateAccount = $this->makeUser('correction-candidate');
        $candidatePerson = $this->makePerson($candidateAccount);
        Auth::login($nominator);
        $service = app(GovernanceElectionCandidateService::class);
        $submission = $service->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $candidatePerson->id, 'correction-nomination-001', 'Original nomination statement.',
        );

        $service->correctNomination(
            (int) $this->tenant->id, $this->electionId, (int) $submission->id,
            $nominator, 'Corrected nomination statement.', 'Correcting a factual detail.',
        );
        $this->assertSame('Original nomination statement.', DB::table('governance_election_nomination_submissions')
            ->where('id', $submission->id)->value('statement'));
        $correction = DB::table('governance_election_nomination_events')
            ->where('nomination_submission_id', $submission->id)->where('event_type', 'corrected')->first();
        $this->assertNotNull($correction);
        $this->assertSame('Corrected nomination statement.', json_decode($correction->payload, true)['statement']);

        Auth::login($candidateAccount);
        $service->recordConsent(
            (int) $this->tenant->id, $this->electionId, (int) $submission->candidate_id,
            $candidateAccount, 'direct',
        );
        Auth::login($nominator);
        $service->withdrawNomination(
            (int) $this->tenant->id, $this->electionId, (int) $submission->id,
            $nominator, 'Nominator withdraws this submission.',
        );
        $this->assertSame('submitted', DB::table('governance_election_nomination_submissions')
            ->where('id', $submission->id)->value('status'));
        $this->assertSame(3, DB::table('governance_election_nomination_events')
            ->where('nomination_submission_id', $submission->id)->count());
        $this->assertSame('accepted', DB::table('governance_election_candidates')
            ->where('id', $submission->candidate_id)->value('consent_status'));
        $this->assertSame('eligibility_pending', DB::table('governance_election_candidates')
            ->where('id', $submission->candidate_id)->value('status'));
    }

    public function test_legal_entity_representative_nomination_authority_is_not_assumed(): void
    {
        $representative = $this->makeUser('legal-entity-representative');
        DB::table('shareholders')->insert([
            'tenant_id' => $this->tenant->id,
            'shareholder_type' => 'company',
            'user_id' => null,
            'representative_user_id' => $representative->id,
            'person_id' => null,
            'is_active' => true,
            'deleted_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $candidate = $this->makePerson($this->makeUser('rep-candidate'));
        $this->expectException(AuthorizationException::class);
        app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $representative,
            (int) $candidate->id, 'legal-rep-nomination-001', 'Representative nomination attempt.',
        );
    }

    public function test_inactive_or_cross_tenant_candidate_person_is_rejected(): void
    {
        $nominator = $this->makeUser('inactive-test-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $this->makeShareholder($nominator, $nominatorPerson, 'individual');

        $candidate = $this->makePerson($this->makeUser('inactive-candidate'));
        DB::table('people')->where('id', $candidate->id)->update(['status' => 'inactive']);
        Auth::login($nominator);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $candidate->id, 'inactive-candidate-001', null,
        );
    }

    public function test_candidate_evidence_is_private_byte_hashed_and_independently_reviewed(): void
    {
        $nominator = $this->makeUser('r2-evidence-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $shareholderId = $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $candidateAccount = $this->makeUser('r2-evidence-candidate');
        $candidatePerson = $this->makePerson($candidateAccount);
        $submission = app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $candidatePerson->id, 'r2-evidence-nomination-001', 'Candidate evidence review test.',
        );
        $candidate = app(GovernanceElectionCandidateService::class)->recordConsent(
            (int) $this->tenant->id, $this->electionId, (int) $submission->candidate_id,
            $candidateAccount, 'direct',
        );

        $bytes = "%PDF-1.4\nCandidate evidence bytes for R2\n";
        $file = $this->makePublishedAuthorityFile($this->tenant, $this->manager, $bytes);
        $service = app(GovernanceElectionCandidateService::class);
        $evidence = $service->attachEvidence(
            (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
            $this->manager, (int) $file->id, 'qualification',
        );
        $stored = DB::table('governance_election_candidate_evidence')->where('id', $evidence->id)->first();
        $this->assertSame(hash('sha256', $bytes), $stored->content_sha256);
        $this->assertSame((int) $this->manager->id, (int) $stored->uploaded_by);
        $this->assertNotNull($stored->uploaded_at);
        $this->assertSame('pending_review', $stored->review_status);
        $this->assertNull($stored->reviewed_by);
        $this->assertSame('eligibility_pending', $candidate->status);
        $this->assertSame(0, DB::table('governance_election_candidate_decisions')->where('candidate_id', $candidate->id)->count());

        $publicFile = $this->makePublishedAuthorityFile($this->tenant, $this->manager, "%PDF-1.4\nPublic evidence must fail\n");
        $publicFile->is_public = true;
        $publicFile->save();
        try {
            $service->attachEvidence(
                (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
                $this->manager, (int) $publicFile->id, 'other',
            );
            $this->fail('Public files must not be accepted as candidate evidence.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame(1, DB::table('governance_election_candidate_evidence')->where('candidate_id', $candidate->id)->count());
        }

        foreach ([$this->manager, $nominator, $candidateAccount] as $blockedReviewer) {
            $this->grant($blockedReviewer, 'governance.election.candidate.evidence.review');
            try {
                $service->reviewEvidence(
                    (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
                    (int) $evidence->id, $blockedReviewer, 'accepted',
                    'Attempt by a non-independent evidence reviewer.',
                );
                $this->fail('Uploader, nominator, and candidate must not review the evidence.');
            } catch (AuthorizationException) {
                $this->assertSame('pending_review', DB::table('governance_election_candidate_evidence')
                    ->where('id', $evidence->id)->value('review_status'));
            }
        }

        $recusedReviewer = $this->makeUser('r2-recused-evidence-reviewer');
        $recusedPerson = $this->makePerson($recusedReviewer);
        $this->grant($recusedReviewer, 'governance.election.candidate.evidence.review');
        $this->grant($recusedReviewer, 'file.view');
        $this->grant($recusedReviewer, 'file.download');
        DB::table('governance_election_committee_members')->insert([
            'tenant_id' => $this->tenant->id,
            'election_id' => $this->electionId,
            'person_id' => $recusedPerson->id,
            'user_id' => $recusedReviewer->id,
            'member_role' => 'committee_member',
            'ex_officio' => false,
            'status' => 'revoked',
            'appointed_at' => now(),
            'appointed_by' => $this->manager->id,
            'recused_at' => now(),
            'recusal_scope' => 'all',
            'appointment_reference' => 'GA-RESOLUTION-RECUSAL',
            'appointment_evidence_id' => $this->authorityEvidenceId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        try {
            $service->reviewEvidence(
                (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
                (int) $evidence->id, $recusedReviewer, 'accepted',
                'A previously recused committee member must remain excluded.',
            );
            $this->fail('A recused reviewer must remain excluded after committee revocation.');
        } catch (AuthorizationException) {
            $this->assertSame('pending_review', DB::table('governance_election_candidate_evidence')
                ->where('id', $evidence->id)->value('review_status'));
        }

        $conflictedReviewer = $this->makeUser('r2-conflicted-evidence-reviewer');
        $conflictedPerson = $this->makePerson($conflictedReviewer);
        $this->grant($conflictedReviewer, 'governance.election.candidate.evidence.review');
        $this->grant($conflictedReviewer, 'file.view');
        $this->grant($conflictedReviewer, 'file.download');
        DB::table('governance_election_committee_conflicts')->insert([
            'tenant_id' => $this->tenant->id,
            'election_id' => $this->electionId,
            'committee_user_id' => $conflictedReviewer->id,
            'committee_person_id' => $conflictedPerson->id,
            'subject_person_id' => $candidatePerson->id,
            'conflict_type' => 'professional',
            'scope' => 'candidate',
            'disclosure' => 'Declared conflict for this candidate evidence review test.',
            'evidence_reference' => null,
            'declared_at' => now(),
            'status' => 'active',
            'withdrawn_by' => null,
            'withdrawn_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        try {
            $service->reviewEvidence(
                (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
                (int) $evidence->id, $conflictedReviewer, 'accepted',
                'An active conflict must prevent evidence review.',
            );
            $this->fail('An actively conflicted reviewer must be excluded.');
        } catch (AuthorizationException) {
            $this->assertSame('pending_review', DB::table('governance_election_candidate_evidence')
                ->where('id', $evidence->id)->value('review_status'));
        }

        $reviewer = $this->makeUser('r2-independent-evidence-reviewer');
        $this->grant($reviewer, 'governance.election.candidate.evidence.review');
        $this->grant($reviewer, 'file.view');
        $this->grant($reviewer, 'file.download');
        Storage::disk('local')->put($file->path, str_repeat('X', strlen($bytes)));
        try {
            $service->reviewEvidence(
                (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
                (int) $evidence->id, $reviewer, 'accepted',
                'Review must detect bytes changed after evidence attachment.',
            );
            $this->fail('Changed evidence bytes must fail integrity verification.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame('pending_review', DB::table('governance_election_candidate_evidence')
                ->where('id', $evidence->id)->value('review_status'));
        }

        Storage::disk('local')->put($file->path, $bytes);
        $candidateEventCount = DB::table('governance_election_candidate_events')
            ->where('candidate_id', $candidate->id)->count();
        $securityEventCount = DB::table('governance_election_committee_security_events')
            ->where('tenant_id', $this->tenant->id)->where('election_id', $this->electionId)->count();
        $reviewAuditCount = DB::table('audit_logs')->where('action', 'governance.election.candidate.evidence.reviewed')
            ->where('resource_id', (string) $evidence->id)->count();

        $auditEnabled = config('arna.features.audit_enabled', true);
        config()->set('arna.features.audit_enabled', false);
        try {
            $service->reviewEvidence(
                (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
                (int) $evidence->id, $reviewer, 'accepted',
                'Central audit failure must roll back evidence review.',
            );
            $this->fail('Evidence review must fail closed when central audit persistence is unavailable.');
        } catch (RuntimeException) {
            $this->assertSame('pending_review', DB::table('governance_election_candidate_evidence')
                ->where('id', $evidence->id)->value('review_status'));
        } finally {
            config()->set('arna.features.audit_enabled', $auditEnabled);
        }
        $this->assertSame($candidateEventCount, DB::table('governance_election_candidate_events')
            ->where('candidate_id', $candidate->id)->count());
        $this->assertSame($securityEventCount, DB::table('governance_election_committee_security_events')
            ->where('tenant_id', $this->tenant->id)->where('election_id', $this->electionId)->count());
        $this->assertSame($reviewAuditCount, DB::table('audit_logs')->where('action', 'governance.election.candidate.evidence.reviewed')
            ->where('resource_id', (string) $evidence->id)->count());

        $securityMock = \Mockery::mock(GovernanceElectionCommitteeSecurityContract::class);
        $securityMock->shouldReceive('recordCandidateSecurityEvent')->once()
            ->andThrow(new RuntimeException('Simulated security-chain append failure.'));
        app()->instance(GovernanceElectionCommitteeSecurityContract::class, $securityMock);
        app()->forgetInstance(GovernanceElectionCandidateService::class);
        $chainFailingService = app(GovernanceElectionCandidateService::class);
        try {
            $chainFailingService->reviewEvidence(
                (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
                (int) $evidence->id, $reviewer, 'accepted',
                'Security-chain failure must roll back central audit and evidence review.',
            );
            $this->fail('Evidence review must roll back when the security-chain append fails.');
        } catch (RuntimeException) {
            $this->assertSame('pending_review', DB::table('governance_election_candidate_evidence')
                ->where('id', $evidence->id)->value('review_status'));
        } finally {
            app()->forgetInstance(GovernanceElectionCandidateService::class);
            app()->forgetInstance(GovernanceElectionCommitteeSecurityContract::class);
        }
        $this->assertSame($candidateEventCount, DB::table('governance_election_candidate_events')
            ->where('candidate_id', $candidate->id)->count());
        $this->assertSame($securityEventCount, DB::table('governance_election_committee_security_events')
            ->where('tenant_id', $this->tenant->id)->where('election_id', $this->electionId)->count());
        $this->assertSame($reviewAuditCount, DB::table('audit_logs')->where('action', 'governance.election.candidate.evidence.reviewed')
            ->where('resource_id', (string) $evidence->id)->count());

        $reviewed = $service->reviewEvidence(
            (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
            (int) $evidence->id, $reviewer, 'accepted',
            'Independent review confirms the private evidence bytes and provenance.',
        );
        $this->assertSame('accepted', $reviewed->review_status);
        $this->assertSame((int) $reviewer->id, (int) $reviewed->reviewed_by);
        $this->assertNotNull($reviewed->reviewed_at);
        $this->assertSame('eligibility_pending', DB::table('governance_election_candidates')
            ->where('id', $candidate->id)->value('status'));
        $this->assertSame(0, DB::table('governance_election_candidate_decisions')->where('candidate_id', $candidate->id)->count());

        $reviewAudit = DB::table('audit_logs')->where('action', 'governance.election.candidate.evidence.reviewed')
            ->where('resource_id', (string) $evidence->id)->first();
        $this->assertNotNull($reviewAudit);
        $reviewMetadata = json_decode((string) $reviewAudit->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((int) $this->tenant->id, $reviewMetadata['tenant_id']);
        $this->assertSame($this->electionId, $reviewMetadata['election_id']);
        $this->assertSame(hash('sha256', 'Independent review confirms the private evidence bytes and provenance.'), $reviewMetadata['reason_sha256']);
        $this->assertArrayNotHasKey('review_reason', $reviewMetadata);
        $this->assertStringNotContainsString($bytes, json_encode($reviewMetadata, JSON_THROW_ON_ERROR));
        $this->assertNotNull($reviewAudit->request_id);

        $securityEvents = DB::table('governance_election_committee_security_events')
            ->where('tenant_id', $this->tenant->id)->where('election_id', $this->electionId)
            ->where('event_type', 'candidate.evidence.reviewed')->get();
        $this->assertCount(1, $securityEvents);
        $integrity = app(GovernanceElectionCommitteeSecurityService::class)
            ->verifySecurityEventChain((int) $this->tenant->id, $this->electionId);
        $this->assertTrue($integrity['valid']);
        $this->assertSame(1, $integrity['verified_events']);
    }

    public function test_candidate_consent_and_eligibility_decision_require_evidence_and_unconflicted_committee_member(): void
    {
        $nominator = $this->makeUser('decision-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $candidateAccount = $this->makeUser('decision-candidate');
        $candidatePerson = $this->makePerson($candidateAccount);

        Auth::login($nominator);
        $submission = app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $candidatePerson->id, 'decision-nomination-001', 'Candidate nomination.',
        );

        Auth::login($candidateAccount);
        $candidate = app(GovernanceElectionCandidateService::class)->recordConsent(
            (int) $this->tenant->id, $this->electionId, (int) $submission->candidate_id,
            $candidateAccount, 'direct',
        );
        $this->assertSame('accepted', $candidate->consent_status);

        Auth::login($this->manager);
        $candidateEvidenceBytes = "%PDF-1.4\nCandidate qualification evidence\n";
        $file = $this->makePublishedAuthorityFile($this->tenant, $this->manager, $candidateEvidenceBytes);
        $candidateService = app(GovernanceElectionCandidateService::class);
        $evidence = $candidateService->attachEvidence(
            (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
            $this->manager, (int) $file->id, 'qualification',
        );
        $evidenceReviewer = $this->makeUser('candidate-evidence-reviewer');
        $this->grant($evidenceReviewer, 'governance.election.candidate.evidence.review');
        $this->grant($evidenceReviewer, 'file.view');
        $this->grant($evidenceReviewer, 'file.download');
        $candidateService->reviewEvidence(
            (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
            (int) $evidence->id, $evidenceReviewer, 'accepted',
            'Independent review confirms the candidate qualification evidence.',
        );

        $committeeUser = $this->makeUser('committee-reviewer');
        $this->grant($committeeUser, 'file.view');
        $this->grant($committeeUser, 'file.download');
        $committeePerson = $this->makePerson($committeeUser);
        $this->grant($committeeUser, 'governance.election.committee.decide');
        DB::table('governance_election_committee_members')->insert([
            'tenant_id' => $this->tenant->id,
            'election_id' => $this->electionId,
            'person_id' => $committeePerson->id,
            'user_id' => $committeeUser->id,
            'member_role' => 'committee_member',
            'ex_officio' => false,
            'status' => 'active',
            'appointed_at' => now(),
            'appointed_by' => $this->manager->id,
            'recused_at' => null,
            'recusal_scope' => null,
            'appointment_reference' => 'GA-RESOLUTION-COMMITTEE',
            'appointment_evidence_id' => $this->authorityEvidenceId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // A committee member who submitted this candidate's nomination must recuse.
        $this->grant($nominator, 'governance.election.committee.decide');
        DB::table('governance_election_committee_members')->insert([
            'tenant_id' => $this->tenant->id,
            'election_id' => $this->electionId,
            'person_id' => $nominatorPerson->id,
            'user_id' => $nominator->id,
            'member_role' => 'committee_member',
            'ex_officio' => false,
            'status' => 'active',
            'appointed_at' => now(),
            'appointed_by' => $this->manager->id,
            'recused_at' => null,
            'recusal_scope' => null,
            'appointment_reference' => 'GA-RESOLUTION-NOMINATOR-COMMITTEE',
            'appointment_evidence_id' => $this->authorityEvidenceId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Auth::login($nominator);
        try {
            app(GovernanceElectionCandidateService::class)->decideEligibility(
                (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
                $nominator, (int) $candidate->version, 'eligible',
                'Submitter must not decide own nomination.', [(int) $evidence->id],
            );
            $this->fail('A nomination submitter must be excluded from the candidate eligibility decision.');
        } catch (AuthorizationException) {
            $this->assertSame(0, DB::table('governance_election_candidate_decisions')
                ->where('candidate_id', $candidate->id)->count());
        }

        Auth::login($committeeUser);

        $validSnapshot = json_decode((string) DB::table('governance_elections')
            ->where('tenant_id', $this->tenant->id)->where('id', $this->electionId)
            ->value('authority_snapshot'), true, 512, JSON_THROW_ON_ERROR);
        $unapprovedSnapshot = $validSnapshot;
        unset($unapprovedSnapshot['rule_set']['legal_approval']);
        DB::table('governance_elections')->where('tenant_id', $this->tenant->id)
            ->where('id', $this->electionId)->update([
                'authority_snapshot' => json_encode($unapprovedSnapshot, JSON_THROW_ON_ERROR),
            ]);
        try {
            app(GovernanceElectionCandidateService::class)->decideEligibility(
                (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
                $committeeUser, (int) $candidate->version, 'eligible',
                'A final decision without a legal approval snapshot must be blocked.', [(int) $evidence->id],
            );
            $this->fail('A final eligibility outcome must require a separately approved legal rule set.');
        } catch (ConflictHttpException) {
            $this->assertSame(0, DB::table('governance_election_candidate_decisions')
                ->where('tenant_id', $this->tenant->id)->where('candidate_id', $candidate->id)->count());
        }
        DB::table('governance_elections')->where('tenant_id', $this->tenant->id)
            ->where('id', $this->electionId)->update([
                'authority_snapshot' => json_encode($validSnapshot, JSON_THROW_ON_ERROR),
            ]);

        $decided = app(GovernanceElectionCandidateService::class)->decideEligibility(
            (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
            $committeeUser, (int) $candidate->version, 'eligible',
            'Verified against the approved nomination rule set.', [(int) $evidence->id],
        );
        $this->assertSame('eligible', $decided->status);
        $approvalSnapshot = json_decode((string) DB::table('governance_election_candidate_decisions')
            ->where('tenant_id', $this->tenant->id)->where('candidate_id', $candidate->id)
            ->value('rule_set_approval_snapshot'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('authenticated', $approvalSnapshot['approval_status']);
        $this->assertSame('General Assembly (GA)', $approvalSnapshot['approving_authority']);
        $this->assertNull($approvalSnapshot['approval_reference']);
        $this->assertNull($approvalSnapshot['approved_by']);
        $this->assertSame('2026-12-11', $approvalSnapshot['approved_at']);
        $this->assertSame('2026-12-11', $approvalSnapshot['effective_from']);
        $this->assertNull($approvalSnapshot['effective_until']);
        $this->assertSame(1, DB::table('governance_election_candidate_decisions')
            ->where('candidate_id', $candidate->id)->count());
        $this->assertSame(5, DB::table('governance_election_candidate_events')
            ->where('candidate_id', $candidate->id)->count());
        $decisionAudit = DB::table('audit_logs')->where('action', 'governance.election.candidate.eligibility.decided')
            ->where('resource_id', (string) $candidate->id)->first();
        $this->assertNotNull($decisionAudit);
        $decisionMetadata = json_decode((string) $decisionAudit->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($this->electionId, $decisionMetadata['election_id']);
        $this->assertSame(hash('sha256', 'Verified against the approved nomination rule set.'), $decisionMetadata['reason_sha256']);
        $this->assertArrayNotHasKey('rationale', $decisionMetadata);
        $decisionChainEvents = DB::table('governance_election_committee_security_events')
            ->where('tenant_id', $this->tenant->id)->where('election_id', $this->electionId)
            ->where('event_type', 'candidate.eligibility.decided')->get();
        $this->assertCount(1, $decisionChainEvents);
        $decisionIntegrity = app(GovernanceElectionCommitteeSecurityService::class)
            ->verifySecurityEventChain((int) $this->tenant->id, $this->electionId);
        $this->assertTrue($decisionIntegrity['valid']);
        $this->assertSame(2, $decisionIntegrity['verified_events']);

        try {
            app(GovernanceElectionCandidateService::class)->correctNomination(
                (int) $this->tenant->id, $this->electionId, (int) $submission->id,
                $nominator, 'Post-decision correction attempt.', 'Attempt after final eligibility.',
            );
            $this->fail('A final eligibility decision must freeze nomination corrections.');
        } catch (ConflictHttpException) {
            $this->assertSame(0, DB::table('governance_election_nomination_events')
                ->where('nomination_submission_id', $submission->id)
                ->where('event_type', 'corrected')->count());
        }
    }

    public function test_candidate_tenant_access_is_revalidated_at_consent_and_eligibility_decision(): void
    {
        $nominator = $this->makeUser('tenant-access-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $candidateAccount = $this->makeUser('tenant-access-candidate');
        $candidatePerson = $this->makePerson($candidateAccount);

        Auth::login($nominator);
        $submission = app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $nominator,
            (int) $candidatePerson->id, 'tenant-access-nomination-001', 'Candidate nomination.',
        );

        DB::table('person_tenant_accesses')->where('person_id', $candidatePerson->id)
            ->where('tenant_id', $this->tenant->id)->update(['status' => 'inactive']);
        Auth::login($candidateAccount);
        try {
            app(GovernanceElectionCandidateService::class)->recordConsent(
                (int) $this->tenant->id, $this->electionId, (int) $submission->candidate_id,
                $candidateAccount, 'direct',
            );
            $this->fail('Consent must fail when candidate tenant access has been revoked.');
        } catch (ConflictHttpException) {
            $this->assertSame('pending', DB::table('governance_election_candidates')
                ->where('id', $submission->candidate_id)->value('consent_status'));
        }

        DB::table('person_tenant_accesses')->where('person_id', $candidatePerson->id)
            ->where('tenant_id', $this->tenant->id)->update(['status' => 'active']);
        $candidate = app(GovernanceElectionCandidateService::class)->recordConsent(
            (int) $this->tenant->id, $this->electionId, (int) $submission->candidate_id,
            $candidateAccount, 'direct',
        );
        $this->assertSame('accepted', $candidate->consent_status);

        DB::table('person_tenant_accesses')->where('person_id', $candidatePerson->id)
            ->where('tenant_id', $this->tenant->id)->update(['status' => 'inactive']);
        try {
            app(GovernanceElectionCandidateService::class)->decideEligibility(
                (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
                $this->manager, (int) $candidate->version, 'eligible',
                'Review must stop after tenant access is revoked.', [1],
            );
            $this->fail('Eligibility review must fail when candidate tenant access has been revoked.');
        } catch (ConflictHttpException) {
            $this->assertSame('eligibility_pending', DB::table('governance_election_candidates')
                ->where('id', $candidate->id)->value('status'));
            $this->assertSame(0, DB::table('governance_election_candidate_decisions')
                ->where('candidate_id', $candidate->id)->count());
        }
    }


    public function test_shareholder_objection_is_deadline_bound_idempotent_and_append_only(): void
    {
        $filer = $this->makeUser('objection-filer');
        $filerPerson = $this->makePerson($filer);
        $this->makeShareholder($filer, $filerPerson, 'individual');
        $candidateAccount = $this->makeUser('objection-candidate');
        $candidatePerson = $this->makePerson($candidateAccount);
        Auth::login($filer);
        $nomination = app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $filer,
            (int) $candidatePerson->id, 'objection-target-nomination', 'Candidate nomination for objection test.',
        );

        $service = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCandidateCaseService::class);
        $window = $service->configureWindow(
            (int) $this->tenant->id, $this->electionId, 'objection', $this->manager,
            now()->subMinute()->toIso8601String(), now()->addDay()->toIso8601String(),
            'NOM-1.0', $this->ruleDigest, 'GA-RESOLUTION-CANDIDATE',
        );
        $opened = $service->transitionWindow(
            (int) $this->tenant->id, $this->electionId, 'objection', $this->manager,
            (int) $window->version, 'open',
        );
        $evidence = $this->makePublishedAuthorityFile($this->tenant, $filer, "%PDF-1.4\nObjection evidence\n");
        $case = $service->fileCase(
            (int) $this->tenant->id, $this->electionId, (int) $nomination->candidate_id,
            'objection', $filer, 'objection-idempotency-001',
            'The filer submits a reasoned objection with supporting evidence for committee review.',
            [(int) $evidence->id],
        );
        $repeat = $service->fileCase(
            (int) $this->tenant->id, $this->electionId, (int) $nomination->candidate_id,
            'objection', $filer, 'objection-idempotency-001',
            'The filer submits a reasoned objection with supporting evidence for committee review.',
            [(int) $evidence->id],
        );

        $this->assertSame((int) $case->id, (int) $repeat->id);
        $this->assertSame('submitted', $case->status);
        $this->assertSame('NOM-1.0', $case->rule_set_version);
        $this->assertSame(1, DB::table('governance_election_candidate_case_evidence')->where('case_id', $case->id)->count());
        $this->assertSame(1, DB::table('governance_election_candidate_case_events')->where('case_id', $case->id)->count());
        $this->assertSame(2, DB::table('governance_election_candidate_case_window_events')->where('window_id', $window->id)->count());

        try {
            $service->fileCase(
                (int) $this->tenant->id, $this->electionId, (int) $nomination->candidate_id,
                'objection', $filer, 'objection-idempotency-001',
                'A changed payload must not replace the original objection or its evidence.',
                [(int) $evidence->id],
            );
            $this->fail('An objection idempotency key must be immutable.');
        } catch (ConflictHttpException) {
            $this->assertSame(1, DB::table('governance_election_candidate_cases')->where('id', $case->id)->count());
        }

        $service->transitionWindow(
            (int) $this->tenant->id, $this->electionId, 'objection', $this->manager,
            (int) $opened->version, 'close', 'The authority-backed objection period has closed.',
        );
        $this->expectException(ConflictHttpException::class);
        $service->fileCase(
            (int) $this->tenant->id, $this->electionId, (int) $nomination->candidate_id,
            'objection', $filer, 'objection-after-deadline',
            'This filing must be rejected because the configured objection deadline has closed.',
            [(int) $evidence->id],
        );
    }

    public function test_case_review_requires_unrecused_committee_authority_and_decision_evidence(): void
    {
        $filer = $this->makeUser('case-review-filer');
        $filerPerson = $this->makePerson($filer);
        $this->makeShareholder($filer, $filerPerson, 'individual');
        $candidatePerson = $this->makePerson($this->makeUser('case-review-candidate'));
        Auth::login($filer);
        $nomination = app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $filer,
            (int) $candidatePerson->id, 'case-review-nomination', 'Candidate nomination for review test.',
        );
        $service = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCandidateCaseService::class);
        $window = $service->configureWindow(
            (int) $this->tenant->id, $this->electionId, 'objection', $this->manager,
            now()->subMinute()->toIso8601String(), now()->addDay()->toIso8601String(),
            'NOM-1.0', $this->ruleDigest, 'GA-RESOLUTION-CANDIDATE',
        );
        $service->transitionWindow((int) $this->tenant->id, $this->electionId, 'objection', $this->manager, (int) $window->version, 'open');
        $evidence = $this->makePublishedAuthorityFile($this->tenant, $filer, "%PDF-1.4\nCase evidence\n");
        $case = $service->fileCase(
            (int) $this->tenant->id, $this->electionId, (int) $nomination->candidate_id,
            'objection', $filer, 'case-review-idempotency',
            'A reasoned objection for review with supporting documentary evidence attached.',
            [(int) $evidence->id],
        );
        $caseEvidenceId = (int) DB::table('governance_election_candidate_case_evidence')->where('case_id', $case->id)->value('id');

        $recused = $this->makeUser('recused-case-reviewer');
        $recusedPerson = $this->makePerson($recused);
        $this->grant($recused, 'governance.election.committee.decide');
        DB::table('governance_election_committee_members')->insert([
            'tenant_id' => $this->tenant->id, 'election_id' => $this->electionId,
            'person_id' => $recusedPerson->id, 'user_id' => $recused->id,
            'member_role' => 'committee_member', 'ex_officio' => false, 'status' => 'active',
            'appointed_at' => now(), 'appointed_by' => $this->manager->id,
            'recused_at' => now(), 'recusal_scope' => 'candidate:' . $candidatePerson->id,
            'appointment_reference' => 'GA-RESOLUTION-RECUSAL',
            'appointment_evidence_id' => $this->authorityEvidenceId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Auth::login($recused);
        try {
            $service->reviewCase((int) $this->tenant->id, $this->electionId, (int) $case->id, $recused, 1);
            $this->fail('A recused committee member must not review the case.');
        } catch (AuthorizationException) {
            $this->assertSame('submitted', DB::table('governance_election_candidate_cases')->where('id', $case->id)->value('status'));
        }

        $reviewer = $this->makeUser('valid-case-reviewer');
        $reviewerPerson = $this->makePerson($reviewer);
        $this->grant($reviewer, 'governance.election.committee.decide');
        DB::table('governance_election_committee_members')->insert([
            'tenant_id' => $this->tenant->id, 'election_id' => $this->electionId,
            'person_id' => $reviewerPerson->id, 'user_id' => $reviewer->id,
            'member_role' => 'committee_member', 'ex_officio' => false, 'status' => 'active',
            'appointed_at' => now(), 'appointed_by' => $this->manager->id,
            'recused_at' => null, 'recusal_scope' => null,
            'appointment_reference' => 'GA-RESOLUTION-REVIEWER',
            'appointment_evidence_id' => $this->authorityEvidenceId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Auth::login($reviewer);
        $reviewing = $service->reviewCase((int) $this->tenant->id, $this->electionId, (int) $case->id, $reviewer, 1);
        $this->assertSame('under_review', $reviewing->status);
        $decided = $service->decideCase(
            (int) $this->tenant->id, $this->electionId, (int) $case->id, $reviewer,
            (int) $reviewing->version, 'upheld',
            'The evidence was reviewed under the approved election rule set.',
            [$caseEvidenceId],
        );
        $this->assertSame('upheld', $decided->status);
        $this->assertSame(1, DB::table('governance_election_candidate_case_decisions')->where('case_id', $case->id)->count());
        $this->assertSame(3, DB::table('governance_election_candidate_case_events')->where('case_id', $case->id)->count());

        $this->expectException(ConflictHttpException::class);
        $service->decideCase(
            (int) $this->tenant->id, $this->electionId, (int) $case->id, $reviewer,
            (int) $reviewing->version, 'dismissed', 'A stale competing decision must be rejected.',
            [$caseEvidenceId],
        );
    }

    public function test_candidate_appeal_requires_own_persisted_ineligible_decision_and_open_deadline(): void
    {
        $candidateAccount = $this->makeUser('appeal-candidate');
        $candidatePerson = $this->makePerson($candidateAccount);
        $this->makeShareholder($candidateAccount, $candidatePerson, 'individual');
        Auth::login($candidateAccount);
        $nomination = app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $candidateAccount,
            (int) $candidatePerson->id, 'appeal-self-nomination', 'Candidate appeal test nomination.',
        );
        $candidate = DB::table('governance_election_candidates')->where('id', $nomination->candidate_id)->first();
        DB::table('governance_election_candidate_decisions')->insert([
            'tenant_id' => $this->tenant->id, 'election_id' => $this->electionId,
            'candidate_id' => $candidate->id, 'outcome' => 'ineligible',
            'rule_set_version' => 'NOM-1.0', 'rule_set_digest' => $this->ruleDigest,
            'rationale' => 'A recorded adverse decision for appeal workflow testing.',
            'evidence_references' => json_encode([1]), 'decided_by' => $this->manager->id,
            'aggregate_version' => 2, 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('governance_election_candidates')->where('id', $candidate->id)->update(['status' => 'ineligible', 'version' => 2]);

        $service = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCandidateCaseService::class);
        $window = $service->configureWindow(
            (int) $this->tenant->id, $this->electionId, 'appeal', $this->manager,
            now()->subMinute()->toIso8601String(), now()->addDay()->toIso8601String(),
            'NOM-1.0', $this->ruleDigest, 'GA-RESOLUTION-CANDIDATE',
        );
        $service->transitionWindow((int) $this->tenant->id, $this->electionId, 'appeal', $this->manager, (int) $window->version, 'open');
        $evidence = $this->makePublishedAuthorityFile($this->tenant, $candidateAccount, "%PDF-1.4\nAppeal evidence\n");
        $appeal = $service->fileCase(
            (int) $this->tenant->id, $this->electionId, (int) $candidate->id,
            'appeal', $candidateAccount, 'appeal-idempotency',
            'The candidate appeals the persisted adverse eligibility decision with documentary evidence.',
            [(int) $evidence->id],
        );
        $this->assertSame('appeal', $appeal->case_type);
        $this->assertSame('submitted', $appeal->status);
        $this->assertSame($candidatePerson->id, (int) $appeal->filer_person_id);
    }

    public function test_candidate_case_window_rejects_unmatched_authority_and_rechecks_before_open(): void
    {
        $service = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCandidateCaseService::class);
        try {
            $service->configureWindow(
                (int) $this->tenant->id, $this->electionId, 'objection', $this->manager,
                now()->subMinute()->toIso8601String(), now()->addDay()->toIso8601String(),
                'NOM-1.0', hash('sha256', 'unapproved-rule-set'), 'GA-RESOLUTION-CANDIDATE',
            );
            $this->fail('A filing window must not accept a rule-set digest that differs from the authorized election.');
        } catch (ConflictHttpException) {
            $this->assertSame(0, DB::table('governance_election_candidate_case_windows')->count());
        }

        $window = $service->configureWindow(
            (int) $this->tenant->id, $this->electionId, 'objection', $this->manager,
            now()->subMinute()->toIso8601String(), now()->addDay()->toIso8601String(),
            'NOM-1.0', $this->ruleDigest, 'GA-RESOLUTION-CANDIDATE',
        );
        DB::table('governance_elections')->where('tenant_id', $this->tenant->id)
            ->where('id', $this->electionId)->update(['rule_set_digest' => hash('sha256', 'changed-after-window-configuration')]);

        try {
            $service->transitionWindow(
                (int) $this->tenant->id, $this->electionId, 'objection', $this->manager,
                (int) $window->version, 'open',
            );
            $this->fail('Opening must fail if the election authority snapshot changed after configuration.');
        } catch (ConflictHttpException) {
            $this->assertSame('draft', DB::table('governance_election_candidate_case_windows')->where('id', $window->id)->value('status'));
            $this->assertSame(1, DB::table('governance_election_candidate_case_window_events')->where('window_id', $window->id)->count());
        }
    }

    public function test_candidate_case_rejects_evidence_from_another_tenant(): void
    {
        $filer = $this->makeUser('cross-tenant-case-filer');
        $filerPerson = $this->makePerson($filer);
        $this->makeShareholder($filer, $filerPerson, 'individual');
        $candidatePerson = $this->makePerson($this->makeUser('cross-tenant-case-candidate'));
        Auth::login($filer);
        $nomination = app(GovernanceElectionCandidateService::class)->submitNomination(
            (int) $this->tenant->id, $this->electionId, $filer,
            (int) $candidatePerson->id, 'cross-tenant-case-nomination', 'Nomination for tenant evidence isolation.',
        );
        $service = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCandidateCaseService::class);
        $window = $service->configureWindow(
            (int) $this->tenant->id, $this->electionId, 'objection', $this->manager,
            now()->subMinute()->toIso8601String(), now()->addDay()->toIso8601String(),
            'NOM-1.0', $this->ruleDigest, 'GA-RESOLUTION-CANDIDATE',
        );
        $service->transitionWindow((int) $this->tenant->id, $this->electionId, 'objection', $this->manager, (int) $window->version, 'open');

        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $foreignEvidence = $this->makePublishedAuthorityFile($otherTenant, $filer, "%PDF-1.4\nForeign tenant evidence\n");
        try {
            $service->fileCase(
                (int) $this->tenant->id, $this->electionId, (int) $nomination->candidate_id,
                'objection', $filer, 'cross-tenant-evidence-idempotency',
                'This objection must not be able to reference a file stored in a different tenant.',
                [(int) $foreignEvidence->id],
            );
            $this->fail('Cross-tenant evidence must be rejected.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame(0, DB::table('governance_election_candidate_cases')
                ->where('tenant_id', $this->tenant->id)->where('idempotency_key', 'cross-tenant-evidence-idempotency')->count());
        }
    }

    public function test_director_nomination_form_searches_canonical_people_and_supports_authorised_nominator_selection(): void
    {
        $nominator = $this->makeUser('form-nominator');
        $nominator->phone = '+251911000001';
        $nominator->address = 'Maale';
        $nominator->save();
        $nominatorPerson = $this->makePerson($nominator);
        $shareholderId = $this->makeShareholder($nominator, $nominatorPerson, 'individual');

        $candidateAccount = $this->makeUser('form-candidate');
        $candidateAccount->phone = '+251911000002';
        $candidateAccount->address = 'Addis Ababa';
        $candidateAccount->save();
        $candidatePerson = $this->makePerson($candidateAccount);

        $service = app(GovernanceElectionCandidateService::class);
        $matches = $service->searchNominationCandidates((int) $this->tenant->id, $this->electionId, $this->manager, 'Candidate');
        $this->assertTrue(collect($matches)->contains(fn ($row) => (int) $row->id === (int) $candidatePerson->id));
        $nominators = $service->searchNominationShareholders((int) $this->tenant->id, $this->electionId, $this->manager, 'Candidate');
        $this->assertTrue(collect($nominators)->contains(fn ($row) => (int) $row->shareholder_id === $shareholderId));

        $context = $service->nominationFormContext((int) $this->tenant->id, $this->electionId, $this->manager);
        $this->assertTrue($context['can_select_nominator']);

        $receipt = $service->submitNomination(
            (int) $this->tenant->id,
            $this->electionId,
            $this->manager,
            (int) $candidatePerson->id,
            'director-form-001',
            null,
            $shareholderId,
            [
                'candidate_phone' => $candidateAccount->phone,
                'candidate_address' => $candidateAccount->address,
                'education_level' => 'University degree',
                'work_experience' => 'Five years of management experience',
                'candidate_signature' => 'Candidate Test',
                'nominator_phone' => $nominator->phone,
                'nominator_signature' => 'Nominator Test',
            ],
        );

        $candidate = DB::table('governance_election_candidates')->where('id', $receipt->candidate_id)->first();
        $stored = DB::table('governance_election_nomination_submissions')->where('id', $receipt->id)->first();
        $this->assertSame('+251911000002', $candidate->candidate_phone);
        $this->assertSame('University degree', $candidate->education_level);
        $this->assertNotNull($candidate->candidate_confirmed_at);
        $this->assertSame($shareholderId, (int) $stored->nominated_by_shareholder_id);
        $this->assertSame('pending_receipt', $stored->committee_status);
        $this->assertNull($stored->committee_received_at);
        $this->assertNull($stored->committee_received_by_user_id);
        $this->assertStringStartsWith('ARNA-EL-' . $this->electionId . '-', $stored->application_number);
        $this->assertSame('Nominator Test', $stored->nominator_signature);

        $updated = $service->updateNominationCommitteeStatus(
            (int) $this->tenant->id, $this->electionId, (int) $receipt->id,
            $this->manager, 'evidence_required', 'Please provide qualification evidence.',
            'Committee Chair', 'Committee Chair',
        );
        $this->assertSame('evidence_required', $updated->committee_status);
        $this->assertSame('Committee Chair', $updated->committee_head_name);
        $this->assertNotNull($updated->committee_signed_at);
    }

    public function test_ordinary_shareholder_cannot_search_or_select_another_nominator(): void
    {
        $nominator = $this->makeUser('ordinary-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $other = $this->makeUser('other-nominator');
        $otherPerson = $this->makePerson($other);
        $otherShareholderId = $this->makeShareholder($other, $otherPerson, 'individual');
        $candidate = $this->makePerson($this->makeUser('ordinary-candidate'));

        $service = app(GovernanceElectionCandidateService::class);
        try {
            $service->searchNominationShareholders((int) $this->tenant->id, $this->electionId, $nominator, 'Candidate');
            $this->fail('An ordinary shareholder must not search other nominators.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        try {
            $service->submitNomination(
                (int) $this->tenant->id, $this->electionId, $nominator,
                (int) $candidate->id, 'ordinary-forged-nominator-001', null, $otherShareholderId,
                ['candidate_signature' => 'Candidate Test', 'nominator_phone' => '0911000000', 'nominator_signature' => 'Other Person'],
            );
            $this->fail('An ordinary shareholder must not submit on behalf of another shareholder.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    private function verifyAuthorityEvidence(Tenant $tenant, User $reviewer, int $electionId, File $document, string $authorityReference): int
    {
        $recorder = $this->makeUser('authority-recorder');
        foreach (['governance.election.manage', 'file.view', 'file.download'] as $slug) {
            $this->grant($recorder, $slug);
        }
        $service = app(GovernanceElectionAuthorityService::class);
        $evidence = $service->recordAuthorityEvidence(
            (int) $tenant->id, $electionId, 'general_assembly_resolution',
            $authorityReference, null, (int) $document->id, $recorder
        );
        $service->reviewAuthorityEvidence(
            (int) $tenant->id, $electionId, (int) $evidence->id,
            'reviewed', 'The governing instrument and published source bytes were reviewed.', $reviewer
        );
        $service->verifyAuthority(
            (int) $tenant->id, $electionId, (int) $evidence->id,
            'The verified source is authoritative for this test election.', $reviewer
        );
        return (int) $evidence->id;
    }

    private function makeEvidenceReference(Tenant $tenant, User $actor, string $disk = 'local'): string
    {
        $bytes = "%PDF-1.4\nGovernance transition evidence\n";
        $file = $this->makePublishedAuthorityFile($tenant, $actor, $bytes, $disk);
        return 'file:' . $file->id . ':' . hash('sha256', $bytes);
    }

    private function makePublishedAuthorityFile(Tenant $tenant, User $actor, string $bytes, string $disk = 'local'): File
    {
        $path = 'tenant_' . $tenant->id . '/authority-' . uniqid() . '.pdf';
        Storage::disk($disk)->put($path, $bytes);
        return File::query()->create([
            'user_id' => $actor->id,
            'tenant_id' => $tenant->id,
            'original_name' => 'authority.pdf',
            'name' => basename($path),
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size' => strlen($bytes),
            'path' => $path,
            'disk' => $disk,
            'version' => 1,
            'status' => 'published',
            'is_public' => false,
        ]);
    }

    private function makeUser(string $suffix): User
    {
        $user = User::query()->create([
            'first_name_en' => 'Candidate',
            'father_name_en' => 'Test',
            'email' => $suffix . '-' . uniqid() . '@example.test',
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
        $person = new Person(['first_name_en' => 'Candidate', 'father_name_en' => 'Test']);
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

    private function makeShareholder(User $user, Person $person, string $type): int
    {
        return (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'shareholder_type' => $type,
            'user_id' => $type === 'individual' ? $user->id : null,
            'representative_user_id' => $type === 'individual' ? null : $user->id,
            'person_id' => $type === 'individual' ? $person->id : null,
            'is_active' => true,
            'deleted_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function grant(User $user, string $slug): void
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
            ],
        );
        $user->permissions()->attach($permission->id, ['assigned_at' => now()]);
        // The authorization service caches both grants and denials; invalidate
        // this user's entries after changing the direct-permission pivot.
        app(AuthorizationService::class)->clearUserCache($user);
    }
    public function test_form02_records_not_accepted_receipt_only_after_committee_action_and_exposes_nominator_identity(): void
    {
        $nominator = $this->makeUser('form02-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $shareholderId = $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $candidatePerson = $this->makePerson($this->makeUser('form02-candidate'));

        $service = app(GovernanceElectionCandidateService::class);
        $submission = $service->submitNomination(
            (int) $this->tenant->id, $this->electionId, $this->manager,
            (int) $candidatePerson->id, 'form02-not-accepted-001', null, $shareholderId,
        );

        $stored = DB::table('governance_election_nomination_submissions')->where('id', $submission->id)->first();
        $this->assertSame('pending_receipt', $stored->committee_status);
        $this->assertNull($stored->committee_received_at);
        $this->assertNull($stored->committee_received_by_user_id);

        $updated = $service->updateNominationCommitteeStatus(
            (int) $this->tenant->id, $this->electionId, (int) $submission->id,
            $this->manager, 'not_accepted', 'The application was not accepted at intake.',
            'Committee Chair', 'Committee Chair', now('Africa/Addis_Ababa')->toDateString(),
        );

        $this->assertSame('not_accepted', $updated->committee_status);
        $this->assertNotNull($updated->committee_received_at);
        $this->assertSame((int) $this->manager->id, (int) $updated->committee_received_by_user_id);

        try {
            $service->updateNominationCommitteeStatus(
                (int) $this->tenant->id, $this->electionId, (int) $submission->id,
                $this->manager, 'received', null, 'Committee Chair', 'Committee Chair',
                now('Africa/Addis_Ababa')->toDateString(),
            );
            $this->fail('A not-accepted receipt must be immutable.');
        } catch (ConflictHttpException) {
            $this->assertSame('not_accepted', DB::table('governance_election_nomination_submissions')
                ->where('id', $submission->id)->value('committee_status'));
        }

        $candidateRows = $service->listCandidates((int) $this->tenant->id, $this->electionId, $this->manager);
        $candidate = collect($candidateRows)->firstWhere('id', (int) $submission->candidate_id);
        $nomination = $candidate->nominations->first();
        $this->assertTrue($candidate->can_record_receipt);
        $this->assertSame((int) $nominatorPerson->id, (int) $nomination->nominator->person->id);

        $viewer = $this->makeUser('form02-read-only-viewer');
        $this->grant($viewer, 'governance.election.view');
        $viewerRows = $service->listCandidates((int) $this->tenant->id, $this->electionId, $viewer);
        $viewerCandidate = collect($viewerRows)->firstWhere('id', (int) $submission->candidate_id);
        $this->assertFalse($viewerCandidate->can_record_receipt);
    }

    public function test_form02_evidence_required_application_can_only_be_confirmed_after_evidence_is_attached(): void
    {
        $nominator = $this->makeUser('form02-evidence-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $shareholderId = $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $candidatePerson = $this->makePerson($this->makeUser('form02-evidence-candidate'));
        $service = app(GovernanceElectionCandidateService::class);
        $submission = $service->submitNomination(
            (int) $this->tenant->id, $this->electionId, $this->manager,
            (int) $candidatePerson->id, 'form02-evidence-001', null, $shareholderId,
        );
        $service->updateNominationCommitteeStatus(
            (int) $this->tenant->id, $this->electionId, (int) $submission->id,
            $this->manager, 'evidence_required', 'Please provide qualification evidence.',
            'Committee Chair', 'Committee Chair', now('Africa/Addis_Ababa')->toDateString(),
        );

        try {
            $service->updateNominationCommitteeStatus(
                (int) $this->tenant->id, $this->electionId, (int) $submission->id,
                $this->manager, 'received', null, 'Committee Chair', 'Committee Chair',
                now('Africa/Addis_Ababa')->toDateString(),
            );
            $this->fail('Receipt confirmation must require the requested supporting evidence.');
        } catch (ConflictHttpException) {
            $this->assertSame('evidence_required', DB::table('governance_election_nomination_submissions')
                ->where('id', $submission->id)->value('committee_status'));
        }

        $form02EvidenceBytes = "%PDF-1.4\nForm 02 qualification evidence\n";
        $file = $this->makePublishedAuthorityFile($this->tenant, $this->manager, $form02EvidenceBytes);
        $service->attachEvidence(
            (int) $this->tenant->id, $this->electionId, (int) $submission->candidate_id,
            $this->manager, (int) $file->id, 'qualification',
        );
        $confirmed = $service->updateNominationCommitteeStatus(
            (int) $this->tenant->id, $this->electionId, (int) $submission->id,
            $this->manager, 'received', null, 'Committee Chair', 'Committee Chair',
            now('Africa/Addis_Ababa')->toDateString(),
        );
        $this->assertSame('received', $confirmed->committee_status);
    }

    public function test_form02_reconciles_legacy_auto_received_nomination_as_pending_until_committee_action(): void
    {
        $nominator = $this->makeUser('form02-legacy-nominator');
        $nominatorPerson = $this->makePerson($nominator);
        $shareholderId = $this->makeShareholder($nominator, $nominatorPerson, 'individual');
        $candidatePerson = $this->makePerson($this->makeUser('form02-legacy-candidate'));
        $service = app(GovernanceElectionCandidateService::class);
        $submission = $service->submitNomination(
            (int) $this->tenant->id, $this->electionId, $this->manager,
            (int) $candidatePerson->id, 'form02-legacy-auto-001', null, $shareholderId,
        );

        $legacyReceivedAt = '2026-01-01 00:00:00';
        DB::table('governance_election_nomination_submissions')->where('id', $submission->id)->update([
            'committee_status' => 'received',
            'committee_received_at' => $legacyReceivedAt,
            'committee_received_by_user_id' => $this->manager->id,
            'committee_received_by_name' => 'Legacy automatic receipt',
        ]);

        $retry = $service->submitNomination(
            (int) $this->tenant->id, $this->electionId, $this->manager,
            (int) $candidatePerson->id, 'form02-legacy-auto-001', null, $shareholderId,
        );
        $this->assertSame('pending_receipt', $retry->committee_status);
        $this->assertNull($retry->committee_received_at);

        $rows = $service->listCandidates((int) $this->tenant->id, $this->electionId, $this->manager);
        $candidate = collect($rows)->firstWhere('id', (int) $submission->candidate_id);
        $nomination = $candidate->nominations->first();
        $this->assertSame('pending_receipt', $nomination->committee_status);
        $this->assertNull($nomination->committee_received_at);
        $this->assertNull($nomination->committee_received_by_name);

        $recorded = $service->updateNominationCommitteeStatus(
            (int) $this->tenant->id, $this->electionId, (int) $submission->id,
            $this->manager, 'received', null, 'Committee Chair', 'Committee Chair',
            now('Africa/Addis_Ababa')->toDateString(),
        );
        $this->assertSame('received', $recorded->committee_status);
        $this->assertNotSame($legacyReceivedAt, (string) $recorded->committee_received_at);
        $this->assertSame((int) $this->manager->id, (int) $recorded->committee_received_by_user_id);
    }

}
