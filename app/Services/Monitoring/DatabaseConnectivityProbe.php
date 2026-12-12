<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class DatabaseConnectivityProbe
{
    /**
     * The only registered probe in this increment. It executes a fixed,
     * read-only scalar query on the application's configured connection.
     */
    public function run(): array
    {
        $started = hrtime(true);

        try {
            DB::connection()->selectOne('SELECT 1 AS arna_monitor_probe');
            return [
                'status' => 'healthy',
                'summary_code' => 'database.connectivity.ok',
                'details' => ['probe' => 'database_connectivity'],
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            ];
        } catch (Throwable) {
            // Never persist exception text, SQL, hostnames, or credentials.
            return [
                'status' => 'unhealthy',
                'summary_code' => 'database.connectivity.failed',
                'details' => ['probe' => 'database_connectivity', 'reason_code' => 'connection_failed'],
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            ];
        }
    }
}
