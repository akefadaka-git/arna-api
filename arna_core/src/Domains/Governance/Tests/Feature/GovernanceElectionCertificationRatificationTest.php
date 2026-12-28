<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCertificationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class GovernanceElectionCertificationRatificationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::query()->create([
            'name_am' => 'የምርጫ ማረጋገጫ ሙከራ',
            'name_en' => 'Certification Test',
            'slug' => 'certification-' . uniqid(),
            'domain' => 'certification-' . uniqid() . '.example.test',
            'is_active' => true,
        ]);
        app(TenantContextService::class)->setTenantById((int) $this->tenant->id);
        $this->actor = $this->user('certification-actor');

        $permission = Permission::query()->create([
            'name_am' => 'የምርጫ ማረጋገጫ ማዘጋጀት',
            'name_en' => 'Prepare election certification',
            'slug' => 'governance.election.certification.prepare',
            'description_am' => 'የምርጫ ማረጋገጫ ማዘጋጀት',
            'description_en' => 'Prepare election certification',
            'category' => 'governance',
            'scope' => 'tenant',
            'tenant_id' => (int) $this->tenant->id,
            'application_id' => null,
            'is_active' => true,
            'is_system' => true,
        ]);
        $this->actor->permissions()->attach($permission->id);
    }

    public function test_certification_is_blocked_until_the_election_has_verified_authority(): void
    {
        $electionId = $this->election('draft');

        try {
            app(GovernanceElectionCertificationService::class)->prepareCertification(
                (int) $this->tenant->id,
                $electionId,
                $this->actor,
            );
            $this->fail('A draft election without verified authority must not be certifiable.');
        } catch (ConflictHttpException $exception) {
            $this->assertStringContainsString('verified election authority', $exception->getMessage());
            $this->assertDatabaseCount('governance_election_certifications', 0);
        }
    }

    public function test_certification_is_blocked_until_a_final_candidate_list_exists(): void
    {
        $recorder = $this->user('authority-recorder');
        $reviewer = $this->user('authority-reviewer');
        $verifier = $this->user('authority-verifier');
        $electionId = $this->election('authorized');

        $authorityId = (int) DB::table('governance_election_authority_evidence')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'election_id' => $electionId,
            'instrument_type' => 'general_assembly_resolution',
            'instrument_reference' => 'GA-CERTIFICATION-TEST',
            'instrument_date' => null,
            'document_id' => 1,
            'storage_reference' => 'test-fixture:authority',
            'content_sha256' => str_repeat('a', 64),
            'status' => 'verified',
            'recorded_by' => $recorder->id,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'review_reason' => 'Authority evidence reviewed independently.',
            'verified_by' => $verifier->id,
            'verified_at' => now(),
            'verification_reason' => 'Authority evidence verified independently.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('governance_elections')->where('id', $electionId)->update([
            'authority_evidence_id' => $authorityId,
            'authority_reference' => 'GA-CERTIFICATION-TEST',
            'authority_verified_by' => $verifier->id,
            'authority_verified_at' => now(),
            'rule_set_version' => 'CERT-1.0',
            'rule_set_digest' => str_repeat('b', 64),
            'updated_at' => now(),
        ]);

        try {
            app(GovernanceElectionCertificationService::class)->prepareCertification(
                (int) $this->tenant->id,
                $electionId,
                $this->actor,
            );
            $this->fail('Certification must not infer a final candidate list from an empty or unadjudicated intake.');
        } catch (ConflictHttpException $exception) {
            $this->assertStringContainsString('no persisted candidate list', $exception->getMessage());
            $this->assertDatabaseCount('governance_election_certifications', 0);
        }
    }

    public function test_certification_and_ratification_routes_are_separately_permission_gated(): void
    {
        $certification = Route::getRoutes()->getByName('api.governance.elections.certification.prepare');
        $decision = Route::getRoutes()->getByName('api.governance.elections.certification.decision');
        $verification = Route::getRoutes()->getByName('api.governance.elections.certification.verify');
        $ratificationRead = Route::getRoutes()->getByName('api.governance.elections.ratification.index');
        $ratificationEvidence = Route::getRoutes()->getByName('api.governance.elections.ratification.evidence.store');
        $ratification = Route::getRoutes()->getByName('api.governance.elections.ratification.decision');

        $this->assertNotNull($certification);
        $this->assertNotNull($decision);
        $this->assertNotNull($verification);
        $this->assertNotNull($ratificationRead);
        $this->assertNotNull($ratificationEvidence);
        $this->assertNotNull($ratification);
        $this->assertContains('auth.permission:governance.election.certification.prepare', $certification->gatherMiddleware());
        $this->assertContains('auth.permission:governance.election.certification.decide', $decision->gatherMiddleware());
        $this->assertContains('auth.permission:governance.election.certification.verify', $verification->gatherMiddleware());
        $this->assertContains('auth.permission:governance.election.ratification.view', $ratificationRead->gatherMiddleware());
        $this->assertContains('auth.permission:governance.election.ratification.prepare', $ratificationEvidence->gatherMiddleware());
        $this->assertContains('auth.permission:governance.election.ratification.decide', $ratification->gatherMiddleware());
    }

    private function election(string $status): int
    {
        return (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'code' => 'CERT-' . strtoupper(substr(uniqid(), -8)),
            'election_scope' => 'board',
            'election_type' => 'board',
            'governance_model' => 'share_company',
            'electorate_basis' => 'shareholders_on_record_date',
            'vote_weight_basis' => 'eligible_shares',
            'ballot_secrecy' => 'secret',
            'status' => $status,
            'timezone' => 'Africa/Addis_Ababa',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function user(string $name): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'first_name_en' => $name,
            'father_name_en' => 'Certification',
            'email' => $name . '-' . uniqid() . '@example.test',
            'password' => bcrypt('unused-test-password'),
            'locale' => 'am',
            'is_active' => true,
            'default_tenant_id' => $this->tenant->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return User::query()->findOrFail($id);
    }
}
