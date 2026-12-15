<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Shareholder\\Tests\\Feature;

use Illuminate\\Support\\Facades\\DB;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Domains\\Shareholder\\Enums\\HoldingDirection;
use MaaleArna\\Arna\\Core\\Domains\\Shareholder\\Models\\ShareClass;
use MaaleArna\\Arna\\Core\\Domains\\Shareholder\\Models\\ShareHolding;
use MaaleArna\\Arna\\Core\\Domains\\Shareholder\\Models\\ShareHoldingEntry;
use MaaleArna\\Arna\\Core\\Domains\\Shareholder\\Models\\Shareholder;
use MaaleArna\\Arna\\Core\\Domains\\Shareholder\\Services\\ShareClassService;
use MaaleArna\\Arna\\Core\\Domains\\Shareholder\\Services\\ShareHoldingService;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant;
use Tests\\Support\\DatabaseMigrationsWithoutRollback;
use Tests\\TestCase;

final class ShareHoldingRowLockConcurrencyTest extends TestCase
{
    use DatabaseMigrationsWithoutRollback;

    public function test_independent_connection_serializes_concurrent_entries_and_preserves_ledger(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName(), 'This regression must run on MySQL.');
        $this->assertTrue(function_exists('pcntl_fork'), 'The MySQL CI image must provide pcntl for independent-process concurrency.');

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
        $this->assertNotFalse($marker);
        @unlink($marker);
        $parent = DB::connection();
        $parent->beginTransaction();
        $parent->table('share_holdings')->where('id', $holdingId)->lockForUpdate()->first();

        $pid = pcntl_fork();
        if ($pid === -1) {
            $parent->rollBack();
            @unlink($marker);
            $this->fail('Unable to fork the independent MySQL writer process.');
        }

        if ($pid === 0) {
            try {
                DB::purge();
                DB::reconnect();
                file_put_contents($marker, 'started');
                $childService = new ShareHoldingService(new ShareClassService());
                $entry = $childService->recordEntry(
                    ShareHolding::query()->findOrFail($holdingId),
                    HoldingDirection::In,
                    25,
                    'transfer_in',
                    createdBy: $actor->id,
                );
                file_put_contents($marker, json_encode([
                    'status' => 'ok',
                    'entry_id' => $entry->id,
                    'balance_before' => (string) $entry->balance_before,
                    'balance_after' => (string) $entry->balance_after,
                    'quantity' => (string) $entry->quantity,
                ], JSON_THROW_ON_ERROR));
                exit(0);
            } catch (\\Throwable $e) {
                file_put_contents($marker, json_encode(['status' => 'error', 'error' => $e->getMessage()]));
                exit(1);
            }
        }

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
        pcntl_waitpid($pid, $status);
        $childResult = is_file($marker) ? json_decode((string) file_get_contents($marker), true) : null;
        @unlink($marker);

        $this->assertTrue($observedLockWait, 'The independent writer never appeared in InnoDB LOCK WAIT while the parent held the holding row.');
        $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'The concurrent writer process failed: ' . json_encode($childResult));
        $this->assertSame('ok', $childResult['status'] ?? null, json_encode($childResult));
        $this->assertSame('100.0000', $childResult['balance_before']);
        $this->assertSame('125.0000', $childResult['balance_after']);
        $this->assertSame('25.0000', $childResult['quantity']);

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
