<?php

declare(strict_types=1);

namespace App\\Console\\Commands;

use App\\Jobs\\RunProviderHealthCheck;
use Illuminate\\Console\\Command;
use Illuminate\\Support\\Facades\\DB;

final class DispatchDueProviderHealthChecks extends Command
{
    protected $signature = 'provider-health:dispatch-due';
    protected $description = 'Queue bounded, opt-in provider health checks that are due.';

    public function handle(): int
    {
        $ids = DB::table('platform_integrations as i')
            ->join('platform_provider_adapters as a', 'a.id', '=', 'i.adapter_id')
            ->where('i.monitoring_enabled', true)->where('i.lifecycle_state', 'active')
            ->where('a.lifecycle_state', 'active')->whereNull('i.deleted_at')->whereNull('a.deleted_at')
            ->whereNotNull('i.next_health_check_at')->where('i.next_health_check_at', '<=', now())
            ->orderBy('i.next_health_check_at')->limit(100)->pluck('i.id');
        $queued = 0;
        foreach ($ids as $id) {
            $claimed = DB::table('platform_integrations')->where('id', $id)
                ->where('monitoring_enabled', true)->where('lifecycle_state', 'active')
                ->where('next_health_check_at', '<=', now())
                ->update(['next_health_check_at' => now()->addMinutes(15), 'updated_at' => now()]);
            if ($claimed) { RunProviderHealthCheck::dispatch((int) $id); $queued++; }
        }
        $this->info("Queued {$queued} provider health check(s).");
        return self::SUCCESS;
    }
}
