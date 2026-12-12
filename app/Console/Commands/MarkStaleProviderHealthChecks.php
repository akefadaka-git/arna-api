<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\DeliverProviderHealthAlertNotifications;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class MarkStaleProviderHealthChecks extends Command
{
    protected $signature = 'provider-health:mark-stale';
    protected $description = 'Mark enabled provider monitoring stale after two missed intervals.';

    public function handle(): int
    {
        $rows = DB::table('platform_integrations')->where('monitoring_enabled', true)
            ->where('lifecycle_state', 'active')->whereNotNull('next_health_check_at')->where('next_health_check_at', '<=', now())
            ->where('health_state', '<>', 'stale')->orderBy('id')->limit(200)->get();
        $count = 0;
        foreach ($rows as $candidate) {
            $alertId = null;
            $notificationEventAt = null;
            DB::transaction(function () use ($candidate, &$count, &$alertId, &$notificationEventAt): void {
                $row = DB::table('platform_integrations')->where('id', $candidate->id)->lockForUpdate()->first();
                if (!$row || !(bool) $row->monitoring_enabled || $row->health_state === 'stale'
                    || !$row->next_health_check_at) return;
                $interval = max(15, min(1440, (int) $row->monitoring_interval_minutes));
                $staleAt = $row->last_health_check_at
                    ? Carbon::parse($row->last_health_check_at)->addMinutes($interval * 2)
                    : Carbon::parse($row->next_health_check_at)->addMinutes($interval);
                if (now()->lt($staleAt)) return;
                $at = now(); $notificationEventAt = $at; $from = (string) $row->health_state;
                DB::table('platform_integrations')->where('id', $row->id)->update(['health_state' => 'stale', 'updated_at' => $at]);
                DB::table('platform_integration_health_state_history')->insert([
                    'integration_id' => $row->id, 'from_state' => $from, 'to_state' => 'stale',
                    'source' => 'stale_detector', 'health_check_id' => null, 'occurred_at' => $at,
                    'created_at' => $at, 'updated_at' => $at,
                ]);
                $key = 'state:stale';
                $alert = DB::table('platform_integration_health_alerts')->where('integration_id', $row->id)->where('alert_key', $key)->first();
                if (!$alert) {
                    $alertId = DB::table('platform_integration_health_alerts')->insertGetId([
                        'integration_id' => $row->id, 'alert_key' => $key, 'state' => 'stale', 'severity' => 'warning',
                        'occurrence_count' => 1, 'first_seen_at' => $at, 'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at,
                    ]);
                } else {
                    $alertId = (int) $alert->id;
                    DB::table('platform_integration_health_alerts')->where('id', $alert->id)->update([
                        'occurrence_count' => (int) $alert->occurrence_count + 1,
                        'last_seen_at' => $at, 'resolved_at' => null, 'updated_at' => $at,
                    ]);
                }
                $count++;
            });
            if ($alertId !== null) {
                DeliverProviderHealthAlertNotifications::dispatch($alertId, ($notificationEventAt ?? now())->toIso8601String())->afterCommit();
            }
        }
        $this->info("Marked {$count} provider integration(s) stale.");
        return self::SUCCESS;
    }
}
