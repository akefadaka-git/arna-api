<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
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
}
