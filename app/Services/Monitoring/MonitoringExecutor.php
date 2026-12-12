<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MonitoringExecutor
{
    public function __construct(private readonly DatabaseConnectivityProbe $probe)
    {
    }

    /**
     * Claims due configurations in a short transaction, probes outside the
     * transaction, then commits history and alert state only if the lease and
     * configuration version still match the claimed snapshot.
     */
    public function runDue(int $limit = 25, int $leaseSeconds = 60): array
    {
        $limit = max(1, min(100, $limit));
        $leaseSeconds = max(10, min(300, $leaseSeconds));
        $claims = $this->claimDue($limit, $leaseSeconds);
        $completed = 0;
        $discarded = 0;

        foreach ($claims as $claim) {
            $result = $this->probe->run();
            $saved = $this->persistResult($claim, $result);
            $saved ? $completed++ : $discarded++;
        }

        return ['claimed' => count($claims), 'completed' => $completed, 'discarded_stale' => $discarded];
    }

    private function claimDue(int $limit, int $leaseSeconds): array
    {
        return DB::transaction(function () use ($limit, $leaseSeconds): array {
            $now = now();
            $query = DB::table('tenant_monitoring_configurations')
                ->where('enabled', true)
                ->where('monitor_key', 'database_connectivity')
                ->where(function ($q) use ($now): void {
                    $q->where(function ($due) use ($now): void {
                        $due->where('next_check_at', '<=', $now)
                            ->where(function ($lease) use ($now): void {
                                $lease->whereNull('lease_token')
                                    ->orWhere('lease_expires_at', '<=', $now);
                            });
                    })->orWhere(function ($expired) use ($now): void {
                        $expired->whereNotNull('lease_token')
                            ->where('lease_expires_at', '<=', $now);
                    });
                })
                ->orderBy('next_check_at')
                ->limit($limit);

            // MySQL workers skip rows already claimed by another scheduler.
            if (DB::connection()->getDriverName() === 'mysql') {
                $query->lock('for update skip locked');
            } else {
                $query->lockForUpdate();
            }

            $rows = $query->get();
            $claims = [];

            foreach ($rows as $row) {
                $token = (string) Str::uuid();
                $updated = DB::table('tenant_monitoring_configurations')
                    ->where('id', $row->id)
                    ->where('config_version', $row->config_version)
                    ->where('enabled', true)
                    ->where(function ($q) use ($now): void {
                        $q->where(function ($due) use ($now): void {
                            $due->where('next_check_at', '<=', $now)
                                ->where(function ($lease) use ($now): void {
                                    $lease->whereNull('lease_token')
                                        ->orWhere('lease_expires_at', '<=', $now);
                                });
                        })->orWhere(function ($expired) use ($now): void {
                            $expired->whereNotNull('lease_token')
                                ->where('lease_expires_at', '<=', $now);
                        });
                    })
                    ->update([
                        'lease_token' => $token,
                        'lease_expires_at' => $now->copy()->addSeconds($leaseSeconds),
                        'last_claimed_at' => $now,
                        'updated_at' => $now,
                    ]);

                if ($updated === 1) {
                    $claims[] = [
                        'configuration_id' => (int) $row->id,
                        'tenant_id' => (int) $row->tenant_id,
                        'monitor_key' => (string) $row->monitor_key,
                        'config_version' => (int) $row->config_version,
                        'lease_token' => $token,
                        'interval_seconds' => (int) $row->interval_seconds,
                    ];
                }
            }

            return $claims;
        }, 3);
    }

    private function persistResult(array $claim, array $result): bool
    {
        return DB::transaction(function () use ($claim, $result): bool {
            $config = DB::table('tenant_monitoring_configurations')
                ->where('id', $claim['configuration_id'])
                ->where('tenant_id', $claim['tenant_id'])
                ->lockForUpdate()
                ->first();

            if ($config === null
                || ! (bool) $config->enabled
                || (int) $config->config_version !== $claim['config_version']
                || ! hash_equals((string) ($config->lease_token ?? ''), $claim['lease_token'])
                || $config->lease_expires_at === null
                || now()->parse($config->lease_expires_at)->isPast()) {
                return false;
            }

            $checkedAt = now();
            DB::table('monitoring_checks')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $claim['tenant_id'],
                'configuration_id' => $claim['configuration_id'],
                'monitor_key' => $claim['monitor_key'],
                'status' => $result['status'],
                'checked_at' => $checkedAt,
                'duration_ms' => $result['duration_ms'],
                'summary_code' => $result['summary_code'],
                'details' => json_encode($result['details'], JSON_THROW_ON_ERROR),
                'config_version' => $claim['config_version'],
                'correlation_id' => $claim['lease_token'],
                'created_at' => $checkedAt,
            ]);

            $this->transitionAlert($claim['tenant_id'], $claim['monitor_key'], $result['status'], $checkedAt);

            DB::table('tenant_monitoring_configurations')
                ->where('id', $claim['configuration_id'])
                ->where('lease_token', $claim['lease_token'])
                ->update([
                    'next_check_at' => $checkedAt->copy()->addSeconds((int) $config->interval_seconds),
                    'lease_token' => null,
                    'lease_expires_at' => null,
                    'updated_at' => $checkedAt,
                ]);

            return true;
        }, 3);
    }

    private function transitionAlert(int $tenantId, string $monitorKey, string $status, $at): void
    {
        $fingerprint = 'monitor:' . $monitorKey;
        $alert = DB::table('monitoring_alerts')
            ->where('tenant_id', $tenantId)
            ->where('fingerprint', $fingerprint)
            ->lockForUpdate()
            ->first();

        if ($status === 'unhealthy') {
            if ($alert === null) {
                $alertId = (string) Str::uuid();
                DB::table('monitoring_alerts')->insert([
                    'id' => $alertId, 'tenant_id' => $tenantId, 'fingerprint' => $fingerprint,
                    'monitor_key' => $monitorKey, 'status' => 'open', 'severity' => 'critical',
                    'title_code' => 'monitor.database.unavailable',
                    'summary' => null, 'opened_at' => $at, 'created_at' => $at, 'updated_at' => $at,
                ]);
                $this->appendAlertEvent($tenantId, $alertId, 'opened', null, 'open', $at);
                return;
            }

            if ($alert->status === 'resolved') {
                DB::table('monitoring_alerts')->where('id', $alert->id)->update([
                    'status' => 'open', 'severity' => 'critical', 'opened_at' => $at,
                    'acknowledged_at' => null, 'acknowledged_by' => null,
                    'resolved_at' => null, 'resolved_by' => null, 'updated_at' => $at,
                ]);
                $this->appendAlertEvent($tenantId, $alert->id, 'reopened', 'resolved', 'open', $at);
            }
            return;
        }

        if ($status === 'healthy' && $alert !== null && $alert->status !== 'resolved') {
            DB::table('monitoring_alerts')->where('id', $alert->id)->update([
                'status' => 'resolved', 'resolved_at' => $at, 'resolved_by' => null, 'updated_at' => $at,
            ]);
            $this->appendAlertEvent($tenantId, $alert->id, 'recovered', $alert->status, 'resolved', $at);
        }
    }

    private function appendAlertEvent(int $tenantId, string $alertId, string $event, ?string $from, string $to, $at): void
    {
        $sequence = ((int) DB::table('monitoring_alert_events')
            ->where('tenant_id', $tenantId)->where('alert_id', $alertId)->max('sequence_number')) + 1;

        DB::table('monitoring_alert_events')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'alert_id' => $alertId,
            'sequence_number' => $sequence, 'actor_id' => null, 'event_type' => $event,
            'from_status' => $from, 'to_status' => $to, 'reason' => null, 'occurred_at' => $at,
        ]);
    }
}
