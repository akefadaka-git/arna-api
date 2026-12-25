<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Admin\TenantIntegrationDeliveryRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class TenantIntegrationOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_webhook_and_delivery_lifecycle_is_persisted_redacted_and_isolated(): void
    {
        [$user, $tenantA, $tenantB] = $this->userWithPermissions();
        $connectionId = $this->activeConnection($user, $tenantA);

        $webhook = $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenantA->id)
            ->postJson('/api/tenant/integrations/webhooks', [
                'connection_id' => $connectionId,
                'webhook_key' => 'billing.invoice.created',
                'event_type' => 'billing.invoice.created',
                'endpoint_path' => '/hooks/billing/invoice-created',
                'signing_secret_reference' => 'vault://tenant-a/webhooks/billing',
            ])->assertCreated()
            ->assertJsonPath('data.tenant_id', $tenantA->id)
            ->assertJsonPath('data.lifecycle_state', 'draft')
            ->assertJsonPath('data.signing_secret_reference_present', true)
            ->assertJsonMissingPath('data.signing_secret_reference');

        $webhookId = (int) $webhook->json('data.id');
        $this->postJson("/api/tenant/integrations/webhooks/{$webhookId}/approve")
            ->assertOk()->assertJsonPath('data.lifecycle_state', 'active')
            ->assertJsonMissingPath('data.signing_secret_reference');

        $recorder = app(TenantIntegrationDeliveryRecorder::class);
        $digest = hash('sha256', 'private payload');
        $deliveryId = $recorder->recordQueued($tenantA->id, $connectionId, $webhookId,
            'tenant-a-delivery-0001', 'billing.invoice.created', $digest);
        $sameId = $recorder->recordQueued($tenantA->id, $connectionId, $webhookId,
            'tenant-a-delivery-0001', 'billing.invoice.created', $digest);
        $this->assertSame($deliveryId, $sameId);
        $recorder->recordAttempt($tenantA->id, $deliveryId, 'failed', 503, 81, 'UPSTREAM_UNAVAILABLE', hash('sha256', 'sanitized evidence'), $user->id);

        $this->getJson("/api/tenant/integrations/deliveries/{$deliveryId}")
            ->assertOk()->assertJsonPath('data.delivery.tenant_id', $tenantA->id)
            ->assertJsonPath('data.delivery.status', 'failed')
            ->assertJsonPath('data.attempts.0.error_code', 'UPSTREAM_UNAVAILABLE')
            ->assertJsonMissingPath('data.delivery.payload')
            ->assertJsonMissingPath('data.attempts.0.request_headers')
            ->assertJsonMissingPath('data.attempts.0.response_body');

        $this->postJson("/api/tenant/integrations/deliveries/{$deliveryId}/retry", [], ['Idempotency-Key' => 'tenant-a-retry-0001'])
            ->assertAccepted()->assertJsonPath('data.retry_request.state', 'queued')
            ->assertJsonPath('data.retry_request.duplicate', false);
        $this->postJson("/api/tenant/integrations/deliveries/{$deliveryId}/retry", [], ['Idempotency-Key' => 'tenant-a-retry-0001'])
            ->assertOk()->assertJsonPath('data.retry_request.duplicate', true);
        $this->assertDatabaseHas('tenant_integration_deliveries', ['id' => $deliveryId, 'tenant_id' => $tenantA->id, 'status' => 'retry_queued']);
        $this->assertDatabaseCount('tenant_integration_delivery_retries', 1);

        $this->withHeader('X-Tenant-ID', (string) $tenantB->id)
            ->getJson("/api/tenant/integrations/webhooks/{$webhookId}")->assertNotFound();
        $this->getJson("/api/tenant/integrations/deliveries/{$deliveryId}")->assertNotFound();

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenantA->id,
            'resource_type' => 'tenant_integration_operations',
            'resource_id' => (string) $deliveryId,
        ]);
    }

    public function test_parent_platform_suspension_blocks_connection_activation_webhook_approval_and_delivery_work(): void
    {
        [$user, $tenant] = array_slice($this->userWithPermissions(), 0, 2);
        $integrationId = (int) DB::table('platform_integrations')->insertGetId([
            'integration_key' => 'parent-lifecycle.provider.' . uniqid(),
            'provider_key' => 'parent-lifecycle.provider', 'name' => 'Parent Lifecycle Provider',
            'category' => 'external_provider', 'environment' => 'production',
            'lifecycle_state' => 'active', 'health_state' => 'not_observed',
            'evidence_state' => 'registration_only', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenant->id);
        $draftConnection = $this->postJson('/api/tenant/integrations/connections', [
            'integration_id' => $integrationId, 'connection_key' => 'parent.lifecycle.draft',
            'display_name' => 'Parent Lifecycle Draft', 'credential_reference' => 'vault://tenant/lifecycle',
        ])->assertCreated()->json('data.id');

        $activeConnectionId = $this->activeConnection($user, $tenant);
        $webhookId = (int) $this->postJson('/api/tenant/integrations/webhooks', [
            'connection_id' => $activeConnectionId, 'webhook_key' => 'parent.lifecycle.hook',
            'event_type' => 'parent.lifecycle.event', 'endpoint_path' => '/hooks/parent-lifecycle',
            'signing_secret_reference' => 'vault://tenant/lifecycle/webhook',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/tenant/integrations/webhooks/{$webhookId}/approve")->assertOk();

        $recorder = app(TenantIntegrationDeliveryRecorder::class);
        $deliveryId = $recorder->recordQueued($tenant->id, $activeConnectionId, $webhookId,
            'parent-lifecycle-delivery-001', 'parent.lifecycle.event', hash('sha256', 'payload'));
        $activeParentId = (int) DB::table('tenant_integration_connections')
            ->where('id', $activeConnectionId)->value('integration_id');
        DB::table('platform_integrations')->whereIn('id', [$integrationId, $activeParentId])
            ->update(['lifecycle_state' => 'suspended']);

        $this->postJson("/api/tenant/integrations/connections/{$draftConnection}/activate")->assertUnprocessable();
        $this->postJson("/api/tenant/integrations/webhooks/{$webhookId}/approve")->assertUnprocessable();
        $this->postJson("/api/tenant/integrations/deliveries/{$deliveryId}/retry", [],
            ['Idempotency-Key' => 'parent-lifecycle-retry-001'])->assertUnprocessable();

        try {
            $recorder->recordQueued($tenant->id, $activeConnectionId, $webhookId,
                'parent-lifecycle-delivery-002', 'parent.lifecycle.event', hash('sha256', 'payload-2'));
            $this->fail('Queueing must fail when the parent platform integration is suspended.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        try {
            $recorder->recordAttempt($tenant->id, $deliveryId, 'failed', 503, 50, 'PARENT_SUSPENDED');
            $this->fail('Attempt recording must fail when the parent platform integration is suspended.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_tenant_webhook_and_delivery_permissions_are_separate_and_explicit(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenant->id);
        $this->grant($user, 'app.admin.access');
        $this->grant($user, 'integration.webhook.view');
        $this->grant($user, 'integration.delivery.view');

        $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/tenant/integrations/webhooks', [
                'connection_id' => 1, 'webhook_key' => 'readonly.hook',
                'event_type' => 'test.event', 'endpoint_path' => '/hooks/test',
            ])->assertForbidden();

        $this->postJson('/api/tenant/integrations/deliveries/1/retry', [], ['Idempotency-Key' => 'readonly-retry-001'])
            ->assertForbidden();
    }

    public function test_tenant_webhook_and_delivery_routes_require_membership_and_a2_permissions(): void
    {
        $expected = [
            'api.tenant.integrations.webhooks.index' => 'integration.webhook.view',
            'api.tenant.integrations.webhooks.show' => 'integration.webhook.view',
            'api.tenant.integrations.webhooks.store' => 'integration.webhook.manage',
            'api.tenant.integrations.webhooks.approve' => 'integration.webhook.manage',
            'api.tenant.integrations.webhooks.suspend' => 'integration.webhook.manage',
            'api.tenant.integrations.deliveries.index' => 'integration.delivery.view',
            'api.tenant.integrations.deliveries.show' => 'integration.delivery.view',
            'api.tenant.integrations.deliveries.retry' => 'integration.delivery.retry',
        ];
        foreach ($expected as $name => $permission) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains('tenant.membership', $route->gatherMiddleware());
            $this->assertContains('auth.permission:' . $permission, $route->gatherMiddleware());
        }
    }

    private function userWithPermissions(): array
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenantA->id, ['status' => 'active', 'joined_at' => now()]);
        $user->tenants()->attach($tenantB->id, ['status' => 'active', 'joined_at' => now()]);
        $this->grant($user, 'app.admin.access');
        foreach ([$tenantA, $tenantB] as $tenant) {
            foreach (['integration.connection.view', 'integration.connection.manage', 'integration.webhook.view',
                'integration.webhook.manage', 'integration.delivery.view', 'integration.delivery.retry'] as $slug) {
                $this->grant($user, $slug, $tenant);
            }
        }
        return [$user, $tenantA, $tenantB];
    }

    private function grant(User $user, string $slug, ?Tenant $tenant = null): void
    {
        $applicationScoped = str_starts_with($slug, 'app.');
        $tenantId = $applicationScoped ? null : (int) ($tenant?->id ?? 0);
        if (! $applicationScoped && $tenantId === 0) {
            throw new \\LogicException('Tenant integration permission fixtures require an explicit tenant.');
        }

        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug, 'tenant_id' => $tenantId ?: null],
            ['scope' => $applicationScoped ? 'application' : 'tenant',
                'tenant_id' => $tenantId ?: null, 'application_id' => null,
                'is_active' => true, 'is_system' => false],
        );

        if ($applicationScoped) {
            $user->permissions()->syncWithoutDetaching([
                $permission->id => ['assigned_at' => now(), 'assigned_by' => $user->id],
            ]);
            return;
        }

        $this->grantTenantPermissionFixture($user, $permission, $tenantId);
    }

    private function activeConnection(User $user, Tenant $tenant): int
    {
        $integrationId = (int) DB::table('platform_integrations')->insertGetId([
            'integration_key' => 'tenant-ops.provider.' . uniqid(),
            'provider_key' => 'tenant-ops.provider', 'name' => 'Tenant Operations Provider',
            'category' => 'external_provider', 'environment' => 'production',
            'lifecycle_state' => 'active', 'health_state' => 'not_observed',
            'evidence_state' => 'registration_only', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $created = $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/tenant/integrations/connections', [
                'integration_id' => $integrationId, 'connection_key' => 'tenantops.primary',
                'display_name' => 'Tenant Operations Primary', 'credential_reference' => 'vault://tenant/primary',
            ])->assertCreated();
        $id = (int) $created->json('data.id');
        $this->postJson("/api/tenant/integrations/connections/{$id}/activate")->assertOk();
        return $id;
    }
}
