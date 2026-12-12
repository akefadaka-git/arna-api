<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Http;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\Permission;
use Tests\\TestCase;

final class AdminPlatformProviderAdapterTest extends TestCase
{
    use RefreshDatabase;

    public function test_adapter_registration_requires_approval_before_attachment(): void
    {
        $manager = $this->userWith('platform.integrations.manage');
        $created = $this->actingAs($manager, 'sanctum')->postJson('/api/admin/platform/integrations/adapters', [
            'adapter_key' => 'payments.http.v1',
            'name' => 'Payments HTTP Adapter',
            'version' => '1.0.0',
            'health_check_path' => '/health',
            'allowed_hosts' => ['api.provider.example'],
        ])->assertCreated()->assertJsonPath('data.lifecycle_state', 'draft');

        $adapterId = (int) $created->json('data.id');
        $integrationId = $this->integration('payments.primary', 'https://api.provider.example');

        $this->actingAs($manager, 'sanctum')->postJson("/api/admin/platform/integrations/registry/{$integrationId}/adapter", [
            'adapter_id' => $adapterId,
        ])->assertUnprocessable();

        $approver = $this->userWith('platform.integrations.approve');
        $this->actingAs($approver, 'sanctum')
            ->postJson("/api/admin/platform/integrations/adapters/{$adapterId}/approve")
            ->assertOk()->assertJsonPath('data.lifecycle_state', 'active');

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/admin/platform/integrations/registry/{$integrationId}/adapter", ['adapter_id' => $adapterId])
            ->assertOk()->assertJsonPath('data.adapter_id', $adapterId);

        $this->assertDatabaseHas('platform_integrations', ['id' => $integrationId, 'adapter_id' => $adapterId]);
    }

    public function test_health_check_persists_bounded_evidence_without_response_body(): void
    {
        Http::fake(['https://api.provider.example/health' => Http::response(['status' => 'ok', 'secret' => 'must-not-persist'], 200)]);
        $user = $this->userWith('platform.integrations.health_check');
        $adapterId = $this->activeAdapter();
        $integrationId = $this->integration('payments.health', 'https://api.provider.example', $adapterId, 'active');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/admin/platform/integrations/registry/{$integrationId}/health-checks")
            ->assertOk()
            ->assertJsonPath('data.outcome', 'healthy')
            ->assertJsonPath('data.http_status', 200)
            ->assertJsonStructure(['data' => ['evidence_sha256', 'latency_ms', 'checked_at']]);

        $this->assertDatabaseHas('platform_integrations', ['id' => $integrationId, 'health_state' => 'healthy', 'evidence_state' => 'verified_probe']);
        $check = DB::table('platform_integration_health_checks')->where('integration_id', $integrationId)->first();
        $this->assertNotNull($check);
        $this->assertSame('healthy', $check->outcome);
        $this->assertSame(64, strlen($check->evidence_sha256));
        $this->assertStringNotContainsString('must-not-persist', json_encode((array) $check));
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.provider.example/health');
    }

    public function test_health_check_rejects_unallowlisted_or_non_https_endpoint_before_network_io(): void
    {
        Http::fake();
        $user = $this->userWith('platform.integrations.health_check');
        $adapterId = $this->activeAdapter();
        $integrationId = $this->integration('payments.blocked', 'http://127.0.0.1:8080/admin', $adapterId, 'active');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/admin/platform/integrations/registry/{$integrationId}/health-checks")
            ->assertUnprocessable();

        Http::assertNothingSent();
        $this->assertDatabaseMissing('platform_integration_health_checks', ['integration_id' => $integrationId]);
    }

    public function test_health_check_requires_active_integration_and_approved_adapter(): void
    {
        Http::fake();
        $user = $this->userWith('platform.integrations.health_check');
        $adapterId = $this->activeAdapter();
        $integrationId = $this->integration('payments.draft', 'https://api.provider.example', $adapterId, 'draft');

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/admin/platform/integrations/registry/{$integrationId}/health-checks")
            ->assertUnprocessable();
        Http::assertNothingSent();
    }

    private function activeAdapter(): int
    {
        return DB::table('platform_provider_adapters')->insertGetId([
            'adapter_key' => 'payments.http.test',
            'name' => 'Payments Test Adapter',
            'version' => '1.0.0',
            'transport' => 'https',
            'health_check_path' => '/health',
            'allowed_hosts' => json_encode(['api.provider.example'], JSON_THROW_ON_ERROR),
            'lifecycle_state' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function integration(string $key, string $endpoint, ?int $adapterId = null, string $state = 'draft'): int
    {
        return DB::table('platform_integrations')->insertGetId([
            'integration_key' => $key,
            'provider_key' => 'payments',
            'adapter_id' => $adapterId,
            'name' => $key,
            'category' => 'external_provider',
            'environment' => 'staging',
            'endpoint_url' => $endpoint,
            'lifecycle_state' => $state,
            'health_state' => 'not_observed',
            'evidence_state' => 'registration_only',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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
            $user->permissions()->attach($permission->id, ['assigned_at' => now(), 'assigned_by' => $user->id]);
        }
        return $user;
    }
}
