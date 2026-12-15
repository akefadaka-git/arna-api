<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Tests\Feature;

use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Shareholder\Enums\HoldingDirection;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareClass;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareHolding;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareHoldingEntry;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareClassService;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareHoldingService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\Support\DatabaseMigrationsWithoutRollback;
use Tests\TestCase;

final class ShareHoldingRowLockConcurrencyTest extends TestCase
{
    use DatabaseMigrationsWithoutRollback;

    public function test_independent_connection_serializes_concurrent_entries_and_preserves_ledger(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName(), 'This regression must run on MySQL.');
        $this->assertTrue(function_exists('proc_open'), 'The MySQL CI image must support isolated PHP worker processes.');

        $tenant = Tenant::create([
            'slug' => 'row-lock-' . bin2hex(random_bytes(4)),
            'name_am' => 'የሙከራ ቴናንት',
            'name_en' => 'Row Lock Test',
            'domain' => 'row-lock-' . bin2hex(random_bytes(4)) . '.test',
            'is_active' => true,
        ]);
        $actor = User::factory()->create(['email' => 'row-lock-' . bin2hex(random_bytes(4)) . '@example.test']);
        $shareholder = Shareholder::create([
            'tenant_id' => $tenant->id,
            'shareholder_type' => 'individual',
            'first_name_am' => 'አቀፋ',
            'father_name_am' => 'አየለ',
            'is_active' => true,
        ]);
        $shareClass = ShareClass::create([
            'code' => 'LOCK' . strtoupper(bin2hex(random_bytes(3))),
            'name_am' => 'መደበኛ',
            'name_en' => 'Standard',
            'par_value' => '10000.0000',
            'currency' => 'ETB',
            'is_active' => true,
        ]);

        $service = new ShareHoldingService(new ShareClassService());
        $holding = $service->findOrCreateHolding($shareholder, $shareClass);
        $service->recordEntry($holding, HoldingDirection::In, 100, 'subscription', createdBy: $actor->id);
        $holdingId = (int) $holding->id;

        $marker = tempnam(sys_get_temp_dir(), 'arna-shareholding-lock-');
        $workerLog = tempnam(sys_get_temp_dir(), 'arna-shareholding-worker-');
        $eventMarker = tempnam(sys_get_temp_dir(), 'arna-shareholding-event-');
        $this->assertNotFalse($marker);
        $this->assertNotFalse($workerLog);
        $this->assertNotFalse($eventMarker);
        @unlink($marker);

        $parent = DB::connection();
        $parent->beginTransaction();
        $parent->table('share_holdings')->where('id', $holdingId)->lockForUpdate()->first();

        $worker = base_path('tests/Support/shareholding-row-lock-worker.php');
        $process = proc_open(
            [PHP_BINARY, $worker, (string) $holdingId, (string) $actor->id, $marker, $eventMarker],
            [
                0 => ['pipe', 'r'],
                1 => ['file', $workerLog, 'a'],
                2 => ['file', $workerLog, 'a'],
            ],
            $pipes,
            base_path(),
        );

        if (!is_resource($process)) {
            $parent->rollBack();
            @unlink($marker);
            @unlink($workerLog);
            @unlink($eventMarker);
            $this->fail('Unable to start the independent PHP/MySQL writer process.');
        }
        fclose($pipes[0]);

        $deadline = microtime(true) + 10;
        $observedLockWait = false;
        while (microtime(true) < $deadline) {
            if (is_file($marker) && trim((string) file_get_contents($marker)) === 'started') {
                $waiting = (int) $parent->selectOne(
                    "SELECT COUNT(*) AS aggregate FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'"
                )->aggregate;
                if ($waiting > 0) {
                    $observedLockWait = true;
                    break;
                }
            }
            usleep(100000);
        }

        $parent->commit();
        $exitCode = proc_close($process);
        $childResult = is_file($marker) ? json_decode((string) file_get_contents($marker), true) : null;
        $eventResult = is_file($eventMarker) ? json_decode((string) file_get_contents($eventMarker), true) : null;
        $workerOutput = is_file($workerLog) ? (string) file_get_contents($workerLog) : '';
        @unlink($marker);
        @unlink($workerLog);
        @unlink($eventMarker);

        $this->assertTrue($observedLockWait, 'The independent writer never appeared in InnoDB LOCK WAIT while the parent held the holding row. Worker output: ' . $workerOutput);
        $this->assertSame(0, $exitCode, 'The independent writer process failed: ' . json_encode($childResult) . ' ' . $workerOutput);
        $this->assertSame('ok', $childResult['status'] ?? null, json_encode($childResult));
        $this->assertSame('100.0000', $childResult['balance_before']);
        $this->assertSame('125.0000', $childResult['balance_after']);
        $this->assertSame('25.0000', $childResult['quantity']);
        $this->assertSame($childResult['entry_id'], $eventResult['entry_id'] ?? null, 'ShareHoldingChanged must be emitted after the concurrent entry commits.');
        $this->assertSame('100.0000', $eventResult['balance_before'] ?? null);
        $this->assertSame('125.0000', $eventResult['balance_after'] ?? null);

        $holding->refresh();
        $this->assertSame('125.0000', (string) $holding->current_quantity);
        $entries = ShareHoldingEntry::query()->where('share_holding_id', $holdingId)->orderBy('id')->get();
        $this->assertCount(2, $entries);
        $this->assertSame('0.0000', (string) $entries[0]->balance_before);
        $this->assertSame('100.0000', (string) $entries[0]->balance_after);
        $this->assertSame('100.0000', (string) $entries[1]->balance_before);
        $this->assertSame('125.0000', (string) $entries[1]->balance_after);
        $this->assertSame('125.0000', bcadd((string) $entries[0]->quantity, (string) $entries[1]->quantity, 4));
        $this->assertSame(1, ShareHolding::query()
            ->where('shareholder_id', $shareholder->id)
            ->where('share_class_id', $shareClass->id)
            ->count());
        $this->assertSame(2, ShareHoldingEntry::query()->where('share_holding_id', $holdingId)->count());
    }
}
