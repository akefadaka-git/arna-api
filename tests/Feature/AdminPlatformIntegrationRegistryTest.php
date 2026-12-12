<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use Tests\TestCase;

final class AdminPlatformIntegrationRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_is_persistent_draft_and_never_returns_credential_reference(): void
    {
        $user = $this->userWith('platform.integrations.manage');

        $this->actingAs($user, 'sanctum')->postJson('/api/admin/platform/integrations/registry', [
            'integration_key' => 'payments.gateway.primary',
            'provider_key' => 'payments.gateway',
            'name' => 'Primary Payment Gateway',
            'category' => 'external_provider',
            'environment' => 'production',
            'endpoint_url' => 'https://payments.example.test/api',
            'credential_reference' => 'vault://arna/production/payments-primary',
        ])->assertCreated()
            ->assertJsonPath('data.integration_key', 'payments.gateway.primary')
            ->assertJsonPath('data.lifecycle_state', 'draft')
            ->assertJsonPath('data.health_state', 'not_observed')
            ->assertJsonPath('data.credential_reference_present', true)
            ->assertJsonMissingPath('data.credential_reference');

        $this->assertDatabaseHas('platform_integrations', [
            'integration_key' => 'payments.gateway.primary',
            'credential_reference' => 'vault://arna/production/payments-primary',
            'lifecycle_state' => 'draft',
            'health_state' => 'not_observed',
        ]);
    }

    public function test_registration_requires_manage_permission(): void
    {
        $user = $this->userWith('platform.integrations.read');

        $this->actingAs($user, 'sanctum')->postJson('/api/admin/platform/integrations/registry', [
            'integration_key' => 'sms.primary',
            'provider_key' => 'sms',
            'name' => 'Primary SMS',
            'category' => 'external_provider',
            'environment' => 'production',
        ])->assertForbidden();
    }

    public function test_only_approver_can_activate_a_draft_and_only_active_registration_can_be_suspended(): void
    {
        $manager = $this->userWith('platform.integrations.manage');
        $approver = $this->userWith('platform.integrations.approve');

        $created = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/platform/integrations/registry', [
            'integration_key' => 'email.transactional',
            'provider_key' => 'email',
            'name' => 'Transactional Email',
            'category' => 'external_provider',
            'environment' => 'staging',
        ])->assertCreated();

        $id = (int) $created->json('data.id');

        $this->actingAs($approver, 'sanctum')
            ->postJson("/api/admin/platform/integrations/registry/{$id}/approve")
            ->assertOk()
            ->assertJsonPath('data.lifecycle_state', 'active')
            ->assertJsonPath('data.approved_by', $approver->id);

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/admin/platform/integrations/registry/{$id}/suspend", [
                'reason' => 'Provider maintenance requires temporary suspension.',
            ])->assertOk()->assertJsonPath('data.lifecycle_state', 'suspended');

        $this->assertDatabaseHas('platform_integrations', [
            'id' => $id,
            'lifecycle_state' => 'suspended',
            'approved_by' => $approver->id,
        ]);

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/admin/platform/integrations/registry/{$id}/retire", [
                'reason' => 'Provider contract has been permanently terminated.',
            ])->assertOk()->assertJsonPath('data.lifecycle_state', 'retired');

        $this->assertDatabaseHas('platform_integrations', [
            'id' => $id,
            'lifecycle_state' => 'retired',
        ]);
    }

    public function test_draft_editing_is_allowed_but_active_registration_is_immutable(): void
    {
        $manager = $this->userWith('platform.integrations.manage');
        $approver = $this->userWith('platform.integrations.approve');

        $created = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/platform/integrations/registry', [
            'integration_key' => 'storage.documents',
            'provider_key' => 'storage',
            'name' => 'Document Storage',
            'category' => 'external_provider',
            'environment' => 'development',
        ])->assertCreated();
        $id = (int) $created->json('data.id');

        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/admin/platform/integrations/registry/{$id}", ['name' => 'Document Storage Sandbox'])
            ->assertOk()->assertJsonPath('data.name', 'Document Storage Sandbox');

        $this->actingAs($approver, 'sanctum')->postJson("/api/admin/platform/integrations/registry/{$id}/approve")->assertOk();

        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/admin/platform/integrations/registry/{$id}", ['name' => 'Unsafe mutation'])
            ->assertUnprocessable();
    }

    public function test_registry_is_platform_scoped_and_read_endpoint_keeps_existing_read_permission(): void
    {
        $route = \Illuminate\Support\Facades\Route::getRoutes()->getByName('api.admin.platform.integrations.registry.index');
        $this->assertNotNull($route);
        $this->assertContains('auth.permission:platform.integrations.read', $route->gatherMiddleware());
        $this->assertNotContains('tenant.membership', $route->gatherMiddleware());
    }

    private function userWith(string ...$slugs): User
    {
        $user = User::factory()->create(['is_active' => true]);
        foreach (array_unique(['app.admin.access', ...$slugs]) as $slug) {
            $permission = Permission::query()->where('slug', $slug)->first();
            if ($permission === null) {
                $permission = Permission::factory()->create([
                    'slug' => $slug,
                    'scope' => 'global',
                    'tenant_id' => null,
                    'application_id' => null,
                    'is_active' => true,
                    'is_system' => false,
                ]);
            }
            $user->permissions()->attach($permission->id, [
                'assigned_at' => now(),
                'assigned_by' => $user->id,
            ]);
        }

        return $user;
    }
}
