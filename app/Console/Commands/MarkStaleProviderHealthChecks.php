<?php

declare(strict_types=1);

namespace App\\Console\\Commands;

use Illuminate\\Console\\Command;
use Illuminate\\Support\\Facades\\DB;

final class MarkStaleProviderHealthChecks extends Command
{
    protected $signature = 'provider-health:mark-stale';
    protected $description = 'Mark enabled provider monitoring stale after two missed intervals.';

    public function handle(): int
    {
        $rows = DB::table('platform_integrations')->where('monitoring_enabled', true)
            ->where('lifecycle_state', 'active')->whereNotNull('last_health_check_at')
            ->whereNotNull('next_health_check_at')->where('next_health_check_at', '<=', now())
            ->where('health_state', '<>', 'stale')->orderBy('id')->limit(200)->get();
        $count = 0;
        foreach ($rows as $candidate) {
            DB::transaction(function () use ($candidate, &$count): void {
                $row = DB::table('platform_integrations')->where('id', $candidate->id)->lockForUpdate()->first();
                if (!$row || !(bool) $row->monitoring_enabled || $row->health_state === 'stale'
                    || !$row->last_health_check_at || !$row->next_health_check_at) return;
                $threshold = max(30, min(2880, (int) $row->monitoring_interval_minutes * 2));
                if (now()->lt(\\Illuminate\\Support\\Carbon::parse($row->last_health_check_at)->addMinutes($threshold))) return;
                $at = now(); $from = (string) $row->health_state;
                DB::table('platform_integrations')->where('id', $row->id)->update(['health_state' => 'stale', 'updated_at' => $at]);
                DB::table('platform_integration_health_state_history')->insert([
                    'integration_id' => $row->id, 'from_state' => $from, 'to_state' => 'stale',
                    'source' => 'stale_detector', 'health_check_id' => null, 'occurred_at' => $at,
                    'created_at' => $at, 'updated_at' => $at,
                ]);
                $key = 'state:stale';
                $alert = DB::table('platform_integration_health_alerts')->where('integration_id', $row->id)->where('alert_key', $key)->first();
                if (!$alert) DB::table('platform_integration_health_alerts')->insert([
                    'integration_id' => $row->id, 'alert_key' => $key, 'state' => 'stale', 'severity' => 'warning',
                    'occurrence_count' => 1, 'first_seen_at' => $at, 'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at,
                ]);
                $count++;
            });
        }
        $this->info("Marked {$count} provider integration(s) stale.");
        return self::SUCCESS;
    }
}
