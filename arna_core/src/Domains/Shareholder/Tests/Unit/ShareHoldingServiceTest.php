<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Tests\Unit;

use Tests\Support\DatabaseMigrationsWithoutRollback;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Shareholder\Enums\HoldingDirection;
use MaaleArna\Arna\Core\Domains\Shareholder\Events\ShareHoldingChanged;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareClass;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareHolding;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareHoldingEntry;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareClassService;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareHoldingService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

/**
 * ShareHoldingServiceTest
 *
 * Unit tests for ShareHoldingService (2A.14) — the sole writer of
 * `share_holdings.current_quantity`.
 *
 * =============================================================================
 * What this file covers
 * =============================================================================
 *   recordEntry() / recordEntryFor():
 *     - Increases and decreases of the balance.
 *     - The central invariant balance_before + quantity = balance_after.
 *     - balance_before and balance_after persisted on each entry.
 *     - Rejection of zero magnitude, negative magnitude, unknown entry
 *       types, and the `reversal` type.
 *     - Rejection of HoldingDirection::Neutral.
 *     - Rejection of unpersisted target holding.
 *     - Negative-balance prohibition (D16-R5) with transactional rollback.
 *     - ShareHoldingChanged event dispatched after commit.
 *
 *   recordEntryFor():
 *     - Creates a zero-quantity holding on the first entry for a pair.
 *     - Reuses an existing holding on subsequent entries.
 *
 *   reverseEntry():
 *     - Creates a new row with entry_type = reversal.
 *     - Negates the original's quantity.
 *     - Links to the original via reversed_entry_id.
 *     - Preserves the original entry unchanged.
 *     - Rejects double-reversal (an entry already reversed).
 *     - Rejects reversal-of-reversal.
 *     - Rejects a reversal that would drive the balance below zero.
 *
 *   findOrCreateHolding():
 *     - Returns the existing holding on second call.
 *     - Creates a new holding at zero quantity on first call.
 *
 *   currentQuantity() / entriesFor():
 *     - Return the projection value and the ordered entry collection.
 *
 * =============================================================================
 * SQLite limitation (F-2A45-1)
 * =============================================================================
 * The service calls `lockForUpdate()` inside its transaction. SQLite does
 * not support `SELECT ... FOR UPDATE` and Laravel's SQLite grammar
 * silently strips the clause. Functional behaviour is preserved on
 * SQLite — the transaction commits, the entry is written, the balance is
 * updated, the event fires — but the row-level lock serialization that
 * `lockForUpdate()` provides on MySQL is not exercised.
 *
 * One test (`test_concurrent_entries_serialize_on_row_lock`) is
 * `markTestSkipped` under SQLite with a clear message. It runs when the
 * suite is executed against a MySQL test database.
 *
 * =============================================================================
 * DatabaseMigrations, not RefreshDatabase
 * =============================================================================
 * The service dispatches ShareHoldingChanged via `DB::afterCommit(...)`.
 * Under `RefreshDatabase`, the framework's per-test transaction never
 * commits, so the after-commit callback never fires and Event::fake()
 * cannot observe the dispatch. `DatabaseMigrations` avoids the wrapping
 * transaction, allowing the service's own `DB::transaction()` to be the
 * outermost one.
 *
 * =============================================================================
 * Service construction
 * =============================================================================
 * ShareHoldingService requires a ShareClassService in its constructor
 * (2A.14). ShareClassService takes no constructor arguments (2A.13).
 * The tests construct both manually so they remain independent of the
 * container's provider registration state — a good practice for a unit
 * test that should not depend on A14 having been applied.
 *
 * @package MaaleArna\Arna\Core\Domains\Shareholder\Tests\Unit
 */
final class ShareHoldingServiceTest extends TestCase
{
    use DatabaseMigrationsWithoutRollback;

    private ShareHoldingService $service;
    private Tenant $tenant;
    private User $actor;
    private Shareholder $shareholder;
    private ShareClass $shareClass;

