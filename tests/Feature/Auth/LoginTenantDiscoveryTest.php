<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Database\Seeders\Data\TenantProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class LoginTenantDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_login_context_returns_only_the_active_main_tenant_identity(): void
    {
        $main = Tenant::query()->where('slug', 'main')->firstOrFail();
        Tenant::query()->create([
            'slug' => 'secondary',
            'name_am' => 'ሁለተኛ',
            'name_en' => 'Secondary',
            'domain' => 'secondary.example.test',
            'settings' => ['internal' => true],
            'is_active' => true,
        ]);

        $this->getJson('/api/login/tenant')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $main->id)
            ->assertJsonPath('data.slug', 'main')
            ->assertJsonPath('data.name_am', $main->name_am)
            ->assertJsonPath('data.name_en', $main->name_en)
            ->assertJsonMissingPath('data.settings')
            ->assertJsonMissingPath('data.domain')
            ->assertJsonMissingPath('data.is_active');
    }

    public function test_login_context_fails_closed_when_the_active_main_tenant_is_unavailable(): void
    {
        Tenant::query()->create([
            'slug' => 'secondary',
            'name_am' => 'ሁለተኛ',
            'name_en' => 'Secondary',
            'domain' => 'secondary.example.test',
            'settings' => [],
            'is_active' => true,
        ]);

        $this->getJson('/api/login/tenant')
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'AUTH_LOGIN_TENANT_UNAVAILABLE');

        $main = Tenant::query()->where('slug', 'main')->firstOrFail();
        $main->forceFill(['is_active' => false])->save();

        $this->getJson('/api/login/tenant')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'AUTH_LOGIN_TENANT_UNAVAILABLE');
    }
}
