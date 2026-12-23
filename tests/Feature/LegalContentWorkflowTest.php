<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\RequestTenantResolver;
use Tests\TestCase;

final class LegalContentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $author;
    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('arna.tenant.isolation_enabled', true);
        Config::set('arna.tenant.context_resolver', RequestTenantResolver::class);

        $this->tenant = Tenant::factory()->create(['is_active' => true]);
        $this->author = User::factory()->create(['is_active' => true]);
        $this->reviewer = User::factory()->create(['is_active' => true]);

        foreach ([$this->author, $this->reviewer] as $user) {
            $user->tenants()->attach($this->tenant->id);
            $this->grant($user, 'app.admin.access', 'application');
        }

        foreach ([
            'legal.content.view', 'legal.content.create', 'legal.content.update',
            'legal.content.version', 'legal.content.submit', 'legal.content.review',
            'legal.content.evidence.link', 'legal.content.events.view', 'file.view',
        ] as $slug) {
            $this->grant($this->author, $slug, 'tenant');
            $this->grant($this->reviewer, $slug, 'tenant');
        }
    }

    public function test_version_endpoint_rejects_unsupported_locale_without_persisting_partial_snapshot(): void
    {
        $documentId = $this->createDraft();

        $this->asUser($this->author)->postJson($this->path($documentId).'/versions', [
            'change_summary' => 'Initial bilingual content',
            'locales' => [
                'am' => ['title' => 'ሕጋዊ ማስታወቂያ', 'body' => 'ይዘት'],
                'en' => ['title' => 'Legal notice', 'body' => 'Content'],
                'fr' => ['title' => 'Avis', 'body' => 'Contenu'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['locales']);

        $this->assertDatabaseCount('legal_content_version_sets', 0);
        $this->assertDatabaseCount('legal_content_locale_versions', 0);
    }

    public function test_version_creation_requires_its_own_permission_not_metadata_update_permission(): void
    {
        $documentId = $this->createDraft();
        $versionPermission = Permission::query()->where('slug', 'legal.content.version')->firstOrFail();
        $this->author->permissions()->detach($versionPermission->id);

        $this->asUser($this->author)->postJson($this->path($documentId).'/versions', [
            'change_summary' => 'Initial bilingual content',
            'locales' => $this->bilingualLocales(),
        ])->assertForbidden();

        $this->assertDatabaseCount('legal_content_version_sets', 0);
    }

    public function test_return_requires_a_persisted_issue_review_and_author_cannot_review_own_version(): void
    {
        $documentId = $this->createDraft();
        $this->createVersionAndSubmit($documentId);

        $reviewPayload = [
            'locale' => 'am',
            'review_dimension' => 'legal',
            'disposition' => 'issue',
            'reviewer_capacity' => 'legal_reviewer',
            'reasoned_finding' => 'The authority clause requires verification.',
            'issue_severity' => 'high',
        ];

        $this->asUser($this->author)->postJson($this->path($documentId).'/reviews', $reviewPayload)
            ->assertConflict();

        $this->asUser($this->reviewer)->postJson($this->path($documentId).'/return', [
            'reason' => 'Return for legal revision',
        ])->assertConflict();

        $this->asUser($this->reviewer)->postJson($this->path($documentId).'/reviews', $reviewPayload)
            ->assertCreated();

        $this->asUser($this->reviewer)->postJson($this->path($documentId).'/return', [
            'reason' => 'Resolve the recorded authority-clause issue',
        ])->assertOk()->assertJsonPath('data.lifecycle_state', 'returned');

        $this->assertDatabaseHas('legal_content_reviews', [
            'tenant_id' => $this->tenant->id,
            'document_id' => $documentId,
            'reviewer_user_id' => $this->reviewer->id,
            'disposition' => 'issue',
        ]);
        $this->assertDatabaseHas('legal_content_events', [
            'tenant_id' => $this->tenant->id,
            'document_id' => $documentId,
            'event_type' => 'returned',
        ]);

        $sequences = DB::table('legal_content_events')->where('tenant_id', $this->tenant->id)
            ->where('document_id', $documentId)->orderBy('sequence')->pluck('sequence')->all();
        $this->assertSame([1, 2, 3, 4, 5], array_map('intval', $sequences));
    }

    public function test_historical_immutable_file_version_remains_linkable_after_live_file_advances(): void
    {
        $documentId = $this->createDraft();
        $fileId = DB::table('files')->insertGetId([
            'user_id' => $this->author->id,
            'tenant_id' => $this->tenant->id,
            'original_name' => 'authority-resolution.pdf',
            'name' => 'sealed-authority-resolution.pdf',
            'size' => 128,
            'path' => 'private/authority-resolution.pdf',
            'disk' => 'private',
            'version' => 2,
            'status' => 'published',
            'is_public' => false,
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sha256 = str_repeat('a', 64);
        $immutableId = DB::table('document_file_versions')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'file_id' => $fileId,
            'file_version' => 1,
            'storage_disk' => 'private',
            'storage_path' => 'sealed/authority-resolution-v1.pdf',
            'sha256' => $sha256,
            'size' => 128,
            'captured_by_user_id' => $this->author->id,
            'captured_at' => now(),
        ]);

        $this->asUser($this->author)->postJson($this->path($documentId).'/evidence-links', [
            'file_id' => $fileId,
            'file_version' => 1,
            'immutable_file_version_id' => $immutableId,
            'evidence_kind' => 'authority_instrument',
            'description' => 'Sealed source instrument, version 1',
        ])->assertCreated()->assertJsonPath('data.file_version', 1)
            ->assertJsonPath('data.sha256', $sha256);

        $this->assertDatabaseHas('legal_content_evidence_links', [
            'tenant_id' => $this->tenant->id,
            'document_id' => $documentId,
            'file_id' => $fileId,
            'file_version' => 1,
            'immutable_file_version_id' => $immutableId,
            'sha256' => $sha256,
        ]);
    }

    public function test_document_created_in_another_tenant_is_not_disclosed(): void
    {
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $this->author->tenants()->attach($otherTenant->id);
        $this->grant($this->author, 'legal.content.view', 'tenant');

        $documentId = $this->createDraft();

        $this->actingAs($this->author, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $otherTenant->id)
            ->getJson('/api/admin/legal-content/'.$documentId)
            ->assertNotFound();
    }

    private function createDraft(): int
    {
        $response = $this->asUser($this->author)->postJson('/api/admin/legal-content', [
            'document_key' => 'legal-notice-'.bin2hex(random_bytes(3)),
            'document_class' => 'legal_notice',
        ])->assertCreated();

        return (int) $response->json('data.id');
    }

    private function createVersionAndSubmit(int $documentId): void
    {
        $this->asUser($this->author)->postJson($this->path($documentId).'/versions', [
            'change_summary' => 'Initial bilingual content',
            'locales' => $this->bilingualLocales(),
        ])->assertCreated();

        $this->asUser($this->author)->postJson($this->path($documentId).'/submit')
            ->assertOk()->assertJsonPath('data.lifecycle_state', 'submitted');
    }

    private function bilingualLocales(): array
    {
        return [
            'am' => ['title' => 'ሕጋዊ ማስታወቂያ', 'body' => 'የሙከራ ይዘት'],
            'en' => ['title' => 'Legal notice', 'body' => 'Test content'],
        ];
    }

    private function path(int $documentId): string
    {
        return '/api/admin/legal-content/'.$documentId;
    }

    private function asUser(User $user): self
    {
        return $this->actingAs($user, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $this->tenant->id);
    }

    private function grant(User $user, string $slug, string $scope): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug, 'tenant_id' => null],
            ['scope' => $scope, 'application_id' => null, 'is_active' => true, 'is_system' => false],
        );
        $user->permissions()->syncWithoutDetaching([
            $permission->id => ['assigned_at' => now(), 'assigned_by' => $user->id],
        ]);
    }

    public function test_each_legal_content_permission_is_enforced_independently(): void
    {
        $documentId = $this->createDraft();
        $cases = [
            ['legal.content.view', 'getJson', '/api/admin/legal-content'],
            ['legal.content.create', 'postJson', '/api/admin/legal-content'],
            ['legal.content.update', 'patchJson', $this->path($documentId).'/metadata'],
            ['legal.content.version', 'postJson', $this->path($documentId).'/versions'],
            ['legal.content.submit', 'postJson', $this->path($documentId).'/submit'],
            ['legal.content.review', 'postJson', $this->path($documentId).'/reviews'],
            ['legal.content.evidence.link', 'postJson', $this->path($documentId).'/evidence-links'],
            ['legal.content.events.view', 'getJson', $this->path($documentId).'/events'],
        ];

        foreach ($cases as [$missingPermission, $method, $uri]) {
            $actor = User::factory()->create(['is_active' => true]);
            $actor->tenants()->attach($this->tenant->id);
            $this->grant($actor, 'app.admin.access', 'application');

            foreach ([
                'legal.content.view', 'legal.content.create', 'legal.content.update',
                'legal.content.version', 'legal.content.submit', 'legal.content.review',
                'legal.content.evidence.link', 'legal.content.events.view',
            ] as $permission) {
                if ($permission !== $missingPermission) {
                    $this->grant($actor, $permission, 'tenant');
                }
            }

            $response = $this->actingAs($actor, 'sanctum')
                ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
                ->{$method}($uri, $method === 'getJson' ? [] : [
                    'document_key' => 'permission-probe',
                    'document_class' => 'legal_notice',
                    'slug' => 'permission-probe',
                    'change_summary' => 'Permission probe',
                    'locales' => $this->bilingualLocales(),
                ]);

            $response->assertForbidden();
        }
    }

    public function test_file_view_permission_is_required_in_addition_to_legal_evidence_permission(): void
    {
        $documentId = $this->createDraft();
        $fileId = DB::table('files')->insertGetId([
            'user_id' => $this->author->id,
            'tenant_id' => $this->tenant->id,
            'original_name' => 'restricted-evidence.pdf',
            'name' => 'restricted-evidence.pdf',
            'size' => 64,
            'path' => 'private/restricted-evidence.pdf',
            'disk' => 'private',
            'version' => 1,
            'status' => 'published',
            'is_public' => false,
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $immutableId = DB::table('document_file_versions')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'file_id' => $fileId,
            'file_version' => 1,
            'storage_disk' => 'private',
            'storage_path' => 'sealed/restricted-evidence.pdf',
            'sha256' => str_repeat('b', 64),
            'size' => 64,
            'captured_by_user_id' => $this->author->id,
            'captured_at' => now(),
        ]);

        $filePermission = Permission::query()->where('slug', 'file.view')->firstOrFail();
        $this->author->permissions()->detach($filePermission->id);

        $this->asUser($this->author)->postJson($this->path($documentId).'/evidence-links', [
            'file_id' => $fileId,
            'file_version' => 1,
            'immutable_file_version_id' => $immutableId,
            'evidence_kind' => 'authority_instrument',
            'description' => 'Must be denied without File Management permission',
        ])->assertForbidden();

        $this->assertDatabaseCount('legal_content_evidence_links', 0);
    }

    public function test_file_folder_acl_is_enforced_when_linking_legal_evidence(): void
    {
        $documentId = $this->createDraft();
        $folderId = DB::table('file_folders')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'parent_id' => null,
            'name' => 'Restricted Legal Evidence',
            'acl_enabled' => true,
            'created_by' => $this->author->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $fileId = DB::table('files')->insertGetId([
            'user_id' => $this->author->id,
            'tenant_id' => $this->tenant->id,
            'folder_id' => $folderId,
            'original_name' => 'restricted-folder-evidence.pdf',
            'name' => 'restricted-folder-evidence.pdf',
            'size' => 64,
            'path' => 'private/restricted-folder-evidence.pdf',
            'disk' => 'private',
            'version' => 1,
            'status' => 'published',
            'is_public' => false,
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $immutableId = DB::table('document_file_versions')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'file_id' => $fileId,
            'file_version' => 1,
            'storage_disk' => 'private',
            'storage_path' => 'sealed/restricted-folder-evidence.pdf',
            'sha256' => str_repeat('d', 64),
            'size' => 64,
            'captured_by_user_id' => $this->author->id,
            'captured_at' => now(),
        ]);

        $this->asUser($this->author)->postJson($this->path($documentId).'/evidence-links', [
            'file_id' => $fileId,
            'file_version' => 1,
            'immutable_file_version_id' => $immutableId,
            'evidence_kind' => 'authority_instrument',
            'description' => 'Folder ACL must deny this evidence link',
        ])->assertForbidden();

        $this->assertDatabaseCount('legal_content_evidence_links', 0);
    }

    public function test_evidence_link_rejects_mismatched_immutable_identity_version_and_hash(): void
    {
        $documentId = $this->createDraft();
        $fileId = DB::table('files')->insertGetId([
            'user_id' => $this->author->id,
            'tenant_id' => $this->tenant->id,
            'original_name' => 'evidence.pdf',
            'name' => 'evidence.pdf',
            'size' => 64,
            'path' => 'private/evidence.pdf',
            'disk' => 'private',
            'version' => 2,
            'status' => 'published',
            'is_public' => false,
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $validId = DB::table('document_file_versions')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'file_id' => $fileId,
            'file_version' => 1,
            'storage_disk' => 'private',
            'storage_path' => 'sealed/evidence-v1.pdf',
            'sha256' => str_repeat('c', 64),
            'size' => 64,
            'captured_by_user_id' => $this->author->id,
            'captured_at' => now(),
        ]);
        $invalidHashId = DB::table('document_file_versions')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'file_id' => $fileId,
            'file_version' => 3,
            'storage_disk' => 'private',
            'storage_path' => 'sealed/evidence-v3.pdf',
            'sha256' => str_repeat('z', 64),
            'size' => 64,
            'captured_by_user_id' => $this->author->id,
            'captured_at' => now(),
        ]);

        $base = [
            'file_id' => $fileId,
            'evidence_kind' => 'authority_instrument',
            'description' => 'Evidence tuple integrity probe',
        ];

        $this->asUser($this->author)->postJson($this->path($documentId).'/evidence-links', $base + [
            'file_version' => 1,
            'immutable_file_version_id' => $validId + 100,
        ])->assertConflict();

        $this->asUser($this->author)->postJson($this->path($documentId).'/evidence-links', $base + [
            'file_version' => 2,
            'immutable_file_version_id' => $validId,
        ])->assertConflict();

        $this->asUser($this->author)->postJson($this->path($documentId).'/evidence-links', $base + [
            'file_version' => 3,
            'immutable_file_version_id' => $invalidHashId,
        ])->assertConflict();

        $this->assertDatabaseCount('legal_content_evidence_links', 0);
    }

    public function test_cross_tenant_write_cannot_mutate_another_tenants_document(): void
    {
        $documentId = $this->createDraft();
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $actor->tenants()->attach($otherTenant->id);
        $this->grant($actor, 'app.admin.access', 'application');
        $this->grant($actor, 'legal.content.update', 'tenant');

        $this->actingAs($actor, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $otherTenant->id)
            ->patchJson($this->path($documentId).'/metadata', ['slug' => 'cross-tenant-tamper'])
            ->assertNotFound();

        $this->assertDatabaseMissing('legal_content_documents', [
            'id' => $documentId,
            'tenant_id' => $otherTenant->id,
            'slug' => 'cross-tenant-tamper',
        ]);
    }

    public function test_version_and_event_projection_roll_back_atomically_when_event_insert_fails(): void
    {
        $documentId = $this->createDraft();
        $armed = true;

        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$armed): void {
            if ($armed && str_contains($query, 'legal_content_events') && in_array('version_created', $bindings, true)) {
                $armed = false;
                throw new \RuntimeException('Injected lifecycle-ledger failure for rollback verification.');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->asUser($this->author)->postJson($this->path($documentId).'/versions', [
                'change_summary' => 'Atomicity probe',
                'locales' => $this->bilingualLocales(),
            ]);
            self::fail('The injected event-ledger failure should abort the version transaction.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Injected lifecycle-ledger failure for rollback verification.', $exception->getMessage());
        }

        $this->assertDatabaseCount('legal_content_version_sets', 0);
        $this->assertDatabaseCount('legal_content_locale_versions', 0);
        $this->assertDatabaseCount('legal_content_events', 1);
        $head = DB::table('legal_content_document_heads')
            ->where('tenant_id', $this->tenant->id)->where('document_id', $documentId)->first();
        $this->assertNull($head->draft_version_set_id);
        $this->assertSame('draft', $head->lifecycle_state);
        $this->assertSame(1, (int) $head->last_event_sequence);
    }

}
