<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Finance\Models\AccountingPeriod;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalEntry;
use MaaleArna\Arna\Core\Domains\Finance\Services\OpeningBalanceService;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalSourceEntityMapping;
use MaaleArna\Arna\Core\Domains\Finance\Models\LedgerAccount;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Domains\Finance\Services\AccountingPeriodService;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalEntryService;
use MaaleArna\Arna\Core\Domains\Finance\Services\SourceLegalEntityMappingService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

/**
 * MySQL-only concurrency regressions. Each worker reconnects to MySQL after
 * fork, and the parent deliberately holds the contested row lock while the
 * second worker starts. These tests exercise independent database sessions.
 */
final class FinanceGeneralLedgerConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function beginDatabaseTransaction()
    {
        // Forked MySQL workers must see committed fixture rows. The CI database
        // is disposable, so this class deliberately does not wrap tests in a transaction.
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('GL-20 concurrency tests require MySQL and pcntl.');
        }

        // Keep Finance evidence fixtures off the shared default local disk so
        // later Documents tests start with an empty storage namespace.
        Storage::fake('local');
        Storage::fake('finance-evidence-test');
        config(['arna.documents.evidence_disk' => 'finance-evidence-test']);
    }

    #[Test]
    public function concurrent_post_attempts_on_one_draft_commit_exactly_once(): void
    {
        [$tenant, $actor, $entity, $period, $cash, $equity] = $this->fixture();
        $draft = $this->draft($tenant, $actor, $entity, $cash, $equity, 'GL20-POST-ONCE');

        $post = static fn () => app(JournalEntryService::class)->post(
            (int) $tenant->id,
            (int) $actor->id,
            (int) $draft->id,
        );

        $results = $this->raceWithRowLock('journal_entries', (int) $draft->id, $post, $post);
        $this->assertSame(1, count(array_filter($results, static fn (array $r): bool => $r['outcome'] === 'success')));
        $this->assertSame(1, count(array_filter($results, static fn (array $r): bool => $r['outcome'] === 'exception')));
        $this->assertSame(JournalEntry::POSTED, $draft->fresh()->status);
        $this->assertSame(1, JournalEntry::query()->whereKey($draft->id)->where('status', JournalEntry::POSTED)->count());
    }

    #[Test]
    public function concurrent_reversal_requests_create_only_one_linked_reversal(): void
    {
        [$tenant, $actor, $entity, $period, $cash, $equity] = $this->fixture();
        $draft = $this->draft($tenant, $actor, $entity, $cash, $equity, 'GL20-REVERSAL-ORIGINAL');
        $original = app(JournalEntryService::class)->post((int) $tenant->id, (int) $actor->id, (int) $draft->id);

        $reverse = static fn () => app(JournalEntryService::class)->reverse(
            (int) $tenant->id,
            (int) $actor->id,
            (int) $original->id,
            'GL20-REVERSAL-ONCE',
            '2026-10-02',
            'Concurrent reversal regression',
        );

        $results = $this->raceWithRowLock('journal_entries', (int) $original->id, $reverse, $reverse);
        $this->assertSame(2, count(array_filter($results, static fn (array $r): bool => $r['outcome'] === 'success')));
        $this->assertSame(1, JournalEntry::query()
            ->where('tenant_id', $tenant->id)
            ->where('legal_entity_id', $entity->id)
            ->where('reversal_of_id', $original->id)
            ->count());
        $this->assertSame(JournalEntry::REVERSED, $original->fresh()->status);
    }

    #[Test]
    public function concurrent_mapping_approvals_transition_one_pending_mapping_once(): void
    {
        [$tenant, $actor, $entity] = $this->fixture();
        $actor->forceFill(['default_tenant_id' => $tenant->id])->save();
        $sourceId = $this->createShareHoldingEntry((int) $tenant->id, 'GL20 Mapping Source');
        $mapping = JournalSourceEntityMapping::query()->create([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'source_type' => 'shareholder',
            'source_id' => (string) $sourceId,
            'created_by' => $actor->id,
            'mapping_reason' => 'GL-20 concurrency approval fixture',
        ]);

        $this->app->instance('request', Request::create('/gl20-mapping-approval'));
        app(TenantContextService::class)->setTenantById((int) $tenant->id);
        auth()->setUser($actor);
        $this->assertSame((int) $tenant->id, (int) arna_tenant_id());

        $approve = static function () use ($actor, $mapping): JournalSourceEntityMapping {
            Gate::before(static fn ($user, $ability): bool => true);
            $freshActor = User::query()->findOrFail((int) $actor->id);
            auth()->setUser($freshActor);
            return app(SourceLegalEntityMappingService::class)->approve(
                (int) $mapping->id,
                $freshActor,
                'GL-20 concurrent approval regression',
            );
        };

        $results = $this->raceWithRowLock('journal_source_entity_mappings', (int) $mapping->id, $approve, $approve);
        $this->assertSame(1, count(array_filter($results, static fn (array $r): bool => $r['outcome'] === 'success')));
        $this->assertSame(1, JournalSourceEntityMapping::query()
            ->whereKey($mapping->id)
            ->where('status', JournalSourceEntityMapping::STATUS_APPROVED)
            ->whereNotNull('approved_by')
            ->whereNotNull('approved_at')
            ->count());
    }

    #[Test]
    public function period_close_and_post_race_never_posts_into_a_closed_period(): void
    {
        [$tenant, $actor, $entity, $period, $cash, $equity] = $this->fixture();
        $draft = $this->draft($tenant, $actor, $entity, $cash, $equity, 'GL20-CLOSE-POST-RACE');

        $close = static fn () => app(AccountingPeriodService::class)->close(
            (int) $tenant->id,
            (int) $actor->id,
            (int) $period->id,
            'GL-20 close versus post race',
        );
        $post = static fn () => app(JournalEntryService::class)->post(
            (int) $tenant->id,
            (int) $actor->id,
            (int) $draft->id,
        );

        $results = $this->raceWithRowLock('accounting_periods', (int) $period->id, $close, $post);
        $this->assertSame(1, count(array_filter($results, static fn (array $r): bool => $r['outcome'] === 'exception')));
        $this->assertSame(1, count(array_filter($results, static fn (array $r): bool => $r['outcome'] === 'success')));
        $this->assertSame(AccountingPeriod::OPEN, $period->fresh()->status);
        $this->assertSame(JournalEntry::POSTED, $draft->fresh()->status);
        $this->assertSame(AccountingPeriod::OPEN, $draft->fresh()->period->status);
    }

    #[Test]
    public function concurrent_imports_of_one_source_create_exactly_one_opening_balance(): void
    {
        [$tenant, $actor, $entity, $period, $cash, $equity] = $this->fixture();
        $approver = User::factory()->create();
        $sourceId = $this->createShareHoldingEntry((int) $tenant->id, 'GL20 Opening Balance Source');
        $mapping = JournalSourceEntityMapping::query()->create([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'source_type' => 'shareholder',
            'source_id' => (string) $sourceId,
            'created_by' => $actor->id,
            'mapping_reason' => 'GL-20 concurrent opening-balance fixture',
        ]);
        $mapping->forceFill([
            'status' => JournalSourceEntityMapping::STATUS_APPROVED,
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ])->save();

        // Both independent workers use one authoritative private File Management
        // version. The Documents lifecycle serializes its capture and verifies
        // the immutable snapshot before either Finance transaction can proceed.
        $evidenceBytes = 'GL-20 concurrent opening-balance evidence for source '.$sourceId;
        $evidencePath = 'documents/finance/gl20-opening-balance-'.bin2hex(random_bytes(6)).'.pdf';
        Storage::disk('local')->put($evidencePath, $evidenceBytes);
        $evidenceFileId = (int) DB::table('files')->insertGetId([
            'tenant_id' => $tenant->id,
            'user_id' => $actor->id,
            'original_name' => 'gl20-opening-balance-evidence.pdf',
            'name' => 'gl20-opening-balance-evidence.pdf',
            'size' => strlen($evidenceBytes),
            'path' => $evidencePath,
            'disk' => 'local',
            'version' => 1,
            'status' => 'published',
            'is_public' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $import = static function (string $key) use ($tenant, $actor, $entity, $cash, $equity, $sourceId, $evidenceFileId): JournalEntry {
            return app(OpeningBalanceService::class)->createDraft(
                (int) $tenant->id,
                (int) $actor->id,
                [
                    'legal_entity_id' => $entity->id,
                    'journal_number' => strtoupper($key),
                    'effective_date' => '2026-10-01',
                    'description' => 'Concurrent source import',
                    'currency' => 'ETB',
                    'idempotency_key' => $key,
                ],
                [
                    ['account_id' => $cash->id, 'debit_amount' => '10.0000', 'credit_amount' => '0'],
                    ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '10.0000'],
                ],
                [
                    'source_record_type' => 'shareholder',
                    'source_reference' => (string) $sourceId,
                    'evidence_file_id' => $evidenceFileId,
                    'evidence_file_version' => 1,
                ],
            );
        };

        $results = $this->raceWithRowLock(
            'journal_source_entity_mappings',
            (int) $mapping->id,
            static fn () => $import('gl20-opening-import-a'),
            static fn () => $import('gl20-opening-import-b'),
        );

        $this->assertSame(1, count(array_filter($results, static fn (array $r): bool => $r['outcome'] === 'success')));
        $this->assertSame(1, count(array_filter($results, static fn (array $r): bool => $r['outcome'] === 'exception')));
        $this->assertSame(1, JournalEntry::query()
            ->where('tenant_id', $tenant->id)
            ->where('legal_entity_id', $entity->id)
            ->where('journal_type', 'opening_balance')
            ->count());
        $this->assertSame(1, DB::table('journal_opening_balance_provenance')
            ->where('tenant_id', $tenant->id)
            ->where('legal_entity_id', $entity->id)
            ->where('source_record_type', 'shareholder')
            ->where('source_reference', (string) $sourceId)
            ->count());
    }

    private function createShareHoldingEntry(int $tenantId, string $label): string
    {
        $now = now();
        $shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenantId,
            'shareholder_type' => 'individual',
            'first_name_en' => $label,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $shareClassId = (int) DB::table('share_classes')->insertGetId([
            'code' => 'GL20-' . strtoupper(bin2hex(random_bytes(5))),
            'name_en' => 'GL-20 source class',
            'par_value' => '1.0000',
            'currency' => 'ETB',
            'is_active' => true,
            'is_treasury_eligible' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $holdingId = (int) DB::table('share_holdings')->insertGetId([
            'shareholder_id' => $shareholderId,
            'share_class_id' => $shareClassId,
            'current_quantity' => '1.0000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $entryId = (int) DB::table('share_holding_entries')->insertGetId([
            'share_holding_id' => $holdingId,
            'entry_type' => 'subscription',
            'quantity' => '1.0000',
            'balance_before' => '0.0000',
            'balance_after' => '1.0000',
            'occurred_at' => $now,
            'created_at' => $now,
        ]);

        return 'share_holding_entry:' . $entryId;
    }

    private function fixture(): array
    {
        $tenantSuffix = bin2hex(random_bytes(8));
        $tenant = Tenant::factory()->create([
            'is_active' => true,
            // This suite deliberately commits fixtures between tests so forked
            // MySQL workers can observe them; use explicit cross-test unique keys.
            'slug' => 'gl20-'.$tenantSuffix,
            'domain' => 'gl20-'.$tenantSuffix.'.test',
        ]);
        $actor = User::factory()->create();
        $entity = LegalEntity::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'GL20-' . bin2hex(random_bytes(3)),
            'name_en' => 'GL-20 Concurrency Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
        ]);
        $period = AccountingPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'code' => '2026-10',
            'starts_on' => '2026-10-01',
            'ends_on' => '2026-10-31',
            'status' => AccountingPeriod::OPEN,
        ]);
        $cash = LedgerAccount::query()->create([
            'tenant_id' => $tenant->id, 'legal_entity_id' => $entity->id, 'code' => '1000',
            'name_en' => 'Cash', 'account_type' => 'asset', 'normal_balance' => 'debit',
            'is_posting_allowed' => true, 'status' => 'active',
        ]);
        $equity = LedgerAccount::query()->create([
            'tenant_id' => $tenant->id, 'legal_entity_id' => $entity->id, 'code' => '3000',
            'name_en' => 'Opening Equity', 'account_type' => 'equity', 'normal_balance' => 'credit',
            'is_posting_allowed' => true, 'status' => 'active',
        ]);

        return [$tenant, $actor, $entity, $period, $cash, $equity];
    }

    private function draft(Tenant $tenant, User $actor, LegalEntity $entity, LedgerAccount $cash, LedgerAccount $equity, string $key): JournalEntry
    {
        return app(JournalEntryService::class)->createDraft(
            (int) $tenant->id,
            (int) $actor->id,
            [
                'legal_entity_id' => $entity->id,
                'journal_number' => $key,
                'effective_date' => '2026-10-01',
                'description' => 'GL-20 independent-session fixture',
                'currency' => 'ETB',
                'idempotency_key' => strtolower($key),
            ],
            [
                ['account_id' => $cash->id, 'debit_amount' => '10.0000', 'credit_amount' => '0'],
                ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '10.0000'],
            ],
        );
    }

    /**
     * Run two independent workers. Worker A owns the target row lock before
     * worker B starts its service call, guaranteeing a real lock wait.
     *
     * @return array{0:array{outcome:string,exception:?string},1:array{outcome:string,exception:?string}}
     */
    private function raceWithRowLock(string $table, int $id, callable $firstAction, callable $secondAction): array
    {
        $directory = sys_get_temp_dir() . '/arna-gl20-' . bin2hex(random_bytes(8));
        if (!mkdir($directory, 0700)) {
            throw new \RuntimeException('Unable to create GL-20 worker coordination directory.');
        }

        $firstPid = pcntl_fork();
        if ($firstPid === -1) {
            throw new \RuntimeException('Unable to fork GL-20 first worker.');
        }
        if ($firstPid === 0) {
            DB::purge();
            DB::reconnect();
            DB::beginTransaction();
            try {
                DB::table($table)->where('id', $id)->lockForUpdate()->first();
                file_put_contents($directory . '/locked', '1');
                $this->waitForSignal($directory . '/release');
                $firstAction();
                DB::commit();
                file_put_contents($directory . '/first.json', json_encode(['outcome' => 'success', 'exception' => null], JSON_THROW_ON_ERROR));
            } catch (Throwable $exception) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
                file_put_contents($directory . '/first.json', json_encode(['outcome' => 'exception', 'exception' => $exception::class], JSON_THROW_ON_ERROR));
            }
            exit(0);
        }

        $this->waitForSignal($directory . '/locked');
        $secondPid = pcntl_fork();
        if ($secondPid === -1) {
            file_put_contents($directory . '/release', '1');
            pcntl_waitpid($firstPid, $status);
            throw new \RuntimeException('Unable to fork GL-20 second worker.');
        }
        if ($secondPid === 0) {
            DB::purge();
            DB::reconnect();
            file_put_contents($directory . '/second-started', '1');
            try {
                $secondAction();
                file_put_contents($directory . '/second.json', json_encode(['outcome' => 'success', 'exception' => null], JSON_THROW_ON_ERROR));
            } catch (Throwable $exception) {
                file_put_contents($directory . '/second.json', json_encode(['outcome' => 'exception', 'exception' => $exception::class], JSON_THROW_ON_ERROR));
            }
            exit(0);
        }

        $this->waitForSignal($directory . '/second-started');
        usleep(250000);
        file_put_contents($directory . '/release', '1');
        pcntl_waitpid($firstPid, $firstStatus);
        pcntl_waitpid($secondPid, $secondStatus);

        $first = json_decode((string) file_get_contents($directory . '/first.json'), true, 512, JSON_THROW_ON_ERROR);
        $second = json_decode((string) file_get_contents($directory . '/second.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (glob($directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);

        return [$first, $second];
    }

    private function waitForSignal(string $path): void
    {
        $deadline = microtime(true) + 20;
        while (!is_file($path) && microtime(true) < $deadline) {
            usleep(1000);
        }
        if (!is_file($path)) {
            throw new \RuntimeException('Timed out waiting for GL-20 worker synchronization: ' . basename($path));
        }
    }

    #[Test]
    public function concurrent_wallet_and_loan_claims_for_one_effect_commit_exactly_one_owner(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $claim = static fn (string $source, string $transaction, string $event) =>
            app(\MaaleArna\Arna\Core\Domains\Finance\Services\FinanceEconomicEffectClaimService::class)->claim(
                tenantId: (int) $tenant->id,
                economicEffectKey: 'gl20-shared-effect:' . (string) $tenant->id . ':payment:991',
                sourceType: $source,
                sourceTransactionId: $transaction,
                sourceEventId: $event,
                effectKind: 'cash_settlement',
                effectPayload: ['amount' => '75.0000', 'currency' => 'ETB'],
            );

        $results = $this->raceWithRowLock(
            'tenants',
            (int) $tenant->id,
            static fn () => $claim('wallet', '991', 'wallet-payment:991'),
            static fn () => $claim('loan', '991', 'loan-repayment:991'),
        );

        $this->assertSame(1, count(array_filter($results, static fn (array $result): bool => $result['outcome'] === 'success')));
        $this->assertSame(1, count(array_filter($results, static fn (array $result): bool => $result['outcome'] === 'exception')));
        $this->assertSame(1, DB::table('finance_economic_effect_claims')
            ->where('tenant_id', $tenant->id)
            ->where('economic_effect_key', 'gl20-shared-effect:' . (string) $tenant->id . ':payment:991')
            ->count());
    }


}