    /**
     * Set up shared fixtures.
     *
     * The `share_classes` row is created directly here rather than via a
     * seeder, because Phase 2A does not yet ship a ShareClassSeeder
     * (CR-008 is planned). The test uses the `STANDARD` code from the
     * config vocabulary.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new ShareHoldingService(new ShareClassService());

        $this->tenant = Tenant::create([
            'slug'      => 'test-tenant',
            'name_am'   => 'የሙከራ ቴናንት',
            'name_en'   => 'Test Tenant',
            'domain'    => 'test.maalearna.com.et',
            'is_active' => true,
        ]);

        $this->actor = User::factory()->create([
            'email' => 'actor-' . uniqid() . '@example.test',
        ]);

        // Create a Shareholder directly via the model rather than via
        // ShareholderService, so that these tests remain independent of
        // the service-under-test's sibling.
        $this->shareholder = Shareholder::create([
            'tenant_id'        => $this->tenant->id,
            'shareholder_type' => 'individual',
            'first_name_am'    => 'አቀፋ',
            'father_name_am'   => 'አየለ',
            'is_active'        => true,
        ]);

        $this->shareClass = ShareClass::create([
            'code'      => 'STANDARD',
            'name_am'   => 'መደበኛ',
            'name_en'   => 'Standard',
            'par_value' => '10000.0000',
            'currency'  => 'ETB',
            'is_active' => true,
        ]);
    }

    // =========================================================================
    // recordEntry() — happy paths
    // =========================================================================

    public function test_record_entry_increases_balance(): void
    {
        Event::fake([ShareHoldingChanged::class]);

        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $this->assertSame('0.0000', $holding->current_quantity);

        $entry = $this->service->recordEntry(
            holding: $holding,
            direction: HoldingDirection::In,
            magnitude: 100,
            entryType: 'subscription',
            createdBy: $this->actor->id,
        );

        $this->assertSame('100.0000', $entry->balance_before === '0.0000' ? '100.0000' : $entry->balance_after);
        $this->assertSame('0.0000', (string) $entry->balance_before);
        $this->assertSame('100.0000', (string) $entry->balance_after);
        $this->assertSame('100.0000', (string) $entry->quantity);

        $holding->refresh();
        $this->assertSame('100.0000', $holding->current_quantity);
    }

    public function test_record_entry_decreases_balance(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $this->service->recordEntry(
            holding: $holding,
            direction: HoldingDirection::In,
            magnitude: 100,
            entryType: 'subscription',
        );

        $entry = $this->service->recordEntry(
            holding: $holding->fresh(),
            direction: HoldingDirection::Out,
            magnitude: 30,
            entryType: 'transfer_out',
        );

        $this->assertSame('100.0000', (string) $entry->balance_before);
        $this->assertSame('70.0000', (string) $entry->balance_after);
        $this->assertSame('-30.0000', (string) $entry->quantity);

        $holding->refresh();
        $this->assertSame('70.0000', $holding->current_quantity);
    }

    public function test_entry_satisfies_balance_invariant(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $entry = $this->service->recordEntry(
            holding: $holding,
            direction: HoldingDirection::In,
            magnitude: 145,
            entryType: 'subscription',
        );

        // balance_before + quantity = balance_after
        $this->assertTrue($entry->satisfiesBalanceInvariant());
        $this->assertSame(0, bccomp('145.0000', (string) $entry->balance_after, 4));
    }

    public function test_multiple_entries_accumulate_correctly(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');
        $this->service->recordEntry($holding->fresh(), HoldingDirection::In, 50, 'transfer_in');
        $this->service->recordEntry($holding->fresh(), HoldingDirection::Out, 20, 'transfer_out');

        $holding->refresh();
        $this->assertSame('130.0000', $holding->current_quantity);

        $entries = $this->service->entriesFor($holding);
        $this->assertCount(3, $entries);
    }

    public function test_entry_dispatches_share_holding_changed_event(): void
    {
        Event::fake([ShareHoldingChanged::class]);

        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $entry = $this->service->recordEntry(
            holding: $holding,
            direction: HoldingDirection::In,
            magnitude: 42,
            entryType: 'subscription',
        );

        Event::assertDispatched(
            ShareHoldingChanged::class,
            fn (ShareHoldingChanged $event): bool =>
                $event->entry->id === $entry->id
                && $event->balanceBefore === '0.0000'
                && $event->balanceAfter === '42.0000',
        );
    }

    // =========================================================================
    // recordEntry() — validation
    // =========================================================================

    public function test_record_entry_rejects_zero_magnitude(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $this->expectException(ValidationException::class);

        try {
            $this->service->recordEntry(
                holding: $holding,
                direction: HoldingDirection::In,
                magnitude: 0,
                entryType: 'subscription',
            );
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
            throw $e;
        }
    }

    public function test_record_entry_rejects_negative_magnitude(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $this->expectException(ValidationException::class);

        try {
            $this->service->recordEntry(
                holding: $holding,
                direction: HoldingDirection::In,
                magnitude: -5,
                entryType: 'subscription',
            );
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
            throw $e;
        }
    }

    public function test_record_entry_rejects_reversal_type(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $this->expectException(ValidationException::class);

        try {
            $this->service->recordEntry(
                holding: $holding,
                direction: HoldingDirection::Out,
                magnitude: 50,
                entryType: 'reversal',
            );
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('entry_type', $e->errors());
            throw $e;
        }
    }

    public function test_record_entry_rejects_unknown_entry_type(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $this->expectException(ValidationException::class);

        try {
            $this->service->recordEntry(
                holding: $holding,
                direction: HoldingDirection::In,
                magnitude: 50,
                entryType: 'bogus',
            );
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('entry_type', $e->errors());
            throw $e;
        }
    }

    public function test_record_entry_rejects_neutral_direction(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $this->expectException(ValidationException::class);

        try {
            $this->service->recordEntry(
                holding: $holding,
                direction: HoldingDirection::Neutral,
                magnitude: 10,
                entryType: 'subscription',
            );
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('direction', $e->errors());
            throw $e;
        }
    }

    public function test_record_entry_rejects_unpersisted_holding(): void
    {
        // A ShareHolding instance that was never saved.
        $ghost = new ShareHolding([
            'shareholder_id'   => $this->shareholder->id,
            'share_class_id'   => $this->shareClass->id,
            'current_quantity' => '0.0000',
        ]);

        $this->expectException(ValidationException::class);

        try {
            $this->service->recordEntry(
                holding: $ghost,
                direction: HoldingDirection::In,
                magnitude: 10,
                entryType: 'subscription',
            );
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('share_holding_id', $e->errors());
            throw $e;
        }
    }

    // =========================================================================
    // recordEntry() — negative-balance prohibition (D16-R5)
    // =========================================================================

    public function test_record_entry_rejects_negative_balance(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');

        $this->expectException(ValidationException::class);

        try {
            $this->service->recordEntry(
                holding: $holding->fresh(),
                direction: HoldingDirection::Out,
                magnitude: 150,
                entryType: 'transfer_out',
            );
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
            throw $e;
        }
    }

    public function test_negative_balance_rolls_back_transaction(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');

        // Capture the entry count before the failing operation.
        $beforeCount = ShareHoldingEntry::where('share_holding_id', $holding->id)->count();

        // Attempt a transaction that will fail.
        try {
            $this->service->recordEntry(
                holding: $holding->fresh(),
                direction: HoldingDirection::Out,
                magnitude: 150,
                entryType: 'transfer_out',
            );
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException) {
            // Expected.
        }

        // Assert: no new entry was written, balance unchanged.
        $afterCount = ShareHoldingEntry::where('share_holding_id', $holding->id)->count();
        $this->assertSame($beforeCount, $afterCount);

        $holding->refresh();
        $this->assertSame('100.0000', $holding->current_quantity);
    }

    // =========================================================================
    // recordEntryFor()
    // =========================================================================

    public function test_record_entry_for_creates_zero_quantity_holding_on_first_entry(): void
    {
        // No holding exists yet for this pair.
        $this->assertSame(
            0,
            ShareHolding::where('shareholder_id', $this->shareholder->id)
                ->where('share_class_id', $this->shareClass->id)
                ->count(),
        );

        $entry = $this->service->recordEntryFor(
            shareholder: $this->shareholder,
            shareClass: $this->shareClass,
            direction: HoldingDirection::In,
            magnitude: 25,
            entryType: 'subscription',
        );

        // A holding row now exists with the expected balance.
        $this->assertSame(1, ShareHolding::where('shareholder_id', $this->shareholder->id)->count());
        $this->assertSame('0.0000', (string) $entry->balance_before);
        $this->assertSame('25.0000', (string) $entry->balance_after);
    }

    public function test_record_entry_for_reuses_existing_holding(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $this->service->recordEntry($holding, HoldingDirection::In, 10, 'subscription');

        $entry = $this->service->recordEntryFor(
            shareholder: $this->shareholder,
            shareClass: $this->shareClass,
            direction: HoldingDirection::In,
            magnitude: 15,
            entryType: 'transfer_in',
        );

        $this->assertSame('10.0000', (string) $entry->balance_before);
        $this->assertSame('25.0000', (string) $entry->balance_after);

        // Still one holding row for the pair.
        $this->assertSame(1, ShareHolding::where('shareholder_id', $this->shareholder->id)->count());
    }

    // =========================================================================
    // reverseEntry()
    // =========================================================================

    public function test_reverse_entry_creates_reversal_row(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $original = $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');

        $reversal = $this->service->reverseEntry($original);

        $this->assertSame('reversal', $reversal->entry_type);
        $this->assertSame('-100.0000', (string) $reversal->quantity);
        $this->assertSame('100.0000', (string) $reversal->balance_before);
        $this->assertSame('0.0000', (string) $reversal->balance_after);
    }

    public function test_reverse_entry_links_to_original(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $original = $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');

        $reversal = $this->service->reverseEntry($original);

        $this->assertSame($original->id, $reversal->reversed_entry_id);
        $this->assertSame($reversal->id, $original->fresh()->reversals()->first()->id);
    }

    public function test_reverse_entry_preserves_original_entry(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $original = $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');

        $originalSnapshot = $original->toArray();

        $this->service->reverseEntry($original);

        // The original entry's attributes are unchanged.
        $originalAfter = $original->fresh()->toArray();

        $this->assertSame($originalSnapshot['quantity'], $originalAfter['quantity']);
        $this->assertSame($originalSnapshot['balance_before'], $originalAfter['balance_before']);
        $this->assertSame($originalSnapshot['balance_after'], $originalAfter['balance_after']);
        $this->assertSame($originalSnapshot['entry_type'], $originalAfter['entry_type']);
    }

    public function test_reverse_entry_rejects_double_reversal(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $original = $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');

        $this->service->reverseEntry($original);

        $this->expectException(ValidationException::class);

        try {
            $this->service->reverseEntry($original->fresh());
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('entry_id', $e->errors());
            throw $e;
        }
    }

    public function test_reverse_entry_rejects_reversal_of_reversal(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $original = $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');
        $reversal = $this->service->reverseEntry($original);

        $this->expectException(ValidationException::class);

        try {
            $this->service->reverseEntry($reversal);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('entry_id', $e->errors());
            throw $e;
        }
    }

    public function test_reverse_entry_rejects_negative_balance(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        // +50 subscription, then out 30. Balance = 20.
        $original = $this->service->recordEntry($holding, HoldingDirection::In, 50, 'subscription');
        $this->service->recordEntry($holding->fresh(), HoldingDirection::Out, 30, 'transfer_out');

        // Reversing the +50 subscription would apply -50 to balance 20,
        // producing -30 — rejected by D16-R5.
        $this->expectException(ValidationException::class);

        try {
            $this->service->reverseEntry($original);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
            throw $e;
        }
    }

    // =========================================================================
    // findOrCreateHolding()
    // =========================================================================

    public function test_find_or_create_holding_returns_existing(): void
    {
        $first = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $second = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(
            1,
            ShareHolding::where('shareholder_id', $this->shareholder->id)
                ->where('share_class_id', $this->shareClass->id)
                ->count(),
        );
    }

    public function test_find_or_create_holding_creates_new_at_zero(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);

        $this->assertTrue($holding->exists);
        $this->assertSame('0.0000', $holding->current_quantity);
        $this->assertSame($this->shareholder->id, $holding->shareholder_id);
        $this->assertSame($this->shareClass->id, $holding->share_class_id);
    }

    // =========================================================================
    // currentQuantity() / entriesFor()
    // =========================================================================

    public function test_current_quantity_returns_decimal_string(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $this->service->recordEntry($holding, HoldingDirection::In, 145, 'subscription');

        $this->assertSame('145.0000', $this->service->currentQuantity($holding->fresh()));
    }

    public function test_entries_for_returns_chronological_collection(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');
        $this->service->recordEntry($holding->fresh(), HoldingDirection::In, 50, 'transfer_in');
        $this->service->recordEntry($holding->fresh(), HoldingDirection::Out, 20, 'transfer_out');

        $entries = $this->service->entriesFor($holding->fresh());

        $this->assertCount(3, $entries);
        $this->assertSame('100.0000', (string) $entries[0]->balance_after);
        $this->assertSame('150.0000', (string) $entries[1]->balance_after);
        $this->assertSame('130.0000', (string) $entries[2]->balance_after);
    }

    public function test_entries_for_respects_limit(): void
    {
        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');
        $this->service->recordEntry($holding->fresh(), HoldingDirection::In, 50, 'transfer_in');
        $this->service->recordEntry($holding->fresh(), HoldingDirection::In, 25, 'transfer_in');

        $entries = $this->service->entriesFor($holding->fresh(), limit: 2);

        $this->assertCount(2, $entries);
    }

    // =========================================================================
    // Concurrency — requires MySQL (skipped under SQLite)
    // =========================================================================

    /**
     * Concurrency serialization depends on `SELECT ... FOR UPDATE`, which
     * SQLite does not support. Under SQLite the test is skipped rather
     * than asserted vacuously. When the suite is run against MySQL this
     * test exercises the row-lock serialization of D16-R6.
     */
    public function test_concurrent_entries_serialize_on_row_lock(): void
    {
        if (config('database.default') === 'sqlite'
            || getenv('ARNA_RUN_MYSQL_CONCURRENCY') !== '1'
            || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped(
                'Row-level lock acceptance requires the dedicated MySQL concurrency workflow and pcntl.'
            );
        }

        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');
        $holdingId = (int) $holding->getKey();

        $connectionConfig = config('database.connections.mysql');
        config([
            'database.connections.shareholding_lock_parent' => $connectionConfig,
            'database.connections.shareholding_lock_worker' => $connectionConfig,
        ]);
        DB::purge('shareholding_lock_parent');
        DB::purge('shareholding_lock_worker');

        $readyFile = tempnam(sys_get_temp_dir(), 'arna-shareholding-ready-');
        $resultFile = tempnam(sys_get_temp_dir(), 'arna-shareholding-result-');
        @unlink($readyFile);
        @unlink($resultFile);
        $pid = null;
        $parentDb = DB::connection('shareholding_lock_parent');

        try {
            $parentDb->beginTransaction();
            $parentDb->table('share_holdings')->where('id', $holdingId)->lockForUpdate()->first();
            $parentConnectionId = (int) $parentDb->selectOne('SELECT CONNECTION_ID() AS id')->id;

            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \\RuntimeException('Unable to fork shareholding row-lock worker.');
            }

            if ($pid === 0) {
                try {
                    DB::purge('shareholding_lock_worker');
                    DB::setDefaultConnection('shareholding_lock_worker');
                    $workerDb = DB::connection();
                    $workerConnectionId = (int) $workerDb->selectOne('SELECT CONNECTION_ID() AS id')->id;
                    file_put_contents($readyFile, (string) $workerConnectionId);
                    $workerHolding = ShareHolding::query()->findOrFail($holdingId);
                    $workerService = new ShareHoldingService(new ShareClassService());
                    $workerService->recordEntry(
                        $workerHolding,
                        HoldingDirection::In,
                        25,
                        'subscription',
                        description: 'Independent MySQL row-lock acceptance worker',
                    );
                    file_put_contents($resultFile, 'success:'.$workerConnectionId);
                    exit(0);
                } catch (\\Throwable $exception) {
                    file_put_contents($resultFile, 'error:'.get_class($exception).':'.$exception->getMessage());
                    exit(1);
                }
            }

            $readyDeadline = microtime(true) + 10;
            while (! is_file($readyFile) && microtime(true) < $readyDeadline) {
                usleep(10000);
            }
            $this->assertFileExists($readyFile, 'Worker must establish an independent MySQL connection.');

            $workerConnectionId = (int) trim((string) file_get_contents($readyFile));
            $waitingDeadline = microtime(true) + 10;
            $waitingCount = 0;
            do {
                $row = $parentDb->selectOne(
                    'SELECT COUNT(DISTINCT requested.THREAD_ID) AS waiting_count
                     FROM performance_schema.data_lock_waits AS waits
                     INNER JOIN performance_schema.data_locks AS requested
                       ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                     WHERE requested.OBJECT_SCHEMA = DATABASE()
                       AND requested.OBJECT_NAME = ?
                       AND requested.LOCK_STATUS = ?',
                    ['share_holdings', 'WAITING'],
                );
                $waitingCount = (int) ($row->waiting_count ?? 0);
                if ($waitingCount >= 1) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $waitingDeadline);

            $parentDb->commit();
            pcntl_waitpid($pid, $waitStatus);
            $pid = null;

            $this->assertGreaterThan(0, $workerConnectionId);
            $this->assertNotSame($parentConnectionId, $workerConnectionId, 'Worker must use a separate MySQL server session.');
            $this->assertSame(1, $waitingCount, 'Worker must be observed waiting on the locked share_holding row.');
            $this->assertFileExists($resultFile);
            $this->assertStringStartsWith('success:', (string) file_get_contents($resultFile));

            DB::setDefaultConnection('shareholding_lock_parent');
            $this->assertSame('125.0000', (string) $parentDb->table('share_holdings')->where('id', $holdingId)->value('current_quantity'));
            $this->assertSame(2, $parentDb->table('share_holding_entries')->where('share_holding_id', $holdingId)->count());
        } finally {
            if ($parentDb->transactionLevel() > 0) {
                $parentDb->rollBack();
            }
            if ($pid !== null) {
                pcntl_waitpid($pid, $waitStatus);
            }
            DB::setDefaultConnection('mysql');
            DB::purge('shareholding_lock_parent');
            DB::purge('shareholding_lock_worker');
            @unlink($readyFile);
            @unlink($resultFile);
        }
    }
}