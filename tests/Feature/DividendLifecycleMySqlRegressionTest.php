<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Finance\Services\AnnualDividendDistributionService;
use MaaleArna\Arna\Core\Domains\Finance\Services\DividendReinvestmentService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class DividendLifecycleMySqlRegressionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function cancellation_rejects_pending_and_approved_reinvestment_reservations(): void
    {
        foreach (['pending', 'approved'] as $status) {
            $fixture = $this->fixture($status, '0.0000', '25.0000');
            $this->assertCancellationBlocked($fixture, $status);
        }
    }

    #[Test]
    public function cancellation_rejects_partial_and_fully_posted_reinvestments(): void
    {
        foreach ([['25.0000', 'payable'], ['100.0000', 'settled']] as [$amount, $payableStatus]) {
            $fixture = $this->fixture('posted', $amount, $amount);
            DB::table('finance_shareholder_dividend_payables')
                ->where('id', $fixture['payable_id'])->update(['status' => $payableStatus]);
            DB::table('finance_dividend_reinvestments')
                ->where('id', $fixture['reinvestment_id'])
                ->update([
                    'buyer_holding_entry_id' => 91001,
                    'journal_reference' => 'JR-DIV-REINVEST-TEST',
                    'seller_settlement_status' => 'not_applicable',
                ]);
            $this->assertCancellationBlocked($fixture, 'posted');
        }
    }

    #[Test]
    public function reinvestment_posting_fails_closed_after_distribution_cancellation(): void
    {
        $fixture = $this->fixture('approved', '0.0000', '25.0000');
        DB::table('finance_dividend_distributions')->where('id', $fixture['distribution_id'])
            ->update(['status' => 'cancelled']);
        DB::table('finance_shareholder_dividend_payables')->where('id', $fixture['payable_id'])
            ->update(['status' => 'void']);

        try {
            app(DividendReinvestmentService::class)->post(
                $fixture['tenant_id'],
                $fixture['reinvestment_id'],
                $fixture['poster_id'],
            );
            self::fail('Posting against a cancelled distribution must be rejected.');
        } catch (ConflictHttpException $exception) {
            self::assertStringContainsString('not approved', $exception->getMessage());
        }

        $this->assertDatabaseHas('finance_shareholder_dividend_payables', [
            'id' => $fixture['payable_id'],
            'status' => 'void',
            'reinvested_amount' => '0.0000',
        ]);
        $this->assertDatabaseHas('finance_dividend_reinvestments', [
            'id' => $fixture['reinvestment_id'],
            'status' => 'approved',
            'journal_reference' => null,
        ]);
        $this->assertDatabaseCount('share_holding_entries', 0);
    }

    #[Test]
    #[Group('isolated-finance-mysql')]
    public function mysql_cancellation_and_posting_serialize_on_the_distribution_row(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires MySQL and pcntl in the dedicated concurrency workflow.');
        }

        $fixture = $this->fixture('approved', '0.0000', '25.0000');
        // Make the fixture visible to the independent worker; the remaining
        // test transaction is then opened specifically for the row-lock race.
        if (DB::transactionLevel() > 0) {
            DB::commit();
        }
        $started = tempnam(sys_get_temp_dir(), 'arna-dividend-start-');
        $result = tempnam(sys_get_temp_dir(), 'arna-dividend-result-');
        @unlink($started);
        @unlink($result);

        // Close the fixture transaction and discard its PDO handle before
        // forking. Each process then opens an independent MySQL connection.
        DB::purge();
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new \RuntimeException('Unable to fork dividend lifecycle concurrency worker.');
        }
        if ($pid === 0) {
            DB::purge();
            $deadline = microtime(true) + 10;
            while (! file_exists($started) && microtime(true) < $deadline) {
                usleep(10000);
            }
            if (! file_exists($started)) {
                file_put_contents($result, 'error:release-timeout');
                exit(2);
            }
            try {
                app(DividendReinvestmentService::class)->post(
                    $fixture['tenant_id'],
                    $fixture['reinvestment_id'],
                    $fixture['poster_id'],
                );
                file_put_contents($result, 'unexpected-success');
                exit(2);
            } catch (ConflictHttpException $exception) {
                file_put_contents($result, 'conflict:'.$exception->getMessage());
                exit(0);
            } catch (\Throwable $exception) {
                file_put_contents($result, 'error:'.get_class($exception).':'.$exception->getMessage());
                exit(3);
            }
        }

        DB::reconnect();
        DB::beginTransaction();
        DB::table('finance_dividend_distributions')->where('id', $fixture['distribution_id'])
            ->lockForUpdate()->first();
        // Signal the child only after the parent owns the serialization row.
        file_put_contents($started, 'locked');
        usleep(250000);
        DB::table('finance_dividend_distributions')->where('id', $fixture['distribution_id'])
            ->update(['status' => 'cancelled']);
        DB::commit();

        pcntl_waitpid($pid, $status);
        $outcome = is_file($result) ? (string) file_get_contents($result) : 'missing-result';
        @unlink($started);
        @unlink($result);

        self::assertSame(0, pcntl_wexitstatus($status), $outcome);
        self::assertStringStartsWith('conflict:', $outcome);
        $this->assertDatabaseHas('finance_dividend_reinvestments', [
            'id' => $fixture['reinvestment_id'],
            'status' => 'approved',
            'journal_reference' => null,
        ]);
        $this->assertDatabaseHas('finance_shareholder_dividend_payables', [
            'id' => $fixture['payable_id'],
            'reinvested_amount' => '0.0000',
        ]);
        $this->cleanupFixture($fixture);
    }

    /** @param array<string,int> $fixture */
    private function assertCancellationBlocked(array $fixture, string $expectedReinvestmentStatus): void
    {
        try {
            app(AnnualDividendDistributionService::class)->cancel(
                $fixture['tenant_id'],
                $fixture['distribution_id'],
                $fixture['poster_id'],
                'Controlled lifecycle regression test',
            );
            self::fail('Cancellation must not erase a reinvestment reservation or posted effect.');
        } catch (ConflictHttpException $exception) {
            self::assertStringContainsString('reinvestment lifecycle', $exception->getMessage());
        }

        $this->assertDatabaseHas('finance_dividend_distributions', [
            'id' => $fixture['distribution_id'],
            'status' => 'approved',
        ]);
        $this->assertDatabaseHas('finance_dividend_reinvestments', [
            'id' => $fixture['reinvestment_id'],
            'status' => $expectedReinvestmentStatus,
        ]);
    }

    /** @return array<string,int> */
    private function fixture(string $reinvestmentStatus, string $reinvestedAmount, string $appliedAmount): array
    {
        $suffix = bin2hex(random_bytes(5));
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $maker = User::factory()->create(['is_active' => true, 'default_tenant_id' => $tenant->id]);
        $approver = User::factory()->create(['is_active' => true, 'default_tenant_id' => $tenant->id]);
        $poster = User::factory()->create(['is_active' => true, 'default_tenant_id' => $tenant->id]);

        $entityId = DB::table('legal_entities')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'DIV-'.$suffix,
            'name_en' => 'Dividend lifecycle test entity',
            'base_currency' => 'ETB',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $shareholderId = DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Dividend',
            'father_name_en' => 'Lifecycle',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $distributionId = DB::table('finance_dividend_distributions')->insertGetId([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entityId,
            'distribution_reference' => 'DIV-REF-'.$suffix,
            'financial_year' => '2025/2026',
            'resolution_reference' => 'GA-'.$suffix,
            'resolution_date' => today()->toDateString(),
            'declared_on' => today()->toDateString(),
            'record_date' => today()->toDateString(),
            'payment_due_on' => today()->addDays(30)->toDateString(),
            'currency' => 'ETB',
            'declared_amount' => '100.0000',
            'status' => 'approved',
            'created_by' => $maker->id,
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'accrual_journal_reference' => 'JR-DIV-ACCRUAL-'.$suffix,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $payableId = DB::table('finance_shareholder_dividend_payables')->insertGetId([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entityId,
            'shareholder_id' => $shareholderId,
            'distribution_reference' => 'DIV-REF-'.$suffix,
            'declared_on' => today()->toDateString(),
            'due_on' => today()->addDays(30)->toDateString(),
            'net_payable_amount' => '100.0000',
            'cash_paid_amount' => '0.0000',
            'penalty_offset_amount' => '0.0000',
            'reinvested_amount' => $reinvestedAmount,
            'status' => 'approved',
            'created_by' => $maker->id,
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $itemId = DB::table('finance_dividend_distribution_items')->insertGetId([
            'tenant_id' => $tenant->id,
            'distribution_id' => $distributionId,
            'shareholder_id' => $shareholderId,
            'eligible_share_quantity' => '1.0000',
            'gross_amount' => '100.0000',
            'withholding_amount' => '0.0000',
            'net_amount' => '100.0000',
            'payable_id' => $payableId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $reinvestmentId = DB::table('finance_dividend_reinvestments')->insertGetId([
            'tenant_id' => $tenant->id,
            'distribution_id' => $distributionId,
            'distribution_item_id' => $itemId,
            'shareholder_id' => $shareholderId,
            'settlement_type' => 'subscription_balance',
            'source_category' => 'internal_revenue',
            'entitlement_amount' => $appliedAmount,
            'applied_amount' => $appliedAmount,
            'unapplied_amount' => '0.0000',
            'occurred_on' => today()->toDateString(),
            'transaction_reference' => 'REINV-'.$suffix,
            'evidence_reference' => 'TEST-EVIDENCE-'.$suffix,
            'idempotency_key' => 'IDEMP-'.$suffix,
            'status' => $reinvestmentStatus,
            'created_by' => $maker->id,
            'approved_by' => $reinvestmentStatus === 'pending' ? null : $approver->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'tenant_id' => (int) $tenant->id,
            'distribution_id' => $distributionId,
            'payable_id' => $payableId,
            'reinvestment_id' => $reinvestmentId,
            'poster_id' => (int) $poster->id,
            'maker_id' => (int) $maker->id,
            'approver_id' => (int) $approver->id,
            'entity_id' => $entityId,
            'shareholder_id' => $shareholderId,
        ];
    }

    /** @param array<string,int> $fixture */
    private function cleanupFixture(array $fixture): void
    {
        DB::table('finance_dividend_reinvestments')->where('tenant_id', $fixture['tenant_id'])->delete();
        DB::table('finance_dividend_distribution_items')->where('tenant_id', $fixture['tenant_id'])->delete();
        DB::table('finance_shareholder_dividend_payables')->where('tenant_id', $fixture['tenant_id'])->delete();
        DB::table('finance_dividend_distributions')->where('tenant_id', $fixture['tenant_id'])->delete();
        DB::table('shareholders')->where('id', $fixture['shareholder_id'])->delete();
        DB::table('legal_entities')->where('id', $fixture['entity_id'])->delete();
        DB::table('users')->whereIn('id', [$fixture['maker_id'], $fixture['approver_id'], $fixture['poster_id']])->delete();
        DB::table('tenants')->where('id', $fixture['tenant_id'])->delete();
    }
}
