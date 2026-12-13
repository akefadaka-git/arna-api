<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;

final class RunProviderHealthCheck implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 12;

    public function __construct(public readonly int $integrationId) {}

    public function backoff(): array { return [30, 120]; }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('provider-health:' . $this->integrationId))->expireAfter(30)->dontRelease()];
    }

    public function handle(): void
    {
        $integration = DB::table('platform_integrations')->whereNull('deleted_at')->find($this->integrationId);
        if (!$integration || !(bool) $integration->monitoring_enabled || $integration->lifecycle_state !== 'active' || !$integration->adapter_id) return;
        $adapter = DB::table('platform_provider_adapters')->whereNull('deleted_at')->find($integration->adapter_id);
        if (!$adapter || $adapter->lifecycle_state !== 'active') return;

        $parts = parse_url((string) $integration->endpoint_url);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $allowed = json_decode((string) $adapter->allowed_hosts, true);
        $safe = is_array($parts) && ($parts['scheme'] ?? null) === 'https' && $host !== ''
            && is_array($allowed) && in_array($host, $allowed, true)
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment'])
            && (!isset($parts['port']) || $parts['port'] === 443) && filter_var($host, FILTER_VALIDATE_IP) === false;
        if (!$safe) {
            $this->record($integration, $adapter, 'unhealthy', null, null, 'endpoint_rejected');
            return;
        }

        $started = microtime(true);
        try {
            $response = Http::connectTimeout(2)->timeout(5)->withoutRedirecting()
                ->withOptions(['verify' => true])->acceptJson()
                ->get(rtrim((string) $integration->endpoint_url, '/') . $adapter->health_check_path);
            $status = $response->status();
            $state = $response->successful() ? 'healthy' : (($status >= 300 && $status < 400) ? 'degraded' : 'unhealthy');
            $error = $response->successful() ? null : 'http_' . $status;
        } catch (ConnectionException) {
            $status = null; $state = 'unhealthy'; $error = 'connection_failed';
        }
        $latency = (int) min(5000, round((microtime(true) - $started) * 1000));
        $this->record($integration, $adapter, $state, $status, $latency, $error);
    }

    private function record(object $integration, object $adapter, string $state, ?int $status, ?int $latency, ?string $error): void
    {
        $alertId = null;
        $notificationEventAt = null;
        DB::transaction(function () use ($integration, $adapter, $state, $status, $latency, $error, &$alertId, &$notificationEventAt): void {
            $row = DB::table('platform_integrations')->where('id', $this->integrationId)->lockForUpdate()->first();
            if (!$row || !(bool) $row->monitoring_enabled || $row->lifecycle_state !== 'active' || (int) $row->adapter_id !== (int) $adapter->id) return;
            $checked = now();
            $notificationEventAt = $checked;
            $evidence = ['integration_id' => $this->integrationId, 'adapter_id' => (int) $adapter->id, 'outcome' => $state, 'http_status' => $status, 'latency_ms' => $latency, 'checked_at' => $checked->toIso8601String()];
            $hash = hash('sha256', json_encode($evidence, JSON_THROW_ON_ERROR));
            $checkId = DB::table('platform_integration_health_checks')->insertGetId([
                'integration_id' => $this->integrationId, 'adapter_id' => $adapter->id, 'initiated_by' => null,
                'outcome' => $state, 'http_status' => $status, 'latency_ms' => $latency, 'error_code' => $error,
                'evidence_sha256' => $hash, 'checked_at' => $checked, 'created_at' => $checked, 'updated_at' => $checked,
            ]);
            $previous = (string) $row->health_state;
            DB::table('platform_integrations')->where('id', $this->integrationId)->update([
                'health_state' => $state, 'evidence_state' => 'verified_probe',
                'last_health_check_at' => $checked,
                'next_health_check_at' => $checked->copy()->addMinutes(max(15, min(1440, (int) $row->monitoring_interval_minutes))),
                'updated_at' => $checked,
            ]);
            if ($previous !== $state) {
                DB::table('platform_integration_health_state_history')->insert([
                    'integration_id' => $this->integrationId, 'from_state' => $previous, 'to_state' => $state,
                    'source' => 'scheduled', 'health_check_id' => $checkId, 'occurred_at' => $checked,
                    'created_at' => $checked, 'updated_at' => $checked,
                ]);
            }
            if (in_array($state, ['unhealthy', 'degraded'], true)) {
                $key = 'state:' . $state;
                $alert = DB::table('platform_integration_health_alerts')->where('integration_id', $this->integrationId)->where('alert_key', $key)->first();
                if (!$alert) {
                    $alertId = DB::table('platform_integration_health_alerts')->insertGetId([
                        'integration_id' => $this->integrationId, 'alert_key' => $key, 'state' => $state,
                        'severity' => $state === 'unhealthy' ? 'critical' : 'warning', 'occurrence_count' => 1,
                        'first_seen_at' => $checked, 'last_seen_at' => $checked, 'created_at' => $checked, 'updated_at' => $checked,
                    ]);
                } else {
                    $alertId = (int) $alert->id;
                    DB::table('platform_integration_health_alerts')->where('id', $alert->id)->update([
                        'occurrence_count' => (int) $alert->occurrence_count + 1, 'last_seen_at' => $checked,
                        'resolved_at' => null, 'updated_at' => $checked,
                    ]);
                }
            } elseif ($state === 'healthy') {
                DB::table('platform_integration_health_alerts')->where('integration_id', $this->integrationId)
                    ->whereNull('resolved_at')->update(['resolved_at' => $checked, 'updated_at' => $checked]);
            }
        });
        if ($alertId !== null) {
            DeliverProviderHealthAlertNotifications::dispatch($alertId, ($notificationEventAt ?? now())->toIso8601String())->afterCommit();
        }
    }
}
