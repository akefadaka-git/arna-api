<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Monitoring\MonitoringExecutor;
use Illuminate\Console\Command;

final class RunDueMonitoringChecks extends Command
{
    protected $signature = 'arna:monitoring:run-due {--limit=25 : Maximum tenant configurations to claim}';

    protected $description = 'Run due tenant monitoring checks using the registered probe allowlist';

    public function handle(MonitoringExecutor $executor): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 100) {
            $this->error('Limit must be between 1 and 100. No checks were claimed.');
            return self::INVALID;
        }

        $result = $executor->runDue($limit);
        $this->info(sprintf(
            'Monitoring executor: %d claimed, %d completed, %d stale results discarded.',
            $result['claimed'],
            $result['completed'],
            $result['discarded_stale'],
        ));

        return self::SUCCESS;
    }
}
