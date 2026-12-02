<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\PublicContent\Models\CorporateSiteLayout;
use Tests\TestCase;

final class CorporateSiteLayoutTest extends TestCase
{
    use RefreshDatabase;

    private function reviewer(): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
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
        $this->grantAdminApplicationAccess($user);

        return $user;
    }


    private function grantAdminApplicationAccess(User $user): void
    {
        \MaaleArna\Arna\Core\Authorization\Models\PlatformApplication::query()->firstOrCreate(
            ['slug' => 'admin'],
            ['name_am' => 'አስተዳደር', 'name_en' => 'Administration', 'domain' => 'admin.maalearna.com.et', 'is_active' => true],
        );
        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'app.admin.access'],
            ['name_am' => 'የአስተዳደር መዳረሻ', 'name_en' => 'Administration application access', 'scope' => 'global', 'is_active' => true],
        );
        $user->permissions()->syncWithoutDetaching([$permission->id]);
    }

    private function config(): array
    {
        return [
            'schema_version' => 1,
            'header' => [
                'sticky' => true,
                'show_brand' => true,
                'show_locale_switcher' => true,
                'show_search' => false,
                'navigation' => [[
                    'id' => 'home',
                    'label' => ['am' => 'መነሻ', 'en' => 'Home'],
                    'href' => '/',
                    'visible' => true,
                ]],
            ],
            'sidebar' => ['enabled' => false, 'position' => 'start', 'width' => 'normal', 'groups' => []],
            'footer' => [
                'columns' => [],
                'show_contact' => true,
                'show_social' => false,
                'copyright' => ['am' => 'መብቱ በሕግ የተጠበቀ ነው', 'en' => 'All rights reserved'],
            ],
            'theme' => ['content_width' => 'wide', 'density' => 'comfortable', 'radius' => 'medium'],
            'components' => [['id' => 'hero-1', 'type' => 'hero', 'visible' => true]],
            'page_templates' => [],
        ];
    }

    public function test_public_layout_returns_only_the_published_snapshot(): void
    {
        CorporateSiteLayout::query()->create([
            'site_key' => 'public',
            'draft_config' => $this->config(),
            'version' => 1,
            'status' => 'draft',
        ]);

        $this->getJson('/api/public/site/layout?locale=en')
            ->assertOk()
            ->assertJsonPath('data', null);

        $layout = CorporateSiteLayout::query()->firstOrFail();
        $layout->forceFill([
            'published_config' => $this->config(),
            'published_version' => 1,
            'published_at' => now(),
            'status' => 'published',
        ])->save();

        $this->getJson('/api/public/site/layout?locale=en')
            ->assertOk()
            ->assertJsonPath('data.locale', 'en')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.config.header.navigation.0.label.en', 'Home')
            ->assertJsonMissingPath('data.draft_config');
    }

    public function test_layout_draft_save_is_version_checked_and_audited(): void
    {
        Sanctum::actingAs($this->reviewer());

        $this->getJson('/api/admin/corporate-site/layout')
            ->assertOk()
            ->assertJsonPath('data.version', 0);

        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 0,
            'config' => $this->config(),
        ])->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.status', 'draft');

        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 0,
            'config' => $this->config(),
        ])->assertStatus(409);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'corporate_site_layout.saved',
            'resource_type' => 'corporate_site_layout',
        ]);
    }

    public function test_layout_requires_independent_approval_and_approval_before_publication(): void
    {
        $author = $this->reviewer();
        $reviewer = $this->reviewer();
        Sanctum::actingAs($author);

        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 0,
            'config' => $this->config(),
        ])->assertOk()->assertJsonPath('data.version', 1);

        $this->postJson('/api/admin/corporate-site/layout/approve', [
            'expected_version' => 1,
        ])->assertForbidden();

        $this->postJson('/api/admin/corporate-site/layout/publish', [
            'expected_version' => 1,
        ])->assertUnprocessable();

        Sanctum::actingAs($reviewer);
        $this->postJson('/api/admin/corporate-site/layout/approve', [
            'expected_version' => 1,
        ])->assertOk()->assertJsonPath('data.status', 'approved');

        $this->postJson('/api/admin/corporate-site/layout/publish', [
            'expected_version' => 1,
        ])->assertOk()->assertJsonPath('data.published_version', 1)->assertJsonPath('data.status', 'published');

        $this->getJson('/api/public/site/layout?locale=am')
            ->assertOk()
            ->assertJsonPath('data.version', 1);
    }

    public function test_edit_after_approval_invalidates_approval_and_cannot_be_published(): void
    {
        $author = $this->reviewer();
        $reviewer = $this->reviewer();
        Sanctum::actingAs($author);
        $this->putJson('/api/admin/corporate-site/layout', ['expected_version' => 0, 'config' => $this->config()])->assertOk();

        Sanctum::actingAs($reviewer);
        $this->postJson('/api/admin/corporate-site/layout/approve', ['expected_version' => 1])->assertOk();

        Sanctum::actingAs($author);
        $changed = $this->config();
        $changed['header']['sticky'] = false;
        $this->putJson('/api/admin/corporate-site/layout', ['expected_version' => 1, 'config' => $changed])
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.status', 'draft');

        Sanctum::actingAs($reviewer);
        $this->postJson('/api/admin/corporate-site/layout/publish', ['expected_version' => 2])->assertUnprocessable();
    }

    public function test_layout_rejects_unsafe_links_and_unapproved_component_types(): void
    {
        Sanctum::actingAs($this->reviewer());
        $unsafe = $this->config();
        $unsafe['header']['navigation'][0]['href'] = 'javascript:alert(1)';
        $this->putJson('/api/admin/corporate-site/layout', ['expected_version' => 0, 'config' => $unsafe])->assertUnprocessable();

        $unsafe = $this->config();
        $unsafe['components'][0]['type'] = 'raw_html';
        $this->putJson('/api/admin/corporate-site/layout', ['expected_version' => 0, 'config' => $unsafe])->assertUnprocessable();

        $unsafe = $this->config();
        $unsafe['components'][0]['content'] = ['en' => ['cta_url' => 'javascript:alert(1)']];
        $this->putJson('/api/admin/corporate-site/layout', ['expected_version' => 0, 'config' => $unsafe])->assertUnprocessable();

        $invalidTemplate = $this->config();
        $invalidTemplate['page_templates'] = ['/' => ['missing-component']];
        $this->putJson('/api/admin/corporate-site/layout', ['expected_version' => 0, 'config' => $invalidTemplate])->assertUnprocessable();
    }


    public function test_layout_accepts_only_registered_safe_reusable_block_types(): void
    {
        Sanctum::actingAs($this->reviewer());
        $config = $this->config();
        $config['components'] = [
            ['id' => 'quote-1', 'type' => 'quote', 'visible' => true, 'content' => ['am' => ['body' => 'የተረጋገጠ ጥቅስ'], 'en' => ['body' => 'Verified quotation']]],
            ['id' => 'notice-1', 'type' => 'notice', 'visible' => true, 'content' => ['am' => ['title' => 'ማስታወሻ'], 'en' => ['title' => 'Notice']]],
            ['id' => 'spacer-1', 'type' => 'spacer', 'visible' => true],
        ];

        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 0,
            'config' => $config,
        ])->assertOk()
            ->assertJsonPath('data.draft_config.components.0.type', 'quote')
            ->assertJsonPath('data.draft_config.components.1.type', 'notice')
            ->assertJsonPath('data.draft_config.components.2.type', 'spacer');

        $unsafe = $config;
        $unsafe['components'][0]['type'] = 'raw_html';
        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 1,
            'config' => $unsafe,
        ])->assertUnprocessable();
    }



    public function test_named_page_templates_can_be_reused_by_multiple_published_routes(): void
    {
        Sanctum::actingAs($this->reviewer());
        $config = $this->config();
        $config['components'] = [
            ['id' => 'hero-1', 'type' => 'hero', 'visible' => true],
            ['id' => 'quote-1', 'type' => 'quote', 'visible' => true],
        ];
        $config['template_library'] = ['corporate-standard' => ['hero-1', 'quote-1']];
        $config['page_template_assignments'] = [
            '/am/about' => 'corporate-standard',
            '/en/about' => 'corporate-standard',
        ];

        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 0,
            'config' => $config,
        ])->assertOk()
            ->assertJsonPath('data.draft_config.template_library.corporate-standard.0', 'hero-1')
            ->assertJsonPath('data.draft_config.page_template_assignments./am/about', 'corporate-standard')
            ->assertJsonPath('data.draft_config.page_template_assignments./en/about', 'corporate-standard');

        $invalid = $config;
        $invalid['page_template_assignments']['/am/contact'] = 'missing-template';
        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 1,
            'config' => $invalid,
        ])->assertUnprocessable();

        $invalid = $config;
        $invalid['template_library']['corporate-standard'][] = 'missing-component';
        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 1,
            'config' => $invalid,
        ])->assertUnprocessable();
    }


    public function test_reusable_template_ids_and_assigned_routes_must_be_safe_same_origin_identifiers(): void
    {
        Sanctum::actingAs($this->reviewer());

        $invalidId = $this->config();
        $invalidId['template_library'] = ['Uppercase Template' => ['hero-1']];
        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 0,
            'config' => $invalidId,
        ])->assertUnprocessable();

        $externalRoute = $this->config();
        $externalRoute['template_library'] = ['corporate-standard' => ['hero-1']];
        $externalRoute['page_template_assignments'] = ['//external.example/path' => 'corporate-standard'];
        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 0,
            'config' => $externalRoute,
        ])->assertUnprocessable();
    }

    public function test_layout_admin_endpoints_require_the_existing_corporate_content_permission(): void
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        Sanctum::actingAs($user);

        $this->getJson('/api/admin/corporate-site/layout')->assertForbidden();
        $this->getJson('/api/admin/corporate-site/layout/preview')->assertForbidden();
    }

    public function test_new_draft_keeps_the_previous_published_snapshot_public(): void
    {
        $author = $this->reviewer();
        $reviewer = $this->reviewer();
        Sanctum::actingAs($author);
        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 0,
            'config' => $this->config(),
        ])->assertOk();

        Sanctum::actingAs($reviewer);
        $this->postJson('/api/admin/corporate-site/layout/approve', ['expected_version' => 1])->assertOk();
        $this->postJson('/api/admin/corporate-site/layout/publish', ['expected_version' => 1])->assertOk();

        Sanctum::actingAs($author);
        $newDraft = $this->config();
        $newDraft['header']['sticky'] = false;
        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 1,
            'config' => $newDraft,
        ])->assertOk()->assertJsonPath('data.status', 'draft');

        $this->getJson('/api/public/site/layout?locale=en')
            ->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.config.header.sticky', true);
    }


    public function test_published_layout_history_can_be_restored_as_a_new_draft_without_changing_public_snapshot(): void
    {
        $author = $this->reviewer();
        $reviewer = $this->reviewer();
        Sanctum::actingAs($author);
        $this->putJson('/api/admin/corporate-site/layout', [
            'expected_version' => 0,
            'config' => $this->config(),
        ])->assertOk();

        Sanctum::actingAs($reviewer);
        $this->postJson('/api/admin/corporate-site/layout/approve', ['expected_version' => 1])->assertOk();
        $this->postJson('/api/admin/corporate-site/layout/publish', ['expected_version' => 1])->assertOk();

        Sanctum::actingAs($author);
        $second = $this->config();
        $second['header']['sticky'] = false;
        $this->putJson('/api/admin/corporate-site/layout', ['expected_version' => 1, 'config' => $second])->assertOk();

        Sanctum::actingAs($reviewer);
        $this->postJson('/api/admin/corporate-site/layout/approve', ['expected_version' => 2])->assertOk();
        $this->postJson('/api/admin/corporate-site/layout/publish', ['expected_version' => 2])->assertOk();

        $history = $this->getJson('/api/admin/corporate-site/layout/history')
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $revisionOne = collect($history->json('data'))->firstWhere('version', 1);
        self::assertNotNull($revisionOne);

        Sanctum::actingAs($author);
        $this->postJson('/api/admin/corporate-site/layout/restore', [
            'expected_version' => 2,
            'revision_id' => $revisionOne['id'],
        ])->assertOk()->assertJsonPath('data.version', 3)->assertJsonPath('data.status', 'draft');

        $this->getJson('/api/public/site/layout?locale=en')
            ->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.config.header.sticky', false);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'corporate_site_layout.revision_restored',
            'resource_type' => 'corporate_site_layout',
        ]);
    }

}
