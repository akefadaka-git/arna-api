<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareholderNotificationDeliveryService;

final class RetryShareholderNotificationDeliveries extends Command
{
    protected $signature = 'shareholder:retry-notification-deliveries {--limit=100 : Maximum deliveries to retry (1–500)}';

    protected $description = 'Retry failed or pending tenant-scoped shareholder lifecycle notifications.';

    public function handle(ShareholderNotificationDeliveryService $deliveries): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $attempted = $deliveries->retryPending($limit);

        $this->info("Attempted {$attempted} shareholder notification delivery record(s).");

        return self::SUCCESS;
    }
}
