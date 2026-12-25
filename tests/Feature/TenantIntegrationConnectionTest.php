<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class TenantIntegrationConnectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_connection_is_persisted_audited_and_secret_reference_is_redacted(): void
    {
        [$user, $tenantA, $tenantB] = $this->userWithTenantPermissions();
        $integrationId = $this->activeIntegration();

        $created = $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenantA->id)
            ->postJson('/api/tenant/integrations/connections', [
                'integration_id' => $integrationId,
                'connection_key' => 'billing.primary',
                'display_name' => 'Primary Billing Connection',
                'environment' => 'production',
                'endpoint_url' => 'https://billing.example.test/api',
                'credential_reference' => 'vault://tenant-a/billing',
            ])->assertCreated()
            ->assertJsonPath('data.tenant_id', $tenantA->id)
            ->assertJsonPath('data.lifecycle_state', 'draft')
            ->assertJsonPath('data.credential_reference_present', true)
            ->assertJsonMissingPath('data.credential_reference');

        $id = (int) $created->json('data.id');
        $this->assertDatabaseHas('tenant_integration_connections', [
            'id' => $id, 'tenant_id' => $tenantA->id, 'integration_id' => $integrationId,
            'credential_reference' => 'vault://tenant-a/billing', 'lifecycle_state' => 'draft',
        ]);

        $this->withHeader('X-Tenant-ID', (string) $tenantA->id)
            ->postJson("/api/tenant/integrations/connections/{$id}/activate")
            ->assertOk()->assertJsonPath('data.lifecycle_state', 'active')
            ->assertJsonMissingPath('data.credential_reference');

        // The same user is a member and has the matching tenant permission in B.
        // The resource still cannot cross the tenant boundary.
        $this->withHeader('X-Tenant-ID', (string) $tenantB->id)
            ->getJson("/api/tenant/integrations/connections/{$id}")->assertNotFound();

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenantA->id,
            'resource_type' => 'tenant_integration_connection',
            'resource_id' => (string) $id,
        ]);
    }

    public function test_connection_write_requires_tenant_scoped_manage_permission(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenant->id);
        $this->grant($user, 'app.admin.access', 'application', null);
        $this->grant($user, 'integration.connection.view', 'tenant', $tenant->id);
        $integrationId = $this->activeIntegration();

        $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/tenant/integrations/connections', [
                'integration_id' => $integrationId,
                'connection_key' => 'billing.readonly',
                'display_name' => 'Read Only Billing',
            ])->assertForbidden();
    }

    public function test_tenant_connection_routes_require_membership_and_explicit_permissions(): void
    {
        foreach ([
            'api.tenant.integrations.connections.index' => 'integration.connection.view',
            'api.tenant.integrations.connections.show' => 'integration.connection.view',
            'api.tenant.integrations.connections.store' => 'integration.connection.manage',
            'api.tenant.integrations.connections.update' => 'integration.connection.manage',
            'api.tenant.integrations.connections.activate' => 'integration.connection.manage',
            'api.tenant.integrations.connections.suspend' => 'integration.connection.manage',
        ] as $name => $permission) {
            $route = \Illuminate\Support\Facades\Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains('tenant.membership', $route->gatherMiddleware());
            $this->assertContains('auth.permission:' . $permission, $route->gatherMiddleware());
        }
    }

    private function userWithTenantPermissions(): array
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenantA->id, ['status' => 'active', 'joined_at' => now()]);
        $user->tenants()->attach($tenantB->id, ['status' => 'active', 'joined_at' => now()]);
        $this->grant($user, 'app.admin.access', 'application', null);
        foreach ([$tenantA, $tenantB] as $tenant) {
            $this->grant($user, 'integration.connection.view', 'tenant', $tenant->id);
            $this->grant($user, 'integration.connection.manage', 'tenant', $tenant->id);
        }
        return [$user, $tenantA, $tenantB];
    }

    private function grant(User $user, string $slug, string $scope, ?int $tenantId): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug, 'tenant_id' => $tenantId],
            ['scope' => $scope, 'tenant_id' => $tenantId, 'application_id' => null,
                'is_active' => true, 'is_system' => false],
        );
        if ($scope === 'tenant') {
            if ($tenantId === null) {
                throw new \\LogicException('Tenant integration permissions require an explicit tenant.');
            }
            $this->grantTenantPermissionFixture($user, $permission, $tenantId);
            return;
        }
        $user->permissions()->syncWithoutDetaching([
            $permission->id => ['assigned_at' => now(), 'assigned_by' => $user->id],
        ]);
    }

    private function activeIntegration(): int
    {
        return (int) DB::table('platform_integrations')->insertGetId([
            'integration_key' => 'tenant-test.provider.' . uniqid(),
            'provider_key' => 'tenant-test.provider',
            'name' => 'Tenant Test Provider',
            'category' => 'external_provider',
            'environment' => 'production',
            'lifecycle_state' => 'active',
            'health_state' => 'not_observed',
            'evidence_state' => 'registration_only',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
