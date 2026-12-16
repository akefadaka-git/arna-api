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
    // Concurrency — genuine independent MySQL session row-lock coverage
    // =========================================================================

    /**
     * Proves that recordEntry() waits for the holding row lock held by a
     * separate MySQL session, then commits against the refreshed balance.
     * SQLite is deliberately skipped because it does not implement FOR UPDATE.
     */
    /**
     * Uses a clean PHP worker process so the contender never inherits the
     * PHPUnit process's live PDO socket; both server sessions remain independent.
     */
    public function test_concurrent_entries_serialize_on_row_lock(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Row-level locking requires MySQL; SQLite does not support SELECT ... FOR UPDATE.');
        }
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('Independent MySQL row-lock verification requires proc_open.');
        }

        $holding = $this->service->findOrCreateHolding($this->shareholder, $this->shareClass);
        $this->service->recordEntry($holding, HoldingDirection::In, 100, 'subscription');

        $parentConnection = DB::connection();
        $parentConnectionId = (int) $parentConnection->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $parentConnection->beginTransaction();
        $parentConnection->table('share_holdings')
            ->where('id', $holding->id)
            ->lockForUpdate()
            ->first();

        $startedPath = tempnam(sys_get_temp_dir(), 'arna-share-lock-ready-');
        $resultPath = tempnam(sys_get_temp_dir(), 'arna-share-lock-result-');
        $stdoutPath = tempnam(sys_get_temp_dir(), 'arna-share-lock-stdout-');
        $stderrPath = tempnam(sys_get_temp_dir(), 'arna-share-lock-stderr-');
        if (
            $startedPath === false
            || $resultPath === false
            || $stdoutPath === false
            || $stderrPath === false
        ) {
            $parentConnection->commit();
            $this->fail('Unable to allocate temporary files for the ShareHolding row-lock test.');
        }
        @unlink($startedPath);
        @unlink($resultPath);

        $workerProcess = null;
        $workerProcessClosed = false;
        $observerConnectionName = 'share_holding_lock_observer';
        $observerConnection = null;
        try {
            // Observe InnoDB transaction state through a third, autocommit
            // session. The parent session owns the row lock and must not also
            // be used to inspect the wait: its open transaction can retain a
            // stale metadata view while the contender is blocked.
            $defaultConnectionName = (string) config('database.default');
            $observerConfig = config('database.connections.' . $defaultConnectionName);
            config(['database.connections.' . $observerConnectionName => $observerConfig]);
            DB::purge($observerConnectionName);
            $observerConnection = DB::connection($observerConnectionName);

            // Start a clean PHP process rather than forking PHPUnit's live PDO
            // session. A fork inherits the parent's socket descriptor and PHP
            // shutdown can send COM_QUIT on that shared server session.
            $workerScript = <<<'PHP'
            try {
                $root = getcwd();
                require $root.'/vendor/autoload.php';
                $app = require $root.'/bootstrap/app.php';
                $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

                \Illuminate\Support\Facades\Event::fake();
                $workerDb = \Illuminate\Support\Facades\DB::connection();
                $workerConnectionId = (int) $workerDb->selectOne('SELECT CONNECTION_ID() AS id')->id;
                file_put_contents(getenv('ARNA_SHAREHOLDING_READY_PATH'), json_encode([
                    'connection_id' => $workerConnectionId,
                    'holding_id' => (int) getenv('ARNA_SHAREHOLDING_HOLDING_ID'),
                ], JSON_THROW_ON_ERROR));

                $workerHolding = \MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareHolding::query()
                    ->findOrFail((int) getenv('ARNA_SHAREHOLDING_HOLDING_ID'));
                $entry = (new \MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareHoldingService(
                    new \MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareClassService()
                ))->recordEntry(
                    holding: $workerHolding,
                    direction: \MaaleArna\Arna\Core\Domains\Shareholder\Enums\HoldingDirection::In,
                    magnitude: 50,
                    entryType: 'transfer_in',
                    createdBy: (int) getenv('ARNA_SHAREHOLDING_ACTOR_ID'),
                );

                file_put_contents(getenv('ARNA_SHAREHOLDING_RESULT_PATH'), json_encode([
                    'ok' => true,
                    'connection_id' => $workerConnectionId,
                    'balance_before' => (string) $entry->balance_before,
                    'balance_after' => (string) $entry->balance_after,
                    'quantity' => (string) $entry->quantity,
                ], JSON_THROW_ON_ERROR));
                exit(0);
            } catch (\Throwable $exception) {
                file_put_contents(getenv('ARNA_SHAREHOLDING_RESULT_PATH'), json_encode([
                    'ok' => false,
                    'error' => $exception::class.': '.$exception->getMessage(),
                ], JSON_THROW_ON_ERROR));
                fwrite(STDERR, $exception->__toString().PHP_EOL);
                exit(1);
            }
            PHP;

            $workerEnvironment = getenv();
            $workerEnvironment['ARNA_SHAREHOLDING_READY_PATH'] = $startedPath;
            $workerEnvironment['ARNA_SHAREHOLDING_RESULT_PATH'] = $resultPath;
            $workerEnvironment['ARNA_SHAREHOLDING_HOLDING_ID'] = (string) $holding->id;
            $workerEnvironment['ARNA_SHAREHOLDING_ACTOR_ID'] = (string) $this->actor->id;

            $workerProcess = proc_open(
                [PHP_BINARY, '-r', $workerScript],
                [
                    0 => ['pipe', 'r'],
                    1 => ['file', $stdoutPath, 'a'],
                    2 => ['file', $stderrPath, 'a'],
                ],
                $workerPipes,
                base_path(),
                $workerEnvironment,
            );
            $this->assertIsResource($workerProcess, 'The independent ShareHolding worker process must start.');
            fclose($workerPipes[0]);

            $readyDeadline = microtime(true) + 15;
            while (!is_file($startedPath) && microtime(true) < $readyDeadline) {
                usleep(10000);
            }
            $this->assertFileExists($startedPath, 'The independent worker must connect before the lock-wait assertion.');
            $workerReady = json_decode((string) file_get_contents($startedPath), true, 512, JSON_THROW_ON_ERROR);
            $workerConnectionId = (int) $workerReady['connection_id'];
            $this->assertNotSame($parentConnectionId, $workerConnectionId, 'The contender must use a distinct MySQL server session.');

            // Confirm that MySQL itself reports the independent writer waiting
            // on the row lock held by the parent session.
            $lockWaitDeadline = microtime(true) + 20;
            $observedLockWait = false;
            do {
                $transaction = $observerConnection->selectOne(
                    'SELECT COUNT(*) AS wait_count
                     FROM performance_schema.data_lock_waits AS waits
                     INNER JOIN performance_schema.threads AS requesting
                         ON requesting.THREAD_ID = waits.REQUESTING_THREAD_ID
                     INNER JOIN performance_schema.threads AS blocking
                         ON blocking.THREAD_ID = waits.BLOCKING_THREAD_ID
                     WHERE requesting.PROCESSLIST_ID = ?
                       AND blocking.PROCESSLIST_ID = ?',
                    [$workerConnectionId, $parentConnectionId],
                );
                if ((int) ($transaction->wait_count ?? 0) > 0) {
                    $observedLockWait = true;
                    break;
                }
                usleep(50000);
            } while (microtime(true) < $lockWaitDeadline);

            // Release the row; the worker must then commit against the refreshed
            // 100.0000 balance and append exactly one ledger entry.
            $parentConnection->commit();
            $workerExitCode = proc_close($workerProcess);
            $workerProcessClosed = true;
            $workerResult = is_file($resultPath)
                ? json_decode((string) file_get_contents($resultPath), true, 512, JSON_THROW_ON_ERROR)
                : ['ok' => false, 'error' => 'Worker exited without writing its result payload.'];

            $this->assertTrue(
                $observedLockWait,
                'MySQL must report the independent writer waiting on the held ShareHolding row. Worker: '
                    .json_encode($workerResult, JSON_UNESCAPED_SLASHES)
                    .' stderr: '.(string) file_get_contents($stderrPath),
            );
            $this->assertSame(0, $workerExitCode, json_encode($workerResult, JSON_UNESCAPED_SLASHES));
            $this->assertTrue($workerResult['ok'] ?? false, json_encode($workerResult, JSON_UNESCAPED_SLASHES));
            $this->assertSame($workerConnectionId, (int) $workerResult['connection_id']);
            $this->assertSame('100.0000', $workerResult['balance_before']);
            $this->assertSame('150.0000', $workerResult['balance_after']);
            $this->assertSame('50.0000', $workerResult['quantity']);

            $holding->refresh();
            $this->assertSame('150.0000', (string) $holding->current_quantity);
            $this->assertSame(
                2,
                ShareHoldingEntry::query()->where('share_holding_id', $holding->id)->count(),
                'The serialized writer must append exactly one additional ledger entry.',
            );
        } finally {
            if ($parentConnection->transactionLevel() > 0) {
                $parentConnection->commit();
            }
            if (is_resource($workerProcess) && !$workerProcessClosed) {
                $status = proc_get_status($workerProcess);
                if ($status['running']) {
                    proc_terminate($workerProcess);
                }
                proc_close($workerProcess);
            }
            if ($observerConnection !== null) {
                DB::disconnect($observerConnectionName);
                DB::purge($observerConnectionName);
            }
            @unlink($startedPath);
            @unlink($resultPath);
            @unlink($stdoutPath);
            @unlink($stderrPath);
        }
    }
}
