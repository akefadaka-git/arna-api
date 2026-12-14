<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Auth\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use App\Http\Controllers\CorporateSiteController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use App\Services\CorporateSite\CorporateMediaScanner;
use MaaleArna\Arna\Core\Domains\PublicContent\Models\CorporateSitePage;
use MaaleArna\Arna\Core\Domains\PublicContent\Models\CorporateSiteEntry;
use MaaleArna\Arna\Core\Domains\PublicContent\Models\CorporateSiteInquiry;
use Tests\TestCase;
use Database\Seeders\CorporateSiteBaselineSeeder;
use Database\Seeders\CorporateSiteAdminRolePermissionSeeder;
use MaaleArna\Arna\Core\Authorization\Models\Role;

final class CorporateSitePublishingTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_corporate_content_permission_seeder_is_narrow_and_idempotent(): void
    {
        $platformAdmin = Role::query()->create([
            'name_am' => 'የመድረክ አስተዳዳሪ',
            'name_en' => 'Platform administrator',
            'slug' => 'platform_admin',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $otherRole = Role::query()->create([
            'name_am' => 'ሌላ አስተዳዳሪ',
            'name_en' => 'Other administrator',
            'slug' => 'other_admin',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $permission = Permission::query()->create([
            'name_am' => 'ይፋዊ ይዘት መገምገምና ማተም',
            'name_en' => 'Review and publish public content',
            'slug' => 'public-content.review',
            'category' => 'public_content',
            'scope' => 'global',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);

        $seeder = new CorporateSiteAdminRolePermissionSeeder();
        $seeder->run();
        $seeder->run();

        $this->assertTrue(
            $platformAdmin->fresh()->permissions()->where('permissions.id', $permission->id)->exists()
        );
        $this->assertFalse(
            $otherRole->fresh()->permissions()->where('permissions.id', $permission->id)->exists()
        );
        $this->assertSame(1, DB::table('role_has_permissions')
            ->where('role_id', $platformAdmin->id)
            ->where('permission_id', $permission->id)
            ->count());
    }

    public function test_admin_store_rejects_home_without_bilingual_community_responsibility_section(): void
    {
        $request = Request::create('/api/admin/corporate-site/pages', 'POST', [
            'page_key' => 'home',
            'translations' => [
                'am' => ['title' => 'መነሻ'],
                'en' => ['title' => 'Home'],
            ],
            'sections' => [
                ['type' => 'text', 'content' => [
                    'am' => ['title' => 'ስለ እኛ'],
                    'en' => ['title' => 'About'],
                ]],
            ],
        ]);

        $this->assertInvariantViolation(
            fn () => app(CorporateSiteController::class)->adminStore($request),
        );
    }

    public function test_admin_update_cannot_remove_home_community_responsibility_section(): void
    {
        $page = CorporateSitePage::query()->create([
            'page_key' => 'home',
            'translations' => [
                'am' => ['title' => 'መነሻ'],
                'en' => ['title' => 'Home'],
            ],
            'sections' => [
                ['type' => 'community_responsibility', 'content' => [
                    'am' => ['title' => 'ማኅበረሰባዊ ኃላፊነት'],
                    'en' => ['title' => 'Community Responsibility'],
                ]],
            ],
        ]);

        $request = Request::create('/api/admin/corporate-site/pages/' . $page->id, 'PUT', [
            'expected_version' => $page->version,
            'sections' => [
                ['type' => 'text', 'content' => [
                    'am' => ['title' => 'ስለ እኛ'],
                    'en' => ['title' => 'About'],
                ]],
            ],
        ]);

        $this->assertInvariantViolation(
            fn () => app(CorporateSiteController::class)->adminUpdate($request, $page->id),
        );
    }

    public function test_legacy_home_without_community_section_cannot_be_approved(): void
    {
        $page = CorporateSitePage::query()->create([
            'page_key' => 'home',
            'translations' => [
                'am' => ['title' => 'መነሻ'],
                'en' => ['title' => 'Home'],
            ],
            'sections' => [],
        ]);

        $request = Request::create('/api/admin/corporate-site/pages/' . $page->id . '/approve', 'POST', [
            'expected_version' => $page->version,
        ]);

        $this->assertInvariantViolation(
            fn () => app(CorporateSiteController::class)->adminReview($request, $page->id, 'approve'),
        );
    }

    private function assertInvariantViolation(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected the Community Responsibility invariant to reject this homepage mutation.');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
        }
    }

    public function test_public_home_returns_only_published_localized_content(): void
    {
        $page = CorporateSitePage::query()->create([
            'page_key' => 'home',
            'slug_am' => 'ber',
            'slug_en' => 'home',
            'translations' => [
                'am' => ['title' => 'ወደ አርና እንኳን በደህና መጡ', 'summary' => 'የአርና መነሻ'],
                'en' => ['title' => 'Welcome to ARNA', 'summary' => 'The ARNA homepage'],
            ],
            'sections' => [
                ['type' => 'text', 'content' => [
                    'am' => ['title' => 'ስለ እኛ', 'body' => 'የተጸደቀ ይዘት'],
                    'en' => ['title' => 'About', 'body' => 'Approved content'],
                ]],
            ],
            'seo' => ['am' => ['title' => 'ARNA', 'description' => 'ARNA official website']],
        ]);

        $page->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

        $this->getJson('/api/public/site/home?locale=am')
            ->assertOk()
            ->assertJsonPath('data.locale', 'am')
            ->assertJsonPath('data.title', 'ወደ አርና እንኳን በደህና መጡ')
            ->assertJsonPath('data.sections.0.content.am.title', 'ስለ እኛ');

        $this->getJson('/api/public/site/home?locale=en')
            ->assertOk()
            ->assertJsonPath('data.title', 'Welcome to ARNA');
    }

    public function test_public_home_exposes_only_approved_documented_community_projects(): void
    {
        $page = CorporateSitePage::query()->create([
            'page_key' => 'home',
            'slug_am' => 'ber',
            'slug_en' => 'home',
            'translations' => [
                'am' => ['title' => 'መነሻ', 'body' => 'የአማርኛ አካል'],
                'en' => ['title' => 'Home', 'body' => 'English body'],
            ],
            'sections' => [[
                'type' => 'community_responsibility',
                'content' => [
                    'am' => ['title' => 'ማኅበረሰባዊ ኃላፊነት', 'priorities' => ['ትምህርት'], 'items' => [
                        ['kind' => 'priority', 'title' => 'Education'],
                        ['kind' => 'project', 'title' => 'Unapproved project card'],
                    ], 'projects' => [
                        ['title' => 'Approved', 'approval_status' => 'approved', 'evidence_reference' => 'board-resolution-001'],
                        ['title' => 'Unapproved', 'approval_status' => 'draft', 'evidence_reference' => 'draft-note'],
                        ['title' => 'No evidence', 'approval_status' => 'approved', 'evidence_reference' => ' '],
                    ]],
                    'en' => ['title' => 'Community Responsibility', 'priorities' => ['Education'], 'items' => [
                        ['kind' => 'priority', 'title' => 'Education'],
                        ['kind' => 'project', 'title' => 'Unapproved project card'],
                    ], 'projects' => [
                        ['title' => 'Approved', 'approval_status' => 'approved', 'evidence_reference' => 'board-resolution-001'],
                        ['title' => 'Unapproved', 'approval_status' => 'draft', 'evidence_reference' => 'draft-note'],
                    ]],
                ],
            ]],
        ]);
        $page->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

        $this->getJson('/api/public/site/home?locale=am')
            ->assertOk()
            ->assertJsonPath('data.body', 'የአማርኛ አካል')
            ->assertJsonPath('data.sections.0.content.am.priorities.0', 'ትምህርት')
            ->assertJsonPath('data.sections.0.content.am.items.0.kind', 'priority')
            ->assertJsonCount(1, 'data.sections.0.content.am.items')
            ->assertJsonMissing(['title' => 'Unapproved project card'])
            ->assertJsonPath('data.sections.0.content.am.projects.0.title', 'Approved')
            ->assertJsonPath('data.sections.0.content.am.projects.0.public_approved', true)
            ->assertJsonMissingPath('data.sections.0.content.am.projects.0.evidence_reference')
            ->assertJsonMissingPath('data.sections.0.content.am.projects.0.approval_status')
            ->assertJsonCount(1, 'data.sections.0.content.am.projects')
            ->assertJsonMissing(['title' => 'Unapproved'])
            ->assertJsonMissing(['title' => 'No evidence']);

        $this->getJson('/api/public/site/home?locale=en')
            ->assertOk()
            ->assertJsonPath('data.sections.0.content.en.projects.0.title', 'Approved')
            ->assertJsonCount(1, 'data.sections.0.content.en.projects');
    }

    public function test_scheduled_corporate_page_is_private_until_scheduler_publishes_it(): void
    {
        $page = CorporateSitePage::query()->create([
            'page_key' => 'about',
            'slug_am' => 'about-am',
            'slug_en' => 'about',
            'translations' => [
                'am' => ['title' => 'ስለ እኛ'],
                'en' => ['title' => 'About us'],
            ],
        ]);
        $page->forceFill([
            'status' => 'scheduled',
            'scheduled_at' => now()->addMinute(),
            'published_at' => null,
        ])->save();

        $this->getJson('/api/public/site/pages/en/about')->assertNotFound();

        $this->travelTo(now()->addMinutes(2));
        Artisan::call('corporate-site:publish-scheduled');

        $this->assertDatabaseHas('corporate_site_pages', [
            'id' => $page->id,
            'status' => 'published',
        ]);
        $this->getJson('/api/public/site/pages/en/about')
            ->assertOk()
            ->assertJsonPath('data.title', 'About us');
    }

    public function test_draft_pages_are_not_publicly_readable(): void
    {
        CorporateSitePage::query()->create([
            'page_key' => 'about',
            'slug_am' => 'about-am',
            'slug_en' => 'about',
            'translations' => [
                'am' => ['title' => 'የግል ረቂቅ'],
                'en' => ['title' => 'Private draft'],
            ],
        ]);

        $this->getJson('/api/public/site/pages/en/about')->assertNotFound();
        $this->getJson('/api/public/site/home')->assertJsonPath('data', null);
    }

    public function test_only_published_corporate_entries_are_listed_and_detail_is_localized(): void
    {
        $entry = CorporateSiteEntry::query()->create([
            'entry_type' => 'news',
            'slug_am' => 'test-news',
            'slug_en' => 'test-news-en',
            'translations' => [
                'am' => ['title' => 'የሙከራ ዜና', 'body' => 'የአማርኛ ይዘት'],
                'en' => ['title' => 'Test news', 'body' => 'English content'],
            ],
        ]);
        $entry->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

        CorporateSiteEntry::query()->create([
            'entry_type' => 'news',
            'slug_am' => 'draft-news',
            'slug_en' => 'draft-news-en',
            'translations' => ['am' => ['title' => 'Draft'], 'en' => ['title' => 'Draft']],
        ]);

        $this->getJson('/api/public/site/content/news?locale=am')
            ->assertOk()
            ->assertJsonPath('data.items.0.title', 'የሙከራ ዜና')
            ->assertJsonMissing(['title' => 'Draft']);

        $this->getJson('/api/public/site/content/news/test-news-en?locale=en')
            ->assertOk()
            ->assertJsonPath('data.title', 'Test news')
            ->assertJsonPath('data.alternate_slug', 'test-news');

        $this->getJson('/api/public/site/content/news/draft-news-en?locale=en')->assertNotFound();
    }

    public function test_contact_inquiry_is_private_and_starts_in_new_status(): void
    {
        $response = $this->postJson('/api/public/site/inquiries', [
            'inquiry_type' => 'partnership',
            'name' => 'Test Contact',
            'email' => 'contact@example.test',
            'subject' => 'Partnership inquiry',
            'message' => 'Please contact me about a partnership.',
            'consent' => true,
        ]);

        $response->assertAccepted()->assertJsonPath('data.status', 'received');
        $this->assertDatabaseHas('corporate_site_inquiries', [
            'email' => 'contact@example.test',
            'status' => 'new',
            'inquiry_type' => 'partnership',
        ]);
        $this->assertNotNull(DB::table('corporate_site_inquiries')->where('email', 'contact@example.test')->value('consented_at'));

        $this->getJson('/api/admin/corporate-site/inquiries')->assertUnauthorized();
    }



    public function test_media_scanner_accepts_only_a_clean_verdict_from_configured_https_service(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('corporate-quarantine/test.jpg', 'test image bytes');
        $keys = $this->scannerKeyPair();
        $signature = $this->signedScannerSignature('clean', 'public-reference', 'test image bytes', $keys['secret']);
        config([
            'services.corporate_media_scanner.url' => 'https://scanner.example.test/scan',
            'services.corporate_media_scanner.token' => 'scanner-token',
            'services.corporate_media_scanner.public_key' => base64_encode($keys['public']),
        ]);
        Http::fake([
            'scanner.example.test/*' => Http::response(['status' => 'clean', 'signature' => $signature], 200),
        ]);

        $verdict = app(CorporateMediaScanner::class)->scan('corporate-quarantine/test.jpg', 'public-reference');

        $this->assertSame('clean', $verdict['status']);
        $this->assertSame($signature, $verdict['signature']);
        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer scanner-token'));
    }

    public function test_media_scanner_fails_closed_when_not_configured(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('corporate-quarantine/test.jpg', 'test image bytes');
        config(['services.corporate_media_scanner.url' => null]);

        $this->expectException(\RuntimeException::class);
        app(CorporateMediaScanner::class)->scan('corporate-quarantine/test.jpg', 'public-reference');
    }



    public function test_media_scanner_rejects_missing_authentication_token(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('corporate-quarantine/test.jpg', 'test image bytes');
        config([
            'services.corporate_media_scanner.url' => 'https://scanner.example.test/scan',
            'services.corporate_media_scanner.token' => '',
        ]);

        $this->expectException(\RuntimeException::class);
        app(CorporateMediaScanner::class)->scan('corporate-quarantine/test.jpg', 'public-reference');
    }

    public function test_media_scanner_preserves_an_infected_verdict_as_infected(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('corporate-quarantine/test.jpg', 'test image bytes');
        $keys = $this->scannerKeyPair();
        $signature = $this->signedScannerSignature('infected', 'public-reference', 'test image bytes', $keys['secret']);
        config([
            'services.corporate_media_scanner.url' => 'https://scanner.example.test/scan',
            'services.corporate_media_scanner.token' => 'scanner-token',
            'services.corporate_media_scanner.public_key' => base64_encode($keys['public']),
        ]);
        Http::fake([
            'scanner.example.test/*' => Http::response(['status' => 'infected', 'signature' => $signature], 200),
        ]);

        $verdict = app(CorporateMediaScanner::class)->scan('corporate-quarantine/test.jpg', 'public-reference');

        $this->assertSame('infected', $verdict['status']);
        $this->assertSame($signature, $verdict['signature']);
    }

    public function test_media_scanner_rejects_http_errors_and_invalid_verdicts(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('corporate-quarantine/test.jpg', 'test image bytes');
        $keys = $this->scannerKeyPair();
        config([
            'services.corporate_media_scanner.url' => 'https://scanner.example.test/scan',
            'services.corporate_media_scanner.token' => 'scanner-token',
            'services.corporate_media_scanner.public_key' => base64_encode($keys['public']),
        ]);

        Http::fake([
            'scanner.example.test/*' => Http::response(['status' => 'clean', 'signature' => 'ignored'], 503),
        ]);
        try {
            app(CorporateMediaScanner::class)->scan('corporate-quarantine/test.jpg', 'public-reference');
            $this->fail('A non-success HTTP response must not be accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('did not return a successful response', $exception->getMessage());
        }

        Http::fake([
            'scanner.example.test/*' => Http::response(['status' => 'unknown', 'signature' => 'ignored'], 200),
        ]);
        $this->expectException(\RuntimeException::class);
        app(CorporateMediaScanner::class)->scan('corporate-quarantine/test.jpg', 'public-reference');
    }

    public function test_media_scanner_rejects_missing_scan_signature(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('corporate-quarantine/test.jpg', 'test image bytes');
        $keys = $this->scannerKeyPair();
        config([
            'services.corporate_media_scanner.url' => 'https://scanner.example.test/scan',
            'services.corporate_media_scanner.token' => 'scanner-token',
            'services.corporate_media_scanner.public_key' => base64_encode($keys['public']),
        ]);
        Http::fake([
            'scanner.example.test/*' => Http::response(['status' => 'clean'], 200),
        ]);

        $this->expectException(\RuntimeException::class);
        app(CorporateMediaScanner::class)->scan('corporate-quarantine/test.jpg', 'public-reference');
    }

    public function test_media_scanner_propagates_connection_failures_for_fail_closed_handling(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('corporate-quarantine/test.jpg', 'test image bytes');
        $keys = $this->scannerKeyPair();
        config([
            'services.corporate_media_scanner.url' => 'https://scanner.example.test/scan',
            'services.corporate_media_scanner.token' => 'scanner-token',
            'services.corporate_media_scanner.public_key' => base64_encode($keys['public']),
        ]);
        Http::fake(static function () {
            throw new ConnectionException('scanner connection timed out');
        });

        $this->expectException(ConnectionException::class);
        app(CorporateMediaScanner::class)->scan('corporate-quarantine/test.jpg', 'public-reference');
    }

    public function test_media_scanner_rejects_a_forged_signature(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('corporate-quarantine/test.jpg', 'test image bytes');
        $keys = $this->scannerKeyPair();
        config([
            'services.corporate_media_scanner.url' => 'https://scanner.example.test/scan',
            'services.corporate_media_scanner.token' => 'scanner-token',
            'services.corporate_media_scanner.public_key' => base64_encode($keys['public']),
        ]);
        Http::fake([
            'scanner.example.test/*' => Http::response([
                'status' => 'clean',
                'signature' => base64_encode(str_repeat(chr(0), SODIUM_CRYPTO_SIGN_BYTES)),
            ], 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('signature could not be verified');
        app(CorporateMediaScanner::class)->scan('corporate-quarantine/test.jpg', 'public-reference');
    }

    public function test_media_scanner_signature_is_bound_to_the_file_and_reference(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('corporate-quarantine/test.jpg', 'different file bytes');
        $keys = $this->scannerKeyPair();
        $signature = $this->signedScannerSignature('clean', 'another-reference', 'test image bytes', $keys['secret']);
        config([
            'services.corporate_media_scanner.url' => 'https://scanner.example.test/scan',
            'services.corporate_media_scanner.token' => 'scanner-token',
            'services.corporate_media_scanner.public_key' => base64_encode($keys['public']),
        ]);
        Http::fake([
            'scanner.example.test/*' => Http::response(['status' => 'clean', 'signature' => $signature], 200),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('signature could not be verified');
        app(CorporateMediaScanner::class)->scan('corporate-quarantine/test.jpg', 'public-reference');
    }

    public function test_media_scanner_fails_closed_without_a_signing_public_key(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('corporate-quarantine/test.jpg', 'test image bytes');
        config([
            'services.corporate_media_scanner.url' => 'https://scanner.example.test/scan',
            'services.corporate_media_scanner.token' => 'scanner-token',
            'services.corporate_media_scanner.public_key' => '',
        ]);

        $this->expectException(\RuntimeException::class);
        app(CorporateMediaScanner::class)->scan('corporate-quarantine/test.jpg', 'public-reference');
    }

    public function test_media_scan_is_required_and_post_scan_file_changes_block_publication(): void
    {
        Storage::fake('local');
        $originalContents = 'original media bytes';
        Storage::disk('local')->put('corporate-quarantine/media.jpg', $originalContents);

        $author = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $reviewer = $this->corporateSiteReviewer();
        $entry = CorporateSiteEntry::query()->create([
            'entry_type' => 'media',
            'slug_am' => 'media-am',
            'slug_en' => 'media-en',
            'translations' => [
                'am' => ['title' => 'የሚዲያ ፋይል'],
                'en' => ['title' => 'Media file'],
            ],
            'asset_path' => 'corporate-quarantine/media.jpg',
            'asset_mime' => 'image/jpeg',
            'asset_size' => strlen($originalContents),
            'created_by' => $author->id,
            'payload' => ['quarantine' => true, 'scan_status' => 'pending'],
        ]);

        $keys = $this->scannerKeyPair();
        $signature = $this->signedScannerSignature('clean', $entry->public_id, $originalContents, $keys['secret']);
        config([
            'services.corporate_media_scanner.url' => 'https://scanner.example.test/scan',
            'services.corporate_media_scanner.token' => 'scanner-token',
            'services.corporate_media_scanner.public_key' => base64_encode($keys['public']),
        ]);
        Http::fake([
            'scanner.example.test/*' => Http::response(['status' => 'clean', 'signature' => $signature], 200),
        ]);
        Sanctum::actingAs($reviewer);

        $this->postJson('/api/admin/corporate-site/entries/' . $entry->id . '/scan', [
            'expected_version' => 1,
        ])->assertOk()->assertJsonPath('data.scan_status', 'clean');

        $this->postJson('/api/admin/corporate-site/entries/' . $entry->id . '/approve', [
            'expected_version' => 2,
        ])->assertOk()->assertJsonPath('data.status', 'approved');

        Storage::disk('local')->put('corporate-quarantine/media.jpg', 'changed after scan');

        $this->postJson('/api/admin/corporate-site/entries/' . $entry->id . '/publish', [
            'expected_version' => 3,
        ])->assertUnprocessable();

        $this->assertDatabaseHas('corporate_site_entries', [
            'id' => $entry->id,
            'status' => 'approved',
            'version' => 3,
        ]);
    }

    public function test_published_media_is_not_served_if_file_changes_after_publication(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('corporate-quarantine/published.jpg', 'tampered bytes');
        $entry = CorporateSiteEntry::query()->create([
            'entry_type' => 'media',
            'slug_am' => 'published-media-am',
            'slug_en' => 'published-media-en',
            'translations' => [
                'am' => ['title' => 'የታተመ ሚዲያ'],
                'en' => ['title' => 'Published media'],
            ],
            'asset_path' => 'corporate-quarantine/published.jpg',
            'asset_mime' => 'image/jpeg',
            'asset_size' => strlen('tampered bytes'),
            'payload' => [
                'scan_status' => 'clean',
                'scan_signature' => base64_encode(str_repeat('s', SODIUM_CRYPTO_SIGN_BYTES)),
                'scan_sha256' => hash('sha256', 'original signed bytes'),
            ],
        ]);
        $entry->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

        $this->get('/api/public/site/media/' . $entry->public_id . '/asset')->assertNotFound();
    }

    public function test_published_media_requires_a_clean_cryptographically_verified_verdict(): void
    {
        Storage::fake('local');
        $contents = 'published media bytes';
        Storage::disk('local')->put('corporate-quarantine/verified.jpg', $contents);
        $keys = $this->scannerKeyPair();
        $author = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $entry = CorporateSiteEntry::query()->create([
            'entry_type' => 'media',
            'slug_am' => 'verified-media-am',
            'slug_en' => 'verified-media-en',
            'translations' => [
                'am' => ['title' => 'የተረጋገጠ ሚዲያ'],
                'en' => ['title' => 'Verified media'],
            ],
            'asset_path' => 'corporate-quarantine/verified.jpg',
            'asset_mime' => 'image/jpeg',
            'asset_size' => strlen($contents),
            'created_by' => $author->id,
            'payload' => [],
        ]);
        $digest = hash('sha256', $contents);
        $signature = $this->signedScannerSignature('clean', $entry->public_id, $contents, $keys['secret']);
        config(['services.corporate_media_scanner.public_key' => base64_encode($keys['public'])]);
        $entry->forceFill([
            'status' => 'published',
            'published_at' => now()->subMinute(),
            'payload' => [
                'scan_status' => 'clean',
                'scan_signature' => $signature,
                'scan_sha256' => $digest,
            ],
        ])->save();

        $this->get('/api/public/site/media/' . $entry->public_id . '/asset')->assertOk();

        $entry->forceFill(['payload' => [
            'scan_status' => 'clean',
            'scan_signature' => base64_encode(str_repeat(chr(0), SODIUM_CRYPTO_SIGN_BYTES)),
            'scan_sha256' => $digest,
        ]])->save();
        $this->get('/api/public/site/media/' . $entry->public_id . '/asset')->assertNotFound();

        $infectedSignature = $this->signedScannerSignature('infected', $entry->public_id, $contents, $keys['secret']);
        $entry->forceFill(['payload' => [
            'scan_status' => 'infected',
            'scan_signature' => $infectedSignature,
            'scan_sha256' => $digest,
        ]])->save();
        $this->get('/api/public/site/media/' . $entry->public_id . '/asset')->assertNotFound();
    }

    public function test_media_scan_metadata_cannot_be_forged_through_admin_update(): void
    {
        $author = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $reviewer = $this->corporateSiteReviewer();
        $entry = CorporateSiteEntry::query()->create([
            'entry_type' => 'media',
            'slug_am' => 'media-am',
            'slug_en' => 'media-en',
            'translations' => [
                'am' => ['title' => 'የሚዲያ ፋይል'],
                'en' => ['title' => 'Media file'],
            ],
            'asset_path' => 'corporate-quarantine/media.jpg',
            'asset_mime' => 'image/jpeg',
            'asset_size' => 10,
            'created_by' => $author->id,
            'payload' => ['quarantine' => true, 'scan_status' => 'pending'],
        ]);
        Sanctum::actingAs($reviewer);

        $this->putJson('/api/admin/corporate-site/entries/' . $entry->id, [
            'expected_version' => 1,
            'payload' => [
                'quarantine' => false,
                'scan_status' => 'clean',
                'scan_signature' => 'forged',
                'scan_sha256' => str_repeat('a', 64),
            ],
        ])->assertUnprocessable();

        $this->assertDatabaseHas('corporate_site_entries', [
            'id' => $entry->id,
            'version' => 1,
            'status' => 'draft',
        ]);
    }

    public function test_generic_admin_entry_creation_cannot_create_media_without_quarantine_upload(): void
    {
        Sanctum::actingAs($this->corporateSiteReviewer());

        $this->postJson('/api/admin/corporate-site/entries', [
            'entry_type' => 'media',
            'translations' => [
                'am' => ['title' => 'የሚዲያ ፋይል'],
                'en' => ['title' => 'Media file'],
            ],
            'payload' => ['scan_status' => 'clean'],
        ])->assertUnprocessable();
    }

    public function test_public_media_payload_does_not_expose_private_scanner_metadata(): void
    {
        $entry = CorporateSiteEntry::query()->create([
            'entry_type' => 'media',
            'slug_am' => 'public-media-am',
            'slug_en' => 'public-media-en',
            'translations' => [
                'am' => ['title' => 'ይፋዊ ሚዲያ'],
                'en' => ['title' => 'Public media'],
            ],
            'payload' => [
                'category' => 'gallery',
                'quarantine' => false,
                'scan_status' => 'clean',
                'scan_signature' => 'private-signature',
                'scan_sha256' => str_repeat('a', 64),
                'scanned_at' => now()->toIso8601String(),
            ],
        ]);
        $entry->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

        $this->getJson('/api/public/site/content/media?locale=en')
            ->assertOk()
            ->assertJsonPath('data.items.0.payload.category', 'gallery')
            ->assertJsonMissingPath('data.items.0.payload.quarantine')
            ->assertJsonMissingPath('data.items.0.payload.scan_status')
            ->assertJsonMissingPath('data.items.0.payload.scan_signature')
            ->assertJsonMissingPath('data.items.0.payload.scan_sha256')
            ->assertJsonMissingPath('data.items.0.payload.scanned_at');
    }

    public function test_public_page_hides_disabled_sections_but_preserves_community_responsibility(): void
    {
        $page = CorporateSitePage::query()->create([
            'page_key' => 'section-visibility-test',
            'slug_am' => 'section-visibility-am',
            'slug_en' => 'section-visibility-en',
            'translations' => [
                'am' => ['title' => 'የክፍል ታይነት'],
                'en' => ['title' => 'Section visibility'],
            ],
            'sections' => [
                [
                    'id' => 'hidden-section',
                    'type' => 'text',
                    'content' => [
                        'visible' => false,
                        'am' => ['title' => 'የተደበቀ'],
                        'en' => ['title' => 'Hidden section'],
                    ],
                ],
                [
                    'id' => 'community-responsibility',
                    'type' => 'community_responsibility',
                    'content' => [
                        'visible' => false,
                        'am' => ['title' => 'ማኅበረሰባዊ ኃላፊነት'],
                        'en' => ['title' => 'Community Responsibility'],
                    ],
                ],
            ],
        ]);
        $page->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

        $this->getJson('/api/public/site/pages/en/section-visibility-en')
            ->assertOk()
            ->assertJsonCount(1, 'data.sections')
            ->assertJsonPath('data.sections.0.id', 'community-responsibility');
    }

    public function test_owner_supplied_governance_roster_is_seeded_as_a_private_draft(): void
    {
        app(CorporateSiteBaselineSeeder::class)->run();

        $page = CorporateSitePage::query()->where('page_key', 'governance-roster')->firstOrFail();
        self::assertSame('draft', $page->status);
        self::assertNull($page->published_at);
        self::assertSame('Leadership and Committees', $page->translations['en']['title']);

        $sections = collect($page->sections);
        self::assertCount(5, $sections);

        $board = $sections->first(fn (array $section): bool => ($section['content']['en']['title'] ?? null) === 'Board of Directors · Term 1');
        self::assertCount(7, $board['content']['en']['items'] ?? []);
        self::assertSame('Yohannes Giche', $board['content']['en']['items'][0]['title'] ?? null);
        self::assertSame('Board Member and CFO', $board['content']['en']['items'][5]['body'] ?? null);
        self::assertStringContainsString('Hidar 12, 2016 E.C.', $board['content']['en']['body'] ?? '');

        $election = $sections->first(fn (array $section): bool => ($section['content']['en']['title'] ?? null) === 'Election Committee · Term 1');
        self::assertCount(5, $election['content']['en']['items'] ?? []);
        self::assertStringContainsString('Nehase 01, 2018 E.C.', $election['content']['en']['body'] ?? '');

        $ceo = $sections->first(fn (array $section): bool => ($section['content']['en']['title'] ?? null) === 'Chief Executive Officer');
        self::assertStringContainsString('Akefa Ayele', $ceo['content']['en']['body'] ?? '');

        $procurement = $sections->first(fn (array $section): bool => ($section['content']['en']['title'] ?? null) === 'Procurement and Sales Committee');
        self::assertCount(4, $procurement['content']['en']['items'] ?? []);
        $control = $sections->first(fn (array $section): bool => ($section['content']['en']['title'] ?? null) === 'Control Committee');
        self::assertCount(2, $control['content']['en']['items'] ?? []);

        $this->getJson('/api/public/site/pages/en/leadership-and-committees')->assertNotFound();
    }

    public function test_corporate_site_baseline_seeder_inserts_bilingual_drafts_without_overwriting_existing_pages(): void
    {
        $existing = CorporateSitePage::query()->create([
            'page_key' => 'about',
            'slug_am' => 'existing-about-am',
            'slug_en' => 'existing-about-en',
            'translations' => [
                'am' => ['title' => 'Existing owner edit'],
                'en' => ['title' => 'Existing owner edit'],
            ],
        ]);

        app(CorporateSiteBaselineSeeder::class)->run();

        $this->assertDatabaseHas('corporate_site_pages', [
            'page_key' => 'home',
            'status' => 'draft',
            'version' => 1,
            'is_enabled' => 1,
        ]);
        $this->assertDatabaseHas('corporate_site_pages', [
            'page_key' => 'vision-mission-values',
            'status' => 'draft',
        ]);
        $this->assertDatabaseHas('corporate_site_pages', [
            'page_key' => 'public-disclosures',
            'status' => 'draft',
        ]);

        $existing->refresh();
        self::assertSame('Existing owner edit', $existing->translations['am']['title']);
        self::assertSame('draft', $existing->status);

        $home = CorporateSitePage::query()->where('page_key', 'home')->firstOrFail();
        self::assertTrue(\App\Services\CorporateSite\CorporateHomeInvariant::hasRequiredCommunityResponsibilitySection($home->sections));
        $community = collect($home->sections)->first(fn (array $section): bool => ($section['type'] ?? null) === 'community_responsibility');
        self::assertCount(4, $community['content']['am']['items'] ?? []);
        self::assertCount(4, $community['content']['en']['items'] ?? []);

        $businessAreas = collect($home->sections)->first(fn (array $section): bool => ($section['type'] ?? null) === 'business_areas');
        self::assertSame('የግብርና ዘርፍ', $businessAreas['content']['am']['items'][0]['title'] ?? null);
        self::assertSame('Agriculture', $businessAreas['content']['en']['items'][0]['title'] ?? null);

        foreach (CorporateSitePage::query()->get() as $seededPage) {
            $amharicCopy = json_encode([
                $seededPage->translations['am'] ?? [],
                collect($seededPage->sections ?? [])->map(fn (array $section): array => $section['content']['am'] ?? [])->all(),
                $seededPage->seo['am'] ?? [],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            self::assertStringNotContainsString('ኩባንያ', $amharicCopy);
        }

        $homepageEnglish = json_encode([
            $home->translations['en'] ?? [],
            collect($home->sections)->map(fn (array $section): array => $section['content']['en'] ?? [])->all(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Share Company’s bylaws', $homepageEnglish);
        self::assertStringContainsString('do not establish that every listed activity is currently operational', $homepageEnglish);

        self::assertSame('draft', $home->status);
        $this->getJson('/api/public/site/home?locale=am')->assertJsonPath('data', null);
    }

    public function test_page_visibility_lifecycle_is_version_checked_audited_and_controls_public_access(): void
    {
        $reviewer = $this->corporateSiteReviewer();
        $page = CorporateSitePage::query()->create([
            'page_key' => 'visibility-test-page',
            'slug_am' => 'visibility-test-am',
            'slug_en' => 'visibility-test-en',
            'translations' => [
                'am' => ['title' => 'የታይነት ሙከራ'],
                'en' => ['title' => 'Visibility test'],
            ],
        ]);
        $page->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

        Sanctum::actingAs($reviewer);
        $this->postJson('/api/admin/corporate-site/pages/' . $page->id . '/lifecycle', [
            'expected_version' => 1,
            'action' => 'disable',
        ])->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.is_enabled', false);

        $this->getJson('/api/public/site/pages/en/visibility-test-en')->assertNotFound();

        $this->postJson('/api/admin/corporate-site/pages/' . $page->id . '/lifecycle', [
            'expected_version' => 1,
            'action' => 'enable',
        ])->assertStatus(409);

        $this->postJson('/api/admin/corporate-site/pages/' . $page->id . '/lifecycle', [
            'expected_version' => 2,
            'action' => 'enable',
        ])->assertOk()->assertJsonPath('data.version', 3)->assertJsonPath('data.is_enabled', true);

        $this->getJson('/api/public/site/pages/en/visibility-test-en')->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'corporate_site_page.disable',
            'resource_type' => 'corporate_site_page',
            'resource_id' => (string) $page->id,
        ]);
    }

    public function test_entry_archive_restore_and_soft_delete_require_current_version_and_are_audited(): void
    {
        $reviewer = $this->corporateSiteReviewer();
        $entry = CorporateSiteEntry::query()->create([
            'entry_type' => 'news',
            'slug_am' => 'lifecycle-news-am',
            'slug_en' => 'lifecycle-news-en',
            'translations' => [
                'am' => ['title' => 'የሕይወት ዑደት ዜና'],
                'en' => ['title' => 'Lifecycle news'],
            ],
        ]);
        $entry->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

        Sanctum::actingAs($reviewer);
        $this->postJson('/api/admin/corporate-site/entries/' . $entry->id . '/lifecycle', [
            'expected_version' => 1,
            'action' => 'archive',
        ])->assertOk()->assertJsonPath('data.status', 'archived')->assertJsonPath('data.version', 2);
        $this->getJson('/api/public/site/content/news/lifecycle-news-en?locale=en')->assertNotFound();

        $this->postJson('/api/admin/corporate-site/entries/' . $entry->id . '/lifecycle', [
            'expected_version' => 2,
            'action' => 'restore',
        ])->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.version', 3);

        $this->postJson('/api/admin/corporate-site/entries/' . $entry->id . '/lifecycle', [
            'expected_version' => 3,
            'action' => 'archive',
        ])->assertOk()->assertJsonPath('data.version', 4);

        $this->postJson('/api/admin/corporate-site/entries/' . $entry->id . '/lifecycle', [
            'expected_version' => 4,
            'action' => 'delete',
        ])->assertOk()->assertJsonPath('data.version', 5);

        $this->assertSoftDeleted('corporate_site_entries', ['id' => $entry->id]);
        $this->getJson('/api/public/site/content/news/lifecycle-news-en?locale=en')->assertNotFound();

        $this->postJson('/api/admin/corporate-site/entries/' . $entry->id . '/lifecycle', [
            'expected_version' => 5,
            'action' => 'restore',
        ])->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.version', 6);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'corporate_site_entry.delete',
            'resource_type' => 'corporate_site_entry',
            'resource_id' => (string) $entry->id,
        ]);
    }

    public function test_lifecycle_routes_require_corporate_content_permission(): void
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $page = CorporateSitePage::query()->create([
            'page_key' => 'permission-test-page',
            'slug_am' => 'permission-test-am',
            'slug_en' => 'permission-test-en',
            'translations' => ['am' => ['title' => 'ሙከራ'], 'en' => ['title' => 'Test']],
        ]);

        Sanctum::actingAs($user);
        $this->postJson('/api/admin/corporate-site/pages/' . $page->id . '/lifecycle', [
            'expected_version' => 1,
            'action' => 'disable',
        ])->assertForbidden();
    }

    private function corporateSiteReviewer(): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'public-content.review'],
            [
                'name_am' => 'ይፋዊ ይዘት መገምገምና ማተም',
                'name_en' => 'Review and publish public content',
                'scope' => 'global',
                'is_active' => true,
            ],
        );
        $user->permissions()->attach($permission->id);

        return $user;
    }

    /**
     * Deterministic test-only Ed25519 key material. Never use this key in production.
     */

    private function scannerKeyPair(): array
    {
        $keyPair = sodium_crypto_sign_seed_keypair(str_repeat('a', SODIUM_CRYPTO_SIGN_SEEDBYTES));

        return [
            'public' => sodium_crypto_sign_publickey($keyPair),
            'secret' => sodium_crypto_sign_secretkey($keyPair),
        ];
    }

    private function signedScannerSignature(string $status, string $reference, string $contents, string $secretKey): string
    {
        $message = implode("\n", [
            'ARNA-CORPORATE-MEDIA-SCAN-V1',
            $status,
            $reference,
            hash('sha256', $contents),
        ]);

        return base64_encode(sodium_crypto_sign_detached($message, $secretKey));
    }


    public function test_latest_page_editor_cannot_approve_their_own_version(): void
    {
        $author = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $editor = $this->corporateSiteReviewer();
        $page = CorporateSitePage::query()->create([
            'page_key' => 'reviewer-separation-page',
            'slug_am' => 'reviewer-separation-am',
            'slug_en' => 'reviewer-separation-en',
            'translations' => [
                'am' => ['title' => 'የሙከራ ገጽ'],
                'en' => ['title' => 'Test page'],
            ],
            'created_by' => $author->id,
            'updated_by' => $editor->id,
        ]);

        Sanctum::actingAs($editor);
        $this->postJson('/api/admin/corporate-site/pages/' . $page->id . '/approve', [
            'expected_version' => $page->version,
        ])->assertForbidden();
    }

    public function test_latest_entry_editor_cannot_review_their_own_version(): void
    {
        $author = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $editor = $this->corporateSiteReviewer();
        $entry = CorporateSiteEntry::query()->create([
            'entry_type' => 'news',
            'slug_am' => 'reviewer-separation-entry-am',
            'slug_en' => 'reviewer-separation-entry-en',
            'translations' => [
                'am' => ['title' => 'ዜና'],
                'en' => ['title' => 'News'],
            ],
            'created_by' => $author->id,
            'updated_by' => $editor->id,
        ]);

        Sanctum::actingAs($editor);
        $this->postJson('/api/admin/corporate-site/entries/' . $entry->id . '/approve', [
            'expected_version' => $entry->version,
        ])->assertForbidden();
    }


    public function test_public_home_preserves_bilingual_structured_metric_and_map_widgets(): void
    {
        $page = CorporateSitePage::query()->create([
            'page_key' => 'home',
            'slug_am' => 'ber',
            'slug_en' => 'home',
            'translations' => [
                'am' => ['title' => 'ማሌ ዓርና', 'summary' => 'የማኅበሩ ይፋዊ ድረ ገጽ'],
                'en' => ['title' => 'Maale Arna', 'summary' => 'Official corporate website'],
            ],
            'sections' => [
                [
                    'type' => 'community_responsibility',
                    'content' => [
                        'am' => ['title' => 'ማኅበረሰባዊ ኃላፊነት', 'items' => [['kind' => 'priority', 'title' => 'ትምህርት']]],
                        'en' => ['title' => 'Community Responsibility', 'items' => [['kind' => 'priority', 'title' => 'Education']]],
                    ],
                ],
                [
                    'type' => 'metric_grid',
                    'content' => [
                        'visible' => true,
                        'am' => ['title' => 'የማኅበሩ መረጃ', 'items' => [['label' => 'የመለያ አይነት', 'value' => 'አክሲዮን ማኅበር']]],
                        'en' => ['title' => 'Corporate facts', 'items' => [['label' => 'Entity type', 'value' => 'Share Company']]],
                    ],
                ],
                [
                    'type' => 'location_map',
                    'content' => [
                        'visible' => true,
                        'am' => ['title' => 'መገኛ', 'items' => [['title' => 'ዋና መሥሪያ ቤት', 'location' => 'ኮይቤ', 'latitude' => 6.2, 'longitude' => 36.8]]],
                        'en' => ['title' => 'Location', 'items' => [['title' => 'Head office', 'location' => 'Koybe', 'latitude' => 6.2, 'longitude' => 36.8]]],
                    ],
                ],
            ],
        ]);
        $page->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

        $this->getJson('/api/public/site/home?locale=en')
            ->assertOk()
            ->assertJsonPath('data.sections.1.type', 'metric_grid')
            ->assertJsonPath('data.sections.1.content.en.items.0.label', 'Entity type')
            ->assertJsonPath('data.sections.1.content.en.items.0.value', 'Share Company')
            ->assertJsonPath('data.sections.2.type', 'location_map')
            ->assertJsonPath('data.sections.2.content.en.items.0.latitude', 6.2)
            ->assertJsonPath('data.sections.2.content.en.items.0.longitude', 36.8);

        $this->getJson('/api/public/site/home?locale=am')
            ->assertOk()
            ->assertJsonPath('data.sections.1.content.am.items.0.value', 'አክሲዮን ማኅበር')
            ->assertJsonPath('data.sections.2.content.am.items.0.location', 'ኮይቤ');
    }

    public function test_public_blog_collection_and_media_mime_metadata_are_available_after_publication(): void
    {
        $blog = CorporateSiteEntry::query()->create([
            'entry_type' => 'blog',
            'slug_am' => 'blog-test',
            'slug_en' => 'blog-test-en',
            'translations' => [
                'am' => ['title' => 'የብሎግ ሙከራ', 'body' => 'የአማርኛ ጽሑፍ'],
                'en' => ['title' => 'Blog test', 'body' => 'English article'],
            ],
        ]);
        $blog->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

        $media = CorporateSiteEntry::query()->create([
            'entry_type' => 'media',
            'slug_am' => 'video-test',
            'slug_en' => 'video-test-en',
            'translations' => [
                'am' => ['title' => 'የቪዲዮ ሙከራ'],
                'en' => ['title' => 'Video test'],
            ],
            'asset_path' => 'corporate-approved/video-test.mp4',
            'asset_mime' => 'video/mp4',
        ]);
        $media->forceFill(['status' => 'published', 'published_at' => now()])->save();

        $this->getJson('/api/public/site/content/blog?locale=en')
            ->assertOk()
            ->assertJsonPath('data.items.0.type', 'blog')
            ->assertJsonPath('data.items.0.title', 'Blog test');

        $this->getJson('/api/public/site/content/media?locale=en')
            ->assertOk()
            ->assertJsonPath('data.items.0.asset_mime', 'video/mp4');
    }


    public function test_public_content_detail_route_accepts_blog_entries(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/public/site/content/blog/example-post', 'GET'));
        $this->assertSame('api.public.site.content.show', $route->getName());
    }

    public function test_baseline_corporate_pages_are_insert_only_and_remain_drafts(): void
    {
        $existingPage = CorporateSitePage::query()->create([
            'page_key' => 'about',
            'slug_am' => 'custom-about',
            'slug_en' => 'custom-about',
            'translations' => ['am' => ['title' => 'Admin-owned'], 'en' => ['title' => 'Admin-owned']],
            'sections' => [],
        ]);
        // Use a direct persisted fixture: the model intentionally forces new pages to draft.
        \\Illuminate\\Support\\Facades\\DB::table('corporate_site_pages')
            ->where('id', $existingPage->id)
            ->update(['status' => 'published', 'published_at' => now()]);

        $seeder = new CorporateSiteBaselineSeeder();
        $seeder->run();
        $seeder->run();

        $this->assertSame(9, CorporateSitePage::query()->count());
        $page = CorporateSitePage::query()->where('page_key', 'about')->firstOrFail();
        $this->assertSame('Admin-owned', $page->translations['en']['title']);
        $this->assertSame('published', $page->status);
        $this->assertSame(8, CorporateSitePage::query()->where('status', 'draft')->count());
    }

    public function test_media_scanner_rejects_missing_trusted_configuration_without_scanning(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('quarantine/test.bin', 'test-content');
        config([
            'services.corporate_media_scanner.url' => null,
            'services.corporate_media_scanner.token' => null,
            'services.corporate_media_scanner.public_key' => null,
        ]);

        try {
            app(CorporateMediaScanner::class)->scan('quarantine/test.bin', 'media-reference');
            $this->fail('The media scanner must fail closed when trusted configuration is missing.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('trusted HTTPS media scanner', $exception->getMessage());
        }
    }

}
