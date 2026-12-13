<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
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


    public function test_admin_can_read_persisted_provider_health_state_history(): void
    {
        $user = $this->userWith('platform.integrations.read');
        $adapter = $this->adapter();
        $integration = $this->integration($adapter);
        DB::table('platform_integration_health_state_history')->insert([
            'integration_id' => $integration, 'from_state' => 'unknown', 'to_state' => 'healthy',
            'source' => 'scheduled', 'health_check_id' => null, 'occurred_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/admin/platform/integrations/registry/{$integration}/health-state-history")
            ->assertOk()->assertJsonPath('data.0.to_state', 'healthy');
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


    public function test_health_alert_email_delivery_is_deduplicated_by_recipient_and_cooldown_window(): void
    {
        config([
            'services.provider_health_alerts.recipients' => ['ops@example.com'],
            'services.provider_health_alerts.cooldown_minutes' => 30,
        ]);
        $adapter = $this->adapter();
        $integration = $this->integration($adapter, true);
        $alertId = DB::table('platform_integration_health_alerts')->insertGetId([
            'integration_id' => $integration, 'alert_key' => 'state:unhealthy', 'state' => 'unhealthy',
            'severity' => 'critical', 'occurrence_count' => 1,
            'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        Mail::shouldReceive('raw')->once();
        $job = new \App\Jobs\DeliverProviderHealthAlertNotifications($alertId);
        $job->handle();
        $job->handle();

        $this->assertDatabaseHas('platform_integration_health_notification_deliveries', [
            'alert_id' => $alertId, 'channel' => 'email',
            'status' => 'sent', 'attempt_count' => 1,
        ]);
        $delivery = DB::table('platform_integration_health_notification_deliveries')->where('alert_id', $alertId)->first();
        $this->assertNotSame('ops@example.com', $delivery->recipient_address);
        $this->assertSame('ops@example.com', Crypt::decryptString($delivery->recipient_address));
    }


    public function test_notification_cooldown_is_rolling_across_window_boundaries(): void
    {
        config([
            'services.provider_health_alerts.recipients' => ['ops@example.com'],
            'services.provider_health_alerts.cooldown_minutes' => 30,
        ]);
        $adapter = $this->adapter();
        $integration = $this->integration($adapter, true);
        $alertId = DB::table('platform_integration_health_alerts')->insertGetId([
            'integration_id' => $integration, 'alert_key' => 'state:unhealthy', 'state' => 'unhealthy',
            'severity' => 'critical', 'occurrence_count' => 1,
            'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->travelTo(now()->startOfHour()->addMinutes(29)->addSeconds(50));
        Mail::shouldReceive('raw')->once();

        (new \App\Jobs\DeliverProviderHealthAlertNotifications($alertId))->handle();
        $this->travel(15)->seconds();
        (new \App\Jobs\DeliverProviderHealthAlertNotifications($alertId))->handle();

        $this->assertDatabaseHas('platform_integration_health_notification_deliveries', [
            'alert_id' => $alertId, 'status' => 'sent',
        ]);
        $this->assertDatabaseHas('platform_integration_health_notification_deliveries', [
            'alert_id' => $alertId, 'status' => 'suppressed',
        ]);
    }


    public function test_notification_failure_for_one_recipient_does_not_skip_other_recipients(): void
    {
        config([
            'services.provider_health_alerts.recipients' => ['first@example.com', 'second@example.com'],
            'services.provider_health_alerts.cooldown_minutes' => 30,
        ]);
        $adapter = $this->adapter();
        $integration = $this->integration($adapter, true);
        $alertId = DB::table('platform_integration_health_alerts')->insertGetId([
            'integration_id' => $integration, 'alert_key' => 'state:unhealthy', 'state' => 'unhealthy',
            'severity' => 'critical', 'occurrence_count' => 1,
            'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $calls = 0;
        Mail::shouldReceive('raw')->twice()->andReturnUsing(function () use (&$calls): void {
            $calls++;
            if ($calls === 1) {
                throw new \RuntimeException('first recipient transport unavailable');
            }
        });

        try {
            (new \App\Jobs\DeliverProviderHealthAlertNotifications($alertId))->handle();
            $this->fail('Expected a retryable transport exception.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('first recipient transport unavailable', $exception->getMessage());
        }

        $this->assertDatabaseHas('platform_integration_health_notification_deliveries', [
            'alert_id' => $alertId, 'recipient_hash' => hash('sha256', 'first@example.com'),
            'status' => 'retrying', 'attempt_count' => 1,
        ]);
        $this->assertDatabaseHas('platform_integration_health_notification_deliveries', [
            'alert_id' => $alertId, 'recipient_hash' => hash('sha256', 'second@example.com'),
            'status' => 'sent', 'attempt_count' => 1,
        ]);
    }


    public function test_notification_retry_keeps_the_original_cooldown_window_after_boundary(): void
    {
        config([
            'services.provider_health_alerts.recipients' => ['ops@example.com'],
            'services.provider_health_alerts.cooldown_minutes' => 30,
        ]);
        $adapter = $this->adapter();
        $integration = $this->integration($adapter, true);
        $alertId = DB::table('platform_integration_health_alerts')->insertGetId([
            'integration_id' => $integration, 'alert_key' => 'state:unhealthy', 'state' => 'unhealthy',
            'severity' => 'critical', 'occurrence_count' => 1,
            'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->travelTo(now()->startOfHour()->addMinutes(29)->addSeconds(50));
        $attempts = 0;
        Mail::shouldReceive('raw')->twice()->andReturnUsing(function () use (&$attempts): void {
            $attempts++;
            if ($attempts === 1) {
                throw new \RuntimeException('temporary failure');
            }
        });
        $job = new \App\Jobs\DeliverProviderHealthAlertNotifications($alertId, now()->toIso8601String());

        try {
            $job->handle();
            $this->fail('Expected the first delivery attempt to be retryable.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('temporary failure', $exception->getMessage());
        }
        $this->travel(61)->seconds();
        $job->handle();

        $this->assertSame(1, DB::table('platform_integration_health_notification_deliveries')->where('alert_id', $alertId)->count());
        $this->assertDatabaseHas('platform_integration_health_notification_deliveries', [
            'alert_id' => $alertId, 'status' => 'sent', 'attempt_count' => 2,
        ]);
    }

    public function test_retry_exhaustion_only_fails_deliveries_in_the_original_cooldown_window(): void
    {
        config(['services.provider_health_alerts.cooldown_minutes' => 30]);
        $adapter = $this->adapter();
        $integration = $this->integration($adapter, true);
        $alertId = DB::table('platform_integration_health_alerts')->insertGetId([
            'integration_id' => $integration, 'alert_key' => 'state:unhealthy', 'state' => 'unhealthy',
            'severity' => 'critical', 'occurrence_count' => 2,
            'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $firstWindow = now()->startOfHour();
        $secondWindow = $firstWindow->copy()->addMinutes(30);
        $recipientHash = hash('sha256', 'ops@example.com');

        foreach ([$firstWindow, $secondWindow] as $window) {
            DB::table('platform_integration_health_notification_deliveries')->insert([
                'alert_id' => $alertId, 'channel' => 'email', 'recipient_hash' => $recipientHash,
                'recipient_address' => Crypt::encryptString('ops@example.com'),
                'cooldown_window' => $window, 'status' => 'retrying', 'attempt_count' => 4,
                'available_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $job = new \\App\\Jobs\\DeliverProviderHealthAlertNotifications(
            $alertId,
            $firstWindow->copy()->addMinute()->toIso8601String(),
        );
        $job->failed(new \\RuntimeException('retry limit exhausted'));

        $this->assertDatabaseHas('platform_integration_health_notification_deliveries', [
            'alert_id' => $alertId, 'recipient_hash' => $recipientHash,
            'cooldown_window' => $firstWindow, 'status' => 'failed',
            'last_error_code' => 'retry_limit_exceeded',
        ]);
        $this->assertDatabaseHas('platform_integration_health_notification_deliveries', [
            'alert_id' => $alertId, 'recipient_hash' => $recipientHash,
            'cooldown_window' => $secondWindow, 'status' => 'retrying',
            'attempt_count' => 4,
        ]);
    }

    public function test_health_alert_email_failure_is_recorded_for_queue_retry(): void
    {
        config(['services.provider_health_alerts.recipients' => ['ops@example.com']]);
        $adapter = $this->adapter();
        $integration = $this->integration($adapter, true);
        $alertId = DB::table('platform_integration_health_alerts')->insertGetId([
            'integration_id' => $integration, 'alert_key' => 'state:degraded', 'state' => 'degraded',
            'severity' => 'warning', 'occurrence_count' => 1,
            'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('transport unavailable'));
        try {
            (new \App\Jobs\DeliverProviderHealthAlertNotifications($alertId))->handle();
            $this->fail('Expected the mail transport exception to be rethrown for queue retry.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('transport unavailable', $exception->getMessage());
        }

        $this->assertDatabaseHas('platform_integration_health_notification_deliveries', [
            'alert_id' => $alertId, 'recipient_hash' => hash('sha256', 'ops@example.com'),
            'status' => 'retrying', 'attempt_count' => 1, 'last_error_code' => 'mail_transport_error',
        ]);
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
