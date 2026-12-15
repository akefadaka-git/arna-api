<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class AccountSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_summary_requires_authentication(): void
    {
        $this->getJson('/api/account/summary')->assertUnauthorized();
    }

    public function test_account_summary_returns_only_the_minimal_masked_identity_read_model(): void
    {
        $user = User::factory()->create([
            'first_name_en' => 'Akefa',
            'father_name_en' => 'Ayele',
            'grandfather_name_en' => 'Daka',
            'email' => 'akefa@example.com',
            'phone' => '+251911123456',
            'email_verified_at' => null,
            'locale' => 'en',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/account/summary')
            ->assertOk();

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);

        $response->assertJsonPath('data.account.user_id', $user->id)
            ->assertJsonPath('data.account.display_name', 'Akefa Ayele Daka')
            ->assertJsonPath('data.account.email', 'a•••@example.com')
            ->assertJsonPath('data.account.email_verified', false)
            ->assertJsonPath('data.account.phone', '••••56')
            ->assertJsonPath('data.account.phone_verified', false)
            ->assertJsonPath('data.account.avatar', null)
            ->assertJsonPath('data.account.active_tenant', null)
            ->assertJsonPath('data.account.account_status', 'active')
            ->assertJsonPath('data.account.locale', 'en')
            ->assertJsonMissingPath('data.account.permissions')
            ->assertJsonMissingPath('data.account.roles')
            ->assertJsonMissingPath('data.account.memberships')
            ->assertJsonMissingPath('data.account.avatar_path');

        $account = $response->json('data.account');
        $this->assertSame([
            'user_id',
            'display_name',
            'avatar',
            'email',
            'email_verified',
            'phone',
            'phone_verified',
            'active_tenant',
            'account_status',
            'locale',
        ], array_keys($account));
        $this->assertStringNotContainsString('akefa@example.com', json_encode($account, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('+251911123456', json_encode($account, JSON_THROW_ON_ERROR));
    }

    public function test_account_summary_uses_locale_aware_names_and_safe_active_tenant_membership(): void
    {
        $tenant = Tenant::factory()->create([
            'name_am' => 'ማሌ ዓርና',
            'name_en' => 'Maale Arna',
            'slug' => 'maale-arna',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'first_name_am' => 'አከፋ',
            'father_name_am' => 'አየለ',
            'grandfather_name_am' => 'ዳካ',
            'first_name_en' => 'Akefa',
            'father_name_en' => 'Ayele',
            'grandfather_name_en' => 'Daka',
            'locale' => 'am',
            'default_tenant_id' => $tenant->id,
        ]);

        DB::table('tenant_memberships')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'status' => 'active',
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/account/summary')
            ->assertOk()
            ->assertJsonPath('data.account.display_name', 'አከፋ አየለ ዳካ')
            ->assertJsonPath('data.account.active_tenant.id', $tenant->id)
            ->assertJsonPath('data.account.active_tenant.name', 'ማሌ ዓርና')
            ->assertJsonPath('data.account.active_tenant.slug', 'maale-arna');
    }

    public function test_account_summary_does_not_disclose_default_tenant_without_active_membership(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['default_tenant_id' => $tenant->id]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/account/summary')
            ->assertOk()
            ->assertJsonPath('data.account.active_tenant', null);
    }

    public function test_account_summary_avatar_is_a_short_lived_safe_url_not_a_storage_path(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $path = 'account-avatars/'.$user->id.'/private-avatar.webp';
        Storage::disk('local')->put($path, 'fake-image');
        $user->forceFill(['avatar_path' => $path])->save();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/account/summary')
            ->assertOk()
            ->assertJsonMissingPath('data.account.avatar_path');

        $avatar = $response->json('data.account.avatar');
        $this->assertIsArray($avatar);
        $this->assertArrayHasKey('url', $avatar);
        $this->assertStringContainsString('/api/account/avatar/'.$user->id, $avatar['url']);
        $this->assertStringNotContainsString($path, json_encode($avatar, JSON_THROW_ON_ERROR));
    }

    public function test_account_summary_is_scoped_to_the_authenticated_principal(): void
    {
        $owner = User::factory()->create(['first_name_en' => 'Owner', 'email' => 'owner@example.com']);
        $other = User::factory()->create(['first_name_en' => 'Other', 'email' => 'other@example.com']);

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/account/summary')
            ->assertOk()
            ->assertJsonPath('data.account.user_id', $other->id)
            ->assertJsonMissing(['user_id' => $owner->id]);
    }
}
