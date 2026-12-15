<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MaaleArna\Arna\Core\Domains\Shareholder\Enums\HoldingDirection;
use MaaleArna\Arna\Core\Domains\Shareholder\Events\ShareHoldingChanged;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareHolding;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareClassService;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareHoldingService;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[$script, $holdingId, $actorId, $marker, $eventMarker] = $argv;
try {
    DB::connection()->getPdo();
    file_put_contents($marker, 'started');

    Event::listen(ShareHoldingChanged::class, function (ShareHoldingChanged $event) use ($eventMarker): void {
        file_put_contents($eventMarker, json_encode([
            'entry_id' => $event->entry->id,
            'balance_before' => $event->balanceBefore,
            'balance_after' => $event->balanceAfter,
        ], JSON_THROW_ON_ERROR));
    });

    $service = new ShareHoldingService(new ShareClassService());
    $entry = $service->recordEntry(
        ShareHolding::query()->findOrFail((int) $holdingId),
        HoldingDirection::In,
        25,
        'transfer_in',
        createdBy: (int) $actorId,
    );

    file_put_contents($marker, json_encode([
        'status' => 'ok',
        'entry_id' => $entry->id,
        'balance_before' => (string) $entry->balance_before,
        'balance_after' => (string) $entry->balance_after,
        'quantity' => (string) $entry->quantity,
    ], JSON_THROW_ON_ERROR));
    exit(0);
} catch (Throwable $e) {
    file_put_contents($marker, json_encode(['status' => 'error', 'error' => $e->getMessage()]));
    exit(1);
}
