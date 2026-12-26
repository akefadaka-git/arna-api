<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use Tests\TestCase;

final class AdminProviderHealthMonitoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitoring_is_opt_in_and_cadence_is_bounded(): void
    {
        $user = $this->userWith('platform.integrations.manage');
        $adapter = $this->adapter();
        $integration = $this->integration($adapter);
        $this->actingAs($user, 'sanctum')->putJson("/api/admin/platform/integrations/registry/{$integration}/monitoring", [
            'enabled' => true, 'interval_minutes' => 15,
        ])->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.interval_minutes', 15);
        $this->assertDatabaseHas('platform_integrations', ['id' => $integration, 'monitoring_enabled' => 1]);
        $this->actingAs($user, 'sanctum')->putJson("/api/admin/platform/integrations/registry/{$integration}/monitoring", [
            'enabled' => true, 'interval_minutes' => 5,
        ])->assertUnprocessable();
    }

    public function test_due_dispatch_is_queue_backed_and_disabled_integrations_are_ignored(): void
    {
        Queue::fake();
        $adapter = $this->adapter();
        $enabled = $this->integration($adapter, true);
        $disabled = $this->integration($adapter, false);
        $this->artisan('provider-health:dispatch-due')->assertSuccessful();
        Queue::assertPushed(\App\Jobs\RunProviderHealthCheck::class, fn ($job) => $job->integrationId === $enabled);
        Queue::assertNotPushed(\App\Jobs\RunProviderHealthCheck::class, fn ($job) => $job->integrationId === $disabled);
    }

    public function test_scheduled_probe_records_transition_and_deduplicated_alert_without_response_body(): void
    {
        Http::fake(['https://provider.example/health' => Http::response(['token' => 'never-store'], 503)]);
        $adapter = $this->adapter();
        $integration = $this->integration($adapter, true);
        (new \App\Jobs\RunProviderHealthCheck($integration))->handle();
        $this->assertDatabaseHas('platform_integrations', ['id' => $integration, 'health_state' => 'unhealthy']);
        $this->assertDatabaseHas('platform_integration_health_state_history', ['integration_id' => $integration, 'to_state' => 'unhealthy', 'source' => 'scheduled']);
        $this->assertDatabaseHas('platform_integration_health_alerts', ['integration_id' => $integration, 'state' => 'unhealthy']);
        $this->assertStringNotContainsString('never-store', json_encode(DB::table('platform_integration_health_checks')->where('integration_id', $integration)->first()));
        Http::assertSent(fn ($request) => $request->url() === 'https://provider.example/health');
    }

    public function test_stale_detector_records_one_stale_transition_and_alert(): void
    {
        $adapter = $this->adapter();
        $integration = $this->integration($adapter, true);
        DB::table('platform_integrations')->where('id', $integration)->update([
            'health_state' => 'healthy', 'last_health_check_at' => now()->subMinutes(31),
            'next_health_check_at' => now()->subMinute(),
        ]);
        $this->artisan('provider-health:mark-stale')->assertSuccessful();
        $this->assertDatabaseHas('platform_integrations', ['id' => $integration, 'health_state' => 'stale']);
        $this->assertDatabaseHas('platform_integration_health_alerts', ['integration_id' => $integration, 'state' => 'stale']);
    }


    public function test_monitoring_without_a_successful_first_probe_becomes_stale_after_a_missed_interval(): void
    {
        $adapter = $this->adapter();
        $integration = $this->integration($adapter, true);
        DB::table('platform_integrations')->where('id', $integration)->update([
            'health_state' => 'unknown', 'last_health_check_at' => null,
            'next_health_check_at' => now()->subMinutes(16),
        ]);
        $this->artisan('provider-health:mark-stale')->assertSuccessful();
        $this->assertDatabaseHas('platform_integrations', ['id' => $integration, 'health_state' => 'stale']);
        $this->assertDatabaseHas('platform_integration_health_state_history', ['integration_id' => $integration, 'to_state' => 'stale']);
    }

    private function adapter(): int
    {
        return DB::table('platform_provider_adapters')->insertGetId([
            'adapter_key' => 'monitor.test.' . uniqid(), 'name' => 'Monitoring Test', 'version' => '1.0',
            'transport' => 'https', 'health_check_path' => '/health',
            'allowed_hosts' => json_encode(['provider.example']), 'lifecycle_state' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function integration(int $adapter, bool $enabled = false): int
    {
        return DB::table('platform_integrations')->insertGetId([
            'integration_key' => 'monitor.' . uniqid(), 'provider_key' => 'test', 'adapter_id' => $adapter,
            'name' => 'Monitoring test', 'category' => 'external_provider', 'environment' => 'staging',
            'endpoint_url' => 'https://provider.example', 'lifecycle_state' => 'active',
            'health_state' => 'unknown', 'evidence_state' => 'registration_only',
            'monitoring_enabled' => $enabled, 'monitoring_interval_minutes' => 15,
            'next_health_check_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function userWith(string ...$slugs): User
    {
        $user = User::factory()->create(['is_active' => true]);
        foreach (array_unique(['app.admin.access', ...$slugs]) as $slug) {
            $permission = Permission::query()->where('slug', $slug)->first() ?? Permission::factory()->create([
                'slug' => $slug, 'scope' => 'global', 'tenant_id' => null, 'application_id' => null,
                'is_active' => true, 'is_system' => false,
            ]);
            $user->permissions()->attach($permission->id, ['assigned_at' => now(), 'assigned_by' => $user->id]);
        }
        return $user;
    }
}
