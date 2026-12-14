<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Monitoring\DatabaseConnectivityProbe;
use App\Services\Monitoring\MonitoringExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class AdminMonitoringExecutorTest extends TestCase
{
    use RefreshDatabase;

    private function configuration(Tenant $tenant, array $overrides = []): object
    {
        $now = now();
        $id = DB::table('tenant_monitoring_configurations')->insertGetId(array_merge([
            'tenant_id' => $tenant->id,
            'monitor_key' => 'database_connectivity',
            'enabled' => true,
            'interval_seconds' => 300,
            'timeout_seconds' => 5,
            'stale_after_seconds' => 900,
            'thresholds' => json_encode([], JSON_THROW_ON_ERROR),
            'config_version' => 1,
            'next_check_at' => $now->copy()->subSecond(),
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));

        return DB::table('tenant_monitoring_configurations')->where('id', $id)->first();
    }

    private function probeResult(string $status): array
    {
        return [
            'status' => $status,
            'summary_code' => $status === 'healthy' ? 'database.connectivity.ok' : 'database.connectivity.failed',
            'details' => ['probe' => 'database_connectivity'],
            'duration_ms' => 1,
        ];
    }

    public function test_active_lease_is_not_reclaimed_and_expired_lease_is_recovered(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $this->configuration($tenant, [
            'lease_token' => (string) Str::uuid(),
            'lease_expires_at' => now()->addMinute(),
        ]);

        $executor = app(MonitoringExecutor::class);
        $this->assertSame(['claimed' => 0, 'completed' => 0, 'discarded_stale' => 0], $executor->runDue());

        DB::table('tenant_monitoring_configurations')->where('tenant_id', $tenant->id)->update([
            'lease_expires_at' => now()->subSecond(),
        ]);

        $result = $executor->runDue();
        $this->assertSame(1, $result['claimed']);
        $this->assertSame(1, $result['completed']);
        $this->assertNull(DB::table('tenant_monitoring_configurations')->where('tenant_id', $tenant->id)->value('lease_token'));
        $this->assertSame(1, DB::table('monitoring_checks')->where('tenant_id', $tenant->id)->count());
    }

    public function test_configuration_version_change_discards_in_flight_result(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $config = $this->configuration($tenant);
        $probe = \Mockery::mock(DatabaseConnectivityProbe::class);
        $probe->shouldReceive('run')->once()->andReturnUsing(function () use ($config) {
            DB::table('tenant_monitoring_configurations')->where('id', $config->id)
                ->update(['config_version' => 2]);
            return $this->probeResult('healthy');
        });
        app()->instance(DatabaseConnectivityProbe::class, $probe);

        $result = app(MonitoringExecutor::class)->runDue();
        $this->assertSame(1, $result['claimed']);
        $this->assertSame(0, $result['completed']);
        $this->assertSame(1, $result['discarded_stale']);
        $this->assertSame(0, DB::table('monitoring_checks')->where('tenant_id', $tenant->id)->count());
    }

    public function test_unhealthy_probe_opens_alert_and_healthy_probe_resolves_it(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $config = $this->configuration($tenant);
        $probe = \Mockery::mock(DatabaseConnectivityProbe::class);
        $probe->shouldReceive('run')->twice()->andReturn($this->probeResult('unhealthy'), $this->probeResult('healthy'));
        app()->instance(DatabaseConnectivityProbe::class, $probe);

        app(MonitoringExecutor::class)->runDue();
        $alert = DB::table('monitoring_alerts')->where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($alert);
        $this->assertSame('open', $alert->status);

        DB::table('tenant_monitoring_configurations')->where('id', $config->id)
            ->update(['next_check_at' => now()->subSecond()]);
        app(MonitoringExecutor::class)->runDue();

        $this->assertSame('resolved', DB::table('monitoring_alerts')->where('id', $alert->id)->value('status'));
        $this->assertSame(['opened', 'recovered'], DB::table('monitoring_alert_events')
            ->where('alert_id', $alert->id)->orderBy('sequence_number')->pluck('event_type')->all());
        $this->assertSame(2, DB::table('monitoring_checks')->where('tenant_id', $tenant->id)->count());
    }

    public function test_repeated_failure_reopens_resolved_alert_with_append_only_event(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $config = $this->configuration($tenant);
        $probe = \Mockery::mock(DatabaseConnectivityProbe::class);
        $probe->shouldReceive('run')->times(3)->andReturn(
            $this->probeResult('unhealthy'), $this->probeResult('healthy'), $this->probeResult('unhealthy')
        );
        app()->instance(DatabaseConnectivityProbe::class, $probe);
        $executor = app(MonitoringExecutor::class);

        $executor->runDue();
        DB::table('tenant_monitoring_configurations')->where('id', $config->id)->update(['next_check_at' => now()->subSecond()]);
        $executor->runDue();
        DB::table('tenant_monitoring_configurations')->where('id', $config->id)->update(['next_check_at' => now()->subSecond()]);
        $executor->runDue();

        $alert = DB::table('monitoring_alerts')->where('tenant_id', $tenant->id)->first();
        $this->assertSame('open', $alert->status);
        $this->assertSame(['opened', 'recovered', 'reopened'], DB::table('monitoring_alert_events')
            ->where('alert_id', $alert->id)->orderBy('sequence_number')->pluck('event_type')->all());
    }

    public function test_due_claims_are_deterministic_and_oldest_due_configuration_runs_first(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $older = $this->configuration($tenantA, ['next_check_at' => now()->subMinutes(3)]);
        $newer = $this->configuration($tenantB, ['next_check_at' => now()->subMinute()]);
        $probe = \Mockery::mock(DatabaseConnectivityProbe::class);
        $probe->shouldReceive('run')->twice()->andReturn($this->probeResult('healthy'), $this->probeResult('healthy'));
        app()->instance(DatabaseConnectivityProbe::class, $probe);

        $executor = app(MonitoringExecutor::class);
        $executor->runDue(1);
        $this->assertSame(1, DB::table('monitoring_checks')->where('configuration_id', $older->id)->count());
        $this->assertSame(0, DB::table('monitoring_checks')->where('configuration_id', $newer->id)->count());

        $executor->runDue(1);
        $this->assertSame(1, DB::table('monitoring_checks')->where('configuration_id', $older->id)->count());
        $this->assertSame(1, DB::table('monitoring_checks')->where('configuration_id', $newer->id)->count());
    }


    public function test_two_mysql_workers_skip_a_row_locked_by_the_other_worker(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Independent worker locking is verified on MySQL only.');
        }

        $primaryName = config('database.default');
        $workerName = 'monitoring_worker_two';
        config(["database.connections.{$workerName}" => config("database.connections.{$primaryName}")]);
        DB::purge($workerName);

        $fixtureTenantIds = [];

        try {
            // Create committed fixtures through worker two so both independent
            // connections can observe them despite RefreshDatabase's test transaction.
            config(['database.default' => $workerName]);
            $firstTenant = Tenant::factory()->create(['is_active' => true]);
            $secondTenant = Tenant::factory()->create(['is_active' => true]);
            $fixtureTenantIds = [(int) $firstTenant->id, (int) $secondTenant->id];
            $first = $this->configuration($firstTenant, ['next_check_at' => now()->subMinutes(2)]);
            $second = $this->configuration($secondTenant, ['next_check_at' => now()->subMinute()]);

            config(['database.default' => $primaryName]);
            $primary = DB::connection($primaryName);
            $primary->beginTransaction();
            $primary->table('tenant_monitoring_configurations')
                ->where('id', $first->id)->lockForUpdate()->first();

            config(['database.default' => $workerName]);
            $probe = \Mockery::mock(DatabaseConnectivityProbe::class);
            $probe->shouldReceive('run')->once()->andReturn($this->probeResult('healthy'));
            app()->instance(DatabaseConnectivityProbe::class, $probe);

            $result = app(MonitoringExecutor::class)->runDue(1);

            $this->assertSame(1, $result['claimed']);
            $this->assertSame(1, $result['completed']);
            $this->assertSame(0, DB::table('monitoring_checks')
                ->where('configuration_id', $first->id)->count());
            $this->assertSame(1, DB::table('monitoring_checks')
                ->where('configuration_id', $second->id)->count());
        } finally {
            config(['database.default' => $primaryName]);
            if (isset($primary) && $primary->transactionLevel() > 0) {
                $primary->rollBack();
            }

            // Worker-two fixtures are committed outside RefreshDatabase's
            // primary-connection transaction. Remove their dependent rows
            // explicitly so this concurrency test cannot pollute later tests.
            if ($fixtureTenantIds !== []) {
                $worker = DB::connection($workerName);
                $alertIds = $worker->table('monitoring_alerts')
                    ->whereIn('tenant_id', $fixtureTenantIds)
                    ->pluck('id');
                if ($alertIds->isNotEmpty()) {
                    $worker->table('monitoring_alert_events')
                        ->whereIn('alert_id', $alertIds)->delete();
                    $worker->table('monitoring_alerts')->whereIn('id', $alertIds)->delete();
                }
                // monitoring_checks is intentionally append-only. Deleting each
                // tenant's configuration cascades its check history at the FK
                // layer without issuing a forbidden direct DELETE against the
                // immutable history table.
                $worker->table('tenant_monitoring_configurations')->whereIn('tenant_id', $fixtureTenantIds)->delete();
                $worker->table('tenants')->whereIn('id', $fixtureTenantIds)->delete();
            }

            DB::purge($workerName);
        }
    }

}
