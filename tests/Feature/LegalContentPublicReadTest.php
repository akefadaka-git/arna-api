<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Domains\LegalContent\Services\LegalContentCanonicalizer;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class LegalContentPublicReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_routes_are_read_only_and_do_not_use_tenant_membership_or_admin_permissions(): void
    {
        self::assertTrue(Route::has('api.public.legal-content.index'));
        self::assertTrue(Route::has('api.public.legal-content.show'));

        $index = Route::getRoutes()->getByName('api.public.legal-content.index');
        $middleware = $index->gatherMiddleware();
        self::assertNotContains('tenant.membership', $middleware);
        self::assertNotContains('auth:sanctum', $middleware);
        self::assertNotContains('auth.permission:app.admin.access', $middleware);
    }

    public function test_unmapped_origin_returns_no_public_documents_even_with_a_tenant_header(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $this->withHeader('Origin', 'https://unmapped.example.test')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/public/legal-content?locale=am')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => []]);
    }

    public function test_verified_public_origin_is_resolved_independently_of_a_different_tenant_header(): void
    {
        $ownerTenant = Tenant::factory()->create(['is_active' => true]);
        $headerTenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $verifier = User::factory()->create(['is_active' => true]);

        $bindingId = DB::table('legal_content_public_site_bindings')->insertGetId([
            'tenant_id' => $ownerTenant->id,
            'canonical_host' => 'api.maalearna.test',
            'canonical_origin' => 'https://public.example.test',
            'created_by_user_id' => $actor->id,
            'created_at' => now(),
        ]);
        DB::table('legal_content_public_site_binding_events')->insert([
            'tenant_id' => $ownerTenant->id,
            'binding_id' => $bindingId,
            'sequence' => 1,
            'event_type' => 'verified',
            'actor_user_id' => $verifier->id,
            'reason' => 'Synthetic verified host binding for isolation test.',
            'evidence_sha256' => str_repeat('a', 64),
            'occurred_at' => now(),
        ]);

        DB::enableQueryLog();
        $this->withHeader('Origin', 'https://public.example.test')
            ->withHeader('X-Tenant-ID', (string) $headerTenant->id)
            ->getJson('/api/public/legal-content?locale=am')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => []]);

        $publicQueryBindings = collect(DB::getQueryLog())
            ->filter(fn (array $entry): bool => str_contains($entry['query'], 'legal_content_publications'))
            ->pluck('bindings')->flatten()->map(fn ($value): string => (string) $value)->all();
        self::assertContains((string) $ownerTenant->id, $publicQueryBindings);
        self::assertNotContains((string) $headerTenant->id, $publicQueryBindings);
        DB::disableQueryLog();
    }

    public function test_unverified_or_revoked_public_origin_fails_closed(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);

        $bindingId = DB::table('legal_content_public_site_bindings')->insertGetId([
            'tenant_id' => $tenant->id,
            'canonical_host' => 'api.maalearna.test',
            'canonical_origin' => 'https://revoked.example.test',
            'created_by_user_id' => $actor->id,
            'created_at' => now(),
        ]);

        DB::table('legal_content_public_site_binding_events')->insert([
            'tenant_id' => $tenant->id,
            'binding_id' => $bindingId,
            'sequence' => 1,
            'event_type' => 'verified',
            'actor_user_id' => $actor->id,
            'reason' => 'Initial verification.',
            'evidence_sha256' => str_repeat('b', 64),
            'occurred_at' => now(),
        ]);
        DB::table('legal_content_public_site_binding_events')->insert([
            'tenant_id' => $tenant->id,
            'binding_id' => $bindingId,
            'sequence' => 2,
            'event_type' => 'revoked',
            'actor_user_id' => $actor->id,
            'reason' => 'Verification withdrawn.',
            'evidence_sha256' => str_repeat('c', 64),
            'occurred_at' => now(),
        ]);

        $this->withHeader('Origin', 'https://revoked.example.test')
            ->getJson('/api/public/legal-content?locale=am')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => []]);
    }

    public function test_public_document_lookup_does_not_fall_back_to_a_draft_or_unpublished_slug(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $this->withHeader('Origin', 'https://not-configured.example.test')
            ->getJson('/api/public/legal-content/terms?locale=en')
            ->assertNotFound();
    }

    public function test_invalid_origin_and_missing_locale_are_rejected(): void
    {
        $this->withHeader('Origin', 'http://public.example.test')
            ->getJson('/api/public/legal-content?locale=am')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => []]);

        $this->getJson('/api/public/legal-content')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['locale']);
    }

    public function test_fully_authorized_bilingual_publication_is_readable_in_both_locales(): void
    {
        $fixture = $this->createFullyAuthorizedPublicationFixture();
        config(['app.url' => 'https://api.maalearna.test']);

        $am = $this->withHeader('Host', 'api.maalearna.test')
            ->withHeader('Origin', 'https://public.example.test')
            ->getJson('/api/public/legal-content/'.$fixture['slug'].'?locale=am')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.slug', $fixture['slug'])
            ->assertJsonPath('data.locale', 'am')
            ->assertJsonPath('data.title', 'የሙከራ ሕጋዊ ሰነድ')
            ->assertJsonPath('data.sections.0.id', 'scope');

        $en = $this->withHeader('Host', 'api.maalearna.test')
            ->withHeader('Origin', 'https://public.example.test')
            ->getJson('/api/public/legal-content/'.$fixture['slug'].'?locale=en')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.slug', $fixture['slug'])
            ->assertJsonPath('data.locale', 'en')
            ->assertJsonPath('data.title', 'Sample legal document')
            ->assertJsonPath('data.sections.0.id', 'scope');

        foreach ([$am, $en] as $response) {
            $response->assertJsonMissingPath('data.tenant_id')
                ->assertJsonMissingPath('data.reviewer_user_id')
                ->assertJsonMissingPath('data.storage_path')
                ->assertJsonMissingPath('data.actor_user_id');
        }

        self::assertSame(
            DB::table('legal_content_locale_versions')->where('version_set_id', $fixture['version_set_id'])->count(),
            2
        );
    }

    private function createFullyAuthorizedPublicationFixture(): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $author = User::factory()->create(['is_active' => true]);
        $reviewer = User::factory()->create(['is_active' => true]);
        $approver = User::factory()->create(['is_active' => true]);
        $publisher = User::factory()->create(['is_active' => true]);
        $verifier = User::factory()->create(['is_active' => true]);
        $grantor = User::factory()->create(['is_active' => true]);
        $bindingCreator = User::factory()->create(['is_active' => true]);

        $person = function (User $user, string $name): int {
            return (int) DB::table('people')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'first_name_en' => $name,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };
        $approverPerson = $person($approver, 'Approver');
        $grantorPerson = $person($grantor, 'Grantor');

        $bodyId = DB::table('governance_bodies')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'LEGAL-TEST-BOARD',
            'body_type' => 'board',
            'name_en' => 'Legal Test Board',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $positionId = DB::table('governance_positions')->insertGetId([
            'tenant_id' => $tenant->id,
            'governance_body_id' => $bodyId,
            'code' => 'LEGAL-APPROVER',
            'name_en' => 'Legal Approver',
            'is_voting' => true,
            'is_officer' => true,
            'sort_order' => 1,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $grantId = DB::table('governance_authority_grants')->insertGetId([
            'tenant_id' => $tenant->id,
            'governance_body_id' => $bodyId,
            'governance_position_id' => $positionId,
            'grantee_person_id' => $approverPerson,
            'grantor_person_id' => $grantorPerson,
            'created_by_user_id' => $grantor->id,
            'action' => 'legal.content.approve',
            'effective_from' => now()->toDateString(),
            'effective_until' => null,
            'reason' => 'Synthetic authority grant for public-read acceptance.',
            'revoked_at' => null,
            'revoked_by_user_id' => null,
            'revocation_reason' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $legalEntityId = DB::table('legal_entities')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'LEGAL-TEST',
            'name_en' => 'Legal Test Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unitId = DB::table('organization_units')->insertGetId([
            'tenant_id' => $tenant->id,
            'parent_id' => null,
            'legal_entity_id' => $legalEntityId,
            'code' => 'LEGAL-TEST-UNIT',
            'unit_type' => 'department',
            'name_en' => 'Legal Test Unit',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('document_entity_code_assignments')->insert([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $legalEntityId,
            'entity_code' => '01',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('document_department_code_assignments')->insert([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $legalEntityId,
            'organization_unit_id' => $unitId,
            'entity_code' => '01',
            'department_code' => '01',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fileId = DB::table('files')->insertGetId([
            'user_id' => $author->id,
            'tenant_id' => $tenant->id,
            'original_name' => 'authority-instrument.pdf',
            'name' => 'authority-instrument.pdf',
            'size' => 64,
            'path' => 'private/authority-instrument.pdf',
            'disk' => 'private',
            'version' => 1,
            'status' => 'published',
            'is_public' => false,
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sourceSha = hash('sha256', 'synthetic authority instrument');
        $immutableVersionId = DB::table('document_file_versions')->insertGetId([
            'tenant_id' => $tenant->id,
            'file_id' => $fileId,
            'file_version' => 1,
            'storage_disk' => 'private',
            'storage_path' => 'sealed/authority-instrument-v1.pdf',
            'sha256' => $sourceSha,
            'size' => 64,
            'captured_by_user_id' => $author->id,
            'captured_at' => now(),
        ]);
        $sourceDocumentId = DB::table('documents')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $legalEntityId,
            'organization_unit_id' => $unitId,
            'governance_body_id' => $bodyId,
            'governance_position_id' => $positionId,
            'entity_code' => '01',
            'department_code' => '01',
            'document_type_code' => 'LEG',
            'document_type_number' => '03',
            'ec_year' => 2019,
            'sequence_number' => 1,
            'canonical_number' => 'TEST/LEGAL/0001',
            'title' => 'Synthetic issued authority instrument',
            'file_id' => $fileId,
            'file_version' => 1,
            'file_sha256' => $sourceSha,
            'status' => 'issued',
            'request_hash' => hash('sha256', 'legal-test-request'),
            'idempotency_key' => 'legal-test-'.Str::uuid(),
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'issued_by' => $author->id,
            'issued_at' => now(),
            'voided_by' => null,
            'voided_at' => null,
            'void_reason' => null,
            'revoked_by' => null,
            'revoked_at' => null,
            'revoke_reason' => null,
            'created_at' => now(),
            'updated_at' => now(),
            'immutable_file_version_id' => $immutableVersionId,
            'signature_evidence_id' => null,
        ]);

        $legalDocumentId = DB::table('legal_content_documents')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'document_key' => 'a3-7-positive-'.Str::lower(Str::random(8)),
            'document_class' => 'legal_notice',
            'slug' => 'a3-7-positive-public-read',
            'primary_locale' => 'am',
            'supported_locales' => json_encode(['am', 'en'], JSON_THROW_ON_ERROR),
            'created_by_user_id' => $author->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $bodyAm = json_encode([
            'schema' => 'arna-legal-sections-v1',
            'sections' => [['id' => 'scope', 'heading' => 'ወሰን', 'paragraphs' => ['ይህ ለሙከራ የተዘጋጀ ይዘት ነው።']]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $bodyEn = json_encode([
            'schema' => 'arna-legal-sections-v1',
            'sections' => [['id' => 'scope', 'heading' => 'Scope', 'paragraphs' => ['This is synthetic acceptance-test content.']]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $canonical = LegalContentCanonicalizer::canonicalize([
            'am' => ['title' => 'የሙከራ ሕጋዊ ሰነድ', 'summary' => 'የሙከራ ማጠቃለያ', 'body' => $bodyAm, 'format_version' => 'legal-sections-v1'],
            'en' => ['title' => 'Sample legal document', 'summary' => 'Synthetic summary', 'body' => $bodyEn, 'format_version' => 'legal-sections-v1'],
        ]);
        $versionSetId = DB::table('legal_content_version_sets')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'legal_content_document_id' => $legalDocumentId,
            'revision' => 1,
            'previous_version_set_id' => null,
            'manifest_sha256' => $canonical['manifest_sha256'],
            'materiality' => 'initial',
            'change_summary' => 'Synthetic bilingual public-read acceptance fixture.',
            'created_by_user_id' => $author->id,
            'created_at' => now(),
        ]);
        $localeIds = [];
        foreach (['am', 'en'] as $locale) {
            $snapshot = $canonical['locales'][$locale];
            $localeIds[$locale] = DB::table('legal_content_locale_versions')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'version_set_id' => $versionSetId,
                'locale' => $locale,
                'title' => $snapshot['title'],
                'summary' => $snapshot['summary'],
                'body' => $snapshot['body'],
                'format_version' => $snapshot['format_version'],
                'content_sha256' => $canonical['content_sha256'][$locale],
                'created_by_user_id' => $author->id,
                'created_at' => now(),
            ]);
            DB::table('legal_content_reviews')->insert([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'document_id' => $legalDocumentId,
                'version_set_id' => $versionSetId,
                'locale_version_id' => $localeIds[$locale],
                'review_dimension' => 'legal',
                'disposition' => 'pass',
                'reviewer_user_id' => $reviewer->id,
                'reviewer_capacity' => 'legal_reviewer',
                'reasoned_finding' => 'Synthetic positive review fixture.',
                'issue_severity' => null,
                'locale_content_sha256' => $canonical['content_sha256'][$locale],
                'manifest_sha256' => $canonical['manifest_sha256'],
                'reviewed_at' => now(),
            ]);
        }
        DB::table('legal_content_document_heads')->insert([
            'tenant_id' => $tenant->id,
            'document_id' => $legalDocumentId,
            'draft_version_set_id' => null,
            'published_version_set_id' => $versionSetId,
            'lifecycle_state' => 'published',
            'last_event_sequence' => 4,
            'updated_at' => now(),
        ]);

        $authorityBindingId = DB::table('legal_authority_bindings')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'governance_authority_grant_id' => $grantId,
            'governance_body_id' => $bodyId,
            'governance_position_id' => $positionId,
            'grantee_person_id' => $approverPerson,
            'action' => 'legal.content.approve',
            'source_document_id' => $sourceDocumentId,
            'source_evidence_version_id' => $immutableVersionId,
            'source_file_id' => $fileId,
            'source_file_version' => 1,
            'source_sha256' => $sourceSha,
            'source_clause_locator' => 'section-1.1',
            'created_by_user_id' => $author->id,
            'created_at' => now(),
        ]);
        DB::table('legal_authority_binding_events')->insert([
            'tenant_id' => $tenant->id,
            'authority_binding_id' => $authorityBindingId,
            'sequence' => 1,
            'event_type' => 'verified',
            'actor_user_id' => $verifier->id,
            'reason' => 'Synthetic authority verification fixture.',
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
        ]);
        $approvalId = DB::table('legal_content_approval_decisions')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'document_id' => $legalDocumentId,
            'version_set_id' => $versionSetId,
            'manifest_sha256' => $canonical['manifest_sha256'],
            'authority_binding_id' => $authorityBindingId,
            'actor_user_id' => $approver->id,
            'decision' => 'approved',
            'reason' => 'Synthetic approval fixture.',
            'decided_at' => now(),
            'decision_document_id' => null,
        ]);
        $publicationId = DB::table('legal_content_publications')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'document_id' => $legalDocumentId,
            'version_set_id' => $versionSetId,
            'manifest_sha256' => $canonical['manifest_sha256'],
            'approval_decision_id' => $approvalId,
            'published_by_user_id' => $publisher->id,
            'published_at' => now()->subMinute(),
            'effective_at' => now()->subMinute(),
            'publication_channel' => 'public_site',
        ]);
        DB::table('legal_content_publication_events')->insert([
            'tenant_id' => $tenant->id,
            'publication_id' => $publicationId,
            'sequence' => 1,
            'event_type' => 'published',
            'actor_user_id' => $publisher->id,
            'reason' => 'Synthetic publication event fixture.',
            'evidence_sha256' => $canonical['manifest_sha256'],
            'occurred_at' => now()->subMinute(),
        ]);
        $siteBindingId = DB::table('legal_content_public_site_bindings')->insertGetId([
            'tenant_id' => $tenant->id,
            'canonical_host' => 'api.maalearna.test',
            'canonical_origin' => 'https://public.example.test',
            'created_by_user_id' => $bindingCreator->id,
            'created_at' => now(),
        ]);
        DB::table('legal_content_public_site_binding_events')->insert([
            'tenant_id' => $tenant->id,
            'binding_id' => $siteBindingId,
            'sequence' => 1,
            'event_type' => 'verified',
            'actor_user_id' => $verifier->id,
            'reason' => 'Synthetic verified host binding fixture.',
            'evidence_sha256' => hash('sha256', 'verified host binding evidence'),
            'occurred_at' => now(),
        ]);

        return ['slug' => 'a3-7-positive-public-read', 'version_set_id' => $versionSetId];
    }

}
