<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Admin\PlatformIntegrationDeliveryRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use Tests\TestCase;

final class AdminPlatformIntegrationOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_registry_is_persistent_permission_gated_and_secret_redacted(): void
    {
        $manager = $this->userWith('platform.integrations.read', 'platform.integrations.manage', 'platform.integrations.webhooks.manage');
        $approver = $this->userWith('platform.integrations.approve');
        $integrationId = $this->activeIntegration($manager);

        $created = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/platform/integrations/webhooks', [
            'integration_id' => $integrationId,
            'webhook_key' => 'billing.invoice.created',
            'event_type' => 'billing.invoice.created',
            'endpoint_path' => '/hooks/billing/invoice-created',
            'signing_secret_reference' => 'vault://arna/webhooks/billing',
        ])->assertCreated()
            ->assertJsonPath('data.lifecycle_state', 'draft')
            ->assertJsonPath('data.signing_secret_reference_present', true)
            ->assertJsonMissingPath('data.signing_secret_reference');

        $webhookId = (int) $created->json('data.id');
        $this->assertDatabaseHas('platform_integration_webhooks', [
            'id' => $webhookId,
            'integration_id' => $integrationId,
            'signing_secret_reference' => 'vault://arna/webhooks/billing',
            'lifecycle_state' => 'draft',
        ]);

        $this->actingAs($approver, 'sanctum')->postJson("/api/admin/platform/integrations/webhooks/{$webhookId}/approve")
            ->assertOk()->assertJsonPath('data.lifecycle_state', 'active');

        $this->actingAs($manager, 'sanctum')->getJson("/api/admin/platform/integrations/webhooks/{$webhookId}")
            ->assertOk()->assertJsonPath('data.webhook_key', 'billing.invoice.created')
            ->assertJsonMissingPath('data.signing_secret_reference');

        $this->actingAs($manager, 'sanctum')->getJson('/api/admin/platform/integrations/webhooks')
            ->assertOk()->assertJsonPath('data.data.0.signing_secret_reference_present', true)
            ->assertJsonMissingPath('data.data.0.signing_secret_reference');
    }

    public function test_webhook_write_requires_its_dedicated_permission(): void
    {
        $reader = $this->userWith('platform.integrations.read');
        $this->actingAs($reader, 'sanctum')->postJson('/api/admin/platform/integrations/webhooks', [
            'integration_id' => 1,
            'webhook_key' => 'billing.invoice.created',
            'event_type' => 'billing.invoice.created',
            'endpoint_path' => '/hooks/billing',
        ])->assertForbidden();
    }

    public function test_delivery_recorder_is_idempotent_and_delivery_detail_redacts_payload_and_headers(): void
    {
        $manager = $this->userWith('platform.integrations.manage', 'platform.integrations.deliveries.read');
        $integrationId = $this->activeIntegration($manager);
        $recorder = app(PlatformIntegrationDeliveryRecorder::class);
        $digest = hash('sha256', 'private payload');
        $id = $recorder->recordQueued($integrationId, null, 'evt-invoice-0001', 'billing.invoice.created', $digest);
        $sameId = $recorder->recordQueued($integrationId, null, 'evt-invoice-0001', 'billing.invoice.created', $digest);
        $this->assertSame($id, $sameId);
        $recorder->recordAttempt($id, 'failed', 503, 120, 'PROVIDER_UNAVAILABLE', hash('sha256', 'sanitized evidence'), $manager->id);

        $this->actingAs($manager, 'sanctum')->getJson("/api/admin/platform/integrations/deliveries/{$id}")
            ->assertOk()
            ->assertJsonPath('data.delivery.status', 'failed')
            ->assertJsonPath('data.delivery.attempt_count', 1)
            ->assertJsonPath('data.attempts.0.error_code', 'PROVIDER_UNAVAILABLE')
            ->assertJsonMissingPath('data.delivery.payload')
            ->assertJsonMissingPath('data.attempts.0.request_headers')
            ->assertJsonMissingPath('data.attempts.0.response_body');
    }

    public function test_retry_is_idempotent_and_only_queues_eligible_delivery(): void
    {
        $manager = $this->userWith('platform.integrations.manage', 'platform.integrations.deliveries.retry');
        $integrationId = $this->activeIntegration($manager);
        $recorder = app(PlatformIntegrationDeliveryRecorder::class);
        $id = $recorder->recordQueued($integrationId, null, 'evt-retry-0001', 'billing.invoice.created', hash('sha256', 'payload'));
        $recorder->recordAttempt($id, 'failed', 503, 40, 'UPSTREAM_UNAVAILABLE');

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/admin/platform/integrations/deliveries/{$id}/retry", [], ['Idempotency-Key' => 'retry-invoice-001'])
            ->assertAccepted()->assertJsonPath('data.retry_request.state', 'queued')
            ->assertJsonPath('data.retry_request.duplicate', false);

        $this->postJson("/api/admin/platform/integrations/deliveries/{$id}/retry", [], ['Idempotency-Key' => 'retry-invoice-001'])
            ->assertOk()->assertJsonPath('data.retry_request.duplicate', true);

        $this->assertDatabaseHas('platform_integration_deliveries', ['id' => $id, 'status' => 'retry_queued']);
        $this->assertDatabaseCount('platform_integration_delivery_retries', 1);
    }

    public function test_dead_letter_retry_extends_the_attempt_budget_once(): void
    {
        $manager = $this->userWith('platform.integrations.manage', 'platform.integrations.deliveries.retry');
        $integrationId = $this->activeIntegration($manager);
        $recorder = app(PlatformIntegrationDeliveryRecorder::class);
        $id = $recorder->recordQueued($integrationId, null, 'evt-deadletter-0001', 'billing.invoice.created', hash('sha256', 'payload'));
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $recorder->recordAttempt($id, 'failed', 503, 40, 'UPSTREAM_UNAVAILABLE');
        }
        $this->assertDatabaseHas('platform_integration_deliveries', ['id' => $id, 'status' => 'dead_letter', 'max_attempts' => 5]);

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/admin/platform/integrations/deliveries/{$id}/retry", [], ['Idempotency-Key' => 'retry-deadletter-001'])
            ->assertAccepted()->assertJsonPath('data.retry_request.state', 'queued');
        $this->assertDatabaseHas('platform_integration_deliveries', ['id' => $id, 'status' => 'retry_queued', 'max_attempts' => 6]);
    }

    public function test_delivery_retry_permission_is_separate_from_delivery_read_permission(): void
    {
        $reader = $this->userWith('platform.integrations.deliveries.read');
        $this->actingAs($reader, 'sanctum')
            ->postJson('/api/admin/platform/integrations/deliveries/1/retry', [], ['Idempotency-Key' => 'retry-invoice-002'])
            ->assertForbidden();
    }

    public function test_platform_webhook_and_delivery_routes_do_not_require_tenant_membership(): void
    {
        foreach ([
            'api.admin.platform.integrations.webhooks.index',
            'api.admin.platform.integrations.webhooks.store',
            'api.admin.platform.integrations.webhooks.show',
            'api.admin.platform.integrations.deliveries.index',
            'api.admin.platform.integrations.deliveries.show',
            'api.admin.platform.integrations.deliveries.retry',
        ] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains('auth.permission:app.admin.access', $route->gatherMiddleware());
            $this->assertNotContains('tenant.membership', $route->gatherMiddleware());
        }
    }

    private function activeIntegration(User $manager): int
    {
        $created = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/platform/integrations/registry', [
            'integration_key' => 'test.integration.' . $manager->id . '.' . uniqid(),
            'provider_key' => 'test.provider',
            'name' => 'Test Integration',
            'category' => 'external_provider',
            'environment' => 'development',
        ])->assertCreated();
        $id = (int) $created->json('data.id');
        $approver = $this->userWith('platform.integrations.approve');
        $this->actingAs($approver, 'sanctum')->postJson("/api/admin/platform/integrations/registry/{$id}/approve")->assertOk();
        return $id;
    }

    private function userWith(string ...$slugs): User
    {
        $user = User::factory()->create(['is_active' => true]);
        foreach (array_unique(['app.admin.access', ...$slugs]) as $slug) {
            $permission = Permission::query()->where('slug', $slug)->first();
            if ($permission === null) {
                $permission = Permission::factory()->create([
                    'slug' => $slug, 'scope' => 'global', 'tenant_id' => null,
                    'application_id' => null, 'is_active' => true, 'is_system' => false,
                ]);
            }
            $user->permissions()->attach($permission->id, ['assigned_at' => now(), 'assigned_by' => $user->id]);
        }
        return $user;
    }
}
