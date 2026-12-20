<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class LegalContentMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legal_content_schema_is_registered_as_tenant_scoped_tables(): void
    {
        foreach ([
            'legal_content_documents',
            'legal_content_version_sets',
            'legal_content_locale_versions',
            'legal_content_document_heads',
            'legal_content_events',
            'legal_content_reviews',
            'legal_content_evidence_links',
            'legal_authority_bindings',
            'legal_authority_binding_events',
            'legal_content_approval_decisions',
            'legal_content_publications',
            'legal_content_publication_events',
            'legal_content_public_site_bindings',
            'legal_content_public_site_binding_events',
        ] as $table) {
            self::assertTrue(Schema::hasTable($table), "Missing Legal Content table: {$table}");
            self::assertContains('tenant_id', Schema::getColumnListing($table));
        }
    }

    public function test_legal_content_lifecycle_ledgers_have_database_append_only_triggers_on_sqlite(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            self::markTestSkipped('SQLite trigger assertion is specific to the in-memory test driver.');
        }

        // SQLite :memory: databases are process-local. Run migrations through
        // Laravel in this PHPUnit process so the trigger assertions inspect the
        // same connection that received the migration DDL.
        self::assertSame(0, Artisan::call('migrate', ['--force' => true]));

        foreach ([
            'legal_content_version_sets',
            'legal_content_locale_versions',
            'legal_content_events',
            'legal_content_reviews',
            'legal_content_evidence_links',
            'legal_authority_bindings',
            'legal_authority_binding_events',
            'legal_content_approval_decisions',
            'legal_content_publications',
            'legal_content_publication_events',
            'legal_content_public_site_bindings',
            'legal_content_public_site_binding_events',
        ] as $table) {
            self::assertTrue(DB::table('sqlite_master')->where('type', 'trigger')->where('name', $table.'_no_update')->exists(), "Missing append-only update trigger: {$table}_no_update");
            self::assertTrue(DB::table('sqlite_master')->where('type', 'trigger')->where('name', $table.'_no_delete')->exists(), "Missing append-only delete trigger: {$table}_no_delete");
        }
    }

    public function test_draft_and_review_routes_are_registered_but_corporate_approval_and_publication_are_not(): void
    {
        self::assertTrue(Route::has('api.admin.legal-content.store'));
        self::assertTrue(Route::has('api.admin.legal-content.metadata.update'));
        self::assertTrue(Route::has('api.admin.legal-content.versions.store'));
        $versionRoute = Route::getRoutes()->getByName('api.admin.legal-content.versions.store');
        self::assertContains('auth.permission:legal.content.version', $versionRoute->gatherMiddleware());
        self::assertTrue(Route::has('api.admin.legal-content.submit'));
        self::assertTrue(Route::has('api.admin.legal-content.reviews.store'));
        self::assertTrue(Route::has('api.admin.legal-content.return'));
        self::assertTrue(Route::has('api.admin.legal-content.reject'));
        self::assertTrue(Route::has('api.admin.legal-content.evidence-links.store'));
        self::assertFalse(Route::has('api.admin.legal-content.approve'));
        self::assertFalse(Route::has('api.admin.legal-content.publish'));
        self::assertTrue(Route::has('api.public.legal-content.index'));
        self::assertTrue(Route::has('api.public.legal-content.show'));
        $slugs = array_column(\Database\Seeders\Data\PermissionCatalogue::ROWS, 'slug');
        self::assertContains('legal.content.review', $slugs);
        self::assertContains('legal.content.version', $slugs);
        self::assertNotContains('legal.content.approve', $slugs);
        self::assertNotContains('legal.content.publish', $slugs);
    }
}
