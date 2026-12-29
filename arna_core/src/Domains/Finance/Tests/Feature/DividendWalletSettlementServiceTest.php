<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Finance\Models\AccountingPeriod;
use MaaleArna\Arna\Core\Domains\Finance\Models\GovernanceSettlementAccountMapping;
use MaaleArna\Arna\Core\Domains\Finance\Models\LedgerAccount;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Domains\Finance\Services\DividendWalletSettlementService;
use MaaleArna\Arna\Core\Domains\Finance\Services\GovernancePenaltySettlementService;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalEntryService;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalSourceReferenceResolverRegistry;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Wallet;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class DividendWalletSettlementServiceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function approved_dividend_payable_posts_journal_and_credits_wallet_exactly_once(): void
    {
        [$tenant, $maker, $checker, $poster, $payable, $wallet] = $this->fixture();
        $service = $this->service();

        $result = $service->settle(
            (int) $tenant->id, (int) $payable->id, (int) $poster->id,
            '850.0000', today()->toDateString(), 'DIV-WALLET-REF-001',
            'finance-approved-wallet-allocation-001', 'dividend-wallet-request-001',
        );
        $this->assertSame('posted', $result['status']);
        $this->assertFalse($result['idempotent_replay']);
        $this->assertDecimal('850.0000', $wallet->fresh()->current_balance);
        $this->assertDecimal('850.0000', DB::table('finance_shareholder_dividend_payables')->where('id', $payable->id)->value('wallet_credited_amount'));
        $this->assertSame('posted', DB::table('journal_entries')->where('id', $result['journal_id'])->value('status'));

        $replay = $service->settle(
            (int) $tenant->id, (int) $payable->id, (int) $poster->id,
            '850.0000', today()->toDateString(), 'DIV-WALLET-REF-001',
            'finance-approved-wallet-allocation-001', 'dividend-wallet-request-001',
        );
        $this->assertTrue($replay['idempotent_replay']);
        $this->assertSame($result['wallet_entry_id'], $replay['wallet_entry_id']);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    #[Test]
    public function wallet_settlement_reversal_posts_linked_compensating_entries_and_reopens_payable(): void
    {
        [$tenant, $maker, $checker, $poster, $payable, $wallet, $reverser] = $this->fixture(true);
        $service = $this->service();
        $result = $service->settle(
            (int) $tenant->id, (int) $payable->id, (int) $poster->id,
            '850.0000', today()->toDateString(), 'DIV-WALLET-REF-002',
            'finance-approved-wallet-allocation-002', 'dividend-wallet-request-002',
        );

        $reversal = $service->reverse((int) $tenant->id, (int) $result['settlement_id'], (int) $reverser->id, today()->toDateString(), 'Corrected recipient wallet allocation');
        $this->assertSame('reversed', $reversal['status']);
        $this->assertDecimal('0.0000', $wallet->fresh()->current_balance);
        $this->assertDecimal('0.0000', DB::table('finance_shareholder_dividend_payables')->where('id', $payable->id)->value('wallet_credited_amount'));
        $this->assertSame('payable', DB::table('finance_shareholder_dividend_payables')->where('id', $payable->id)->value('status'));
        $this->assertDatabaseCount('wallet_entries', 2);

        $replay = $service->reverse((int) $tenant->id, (int) $result['settlement_id'], (int) $reverser->id, today()->toDateString(), 'Corrected recipient wallet allocation');
        $this->assertTrue($replay['idempotent_replay']);
        $this->assertDatabaseCount('wallet_entries', 2);
    }

    #[Test]
    public function wallet_settlement_rejects_unapproved_payables(): void
    {
        [$tenant, $maker, $checker, $poster, $payable, $wallet] = $this->fixture();
        DB::table('finance_shareholder_dividend_payables')->where('id', $payable->id)->update([
            'status' => 'draft', 'approved_by' => null, 'approved_at' => null,
        ]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->service()->settle(
            (int) $tenant->id, (int) $payable->id, (int) $poster->id,
            '850.0000', today()->toDateString(), 'DIV-WALLET-REF-003',
            'finance-approved-wallet-allocation-003', 'dividend-wallet-request-003',
        );
    }

    private function fixture(bool $withReverser = false): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $entity = LegalEntity::query()->create([
            'tenant_id' => $tenant->id, 'code' => 'DIV-WALLET',
            'name_en' => 'Dividend Wallet Entity', 'base_currency' => 'ETB', 'status' => 'active',
        ]);
        AccountingPeriod::query()->create([
            'tenant_id' => $tenant->id, 'legal_entity_id' => $entity->id,
            'code' => 'DIV-WALLET-FY', 'starts_on' => today()->subYear()->toDateString(),
            'ends_on' => today()->addYear()->toDateString(), 'status' => 'open',
        ]);
        $maker = User::factory()->create();
        $checker = User::factory()->create();
        $poster = User::factory()->create();
        $reverser = $withReverser ? User::factory()->create() : null;
        foreach ([
            GovernanceSettlementAccountMapping::ROLE_DIVIDEND_PAYABLE => ['2100', 'Dividend payable'],
            GovernanceSettlementAccountMapping::ROLE_WALLET_LIABILITY => ['2300', 'Shareholder Wallet liability'],
        ] as $role => [$code, $name]) {
            $account = LedgerAccount::query()->create([
                'tenant_id' => $tenant->id, 'legal_entity_id' => $entity->id,
                'code' => $code, 'name_en' => $name, 'account_type' => 'liability',
                'normal_balance' => 'credit', 'is_posting_allowed' => true, 'status' => 'active',
            ]);
            GovernanceSettlementAccountMapping::query()->create([
                'tenant_id' => $tenant->id, 'legal_entity_id' => $entity->id,
                'account_role' => $role, 'ledger_account_id' => $account->id,
                'status' => GovernanceSettlementAccountMapping::STATUS_APPROVED,
                'configuration_reason' => 'Approved dividend Wallet settlement test mapping',
                'created_by' => $maker->id, 'approved_by' => $checker->id, 'approved_at' => now(),
            ]);
        }
        $shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id, 'shareholder_number' => 'SH-DIV-WALLET-001',
            'shareholder_type' => 'individual', 
            'first_name_am' => 'አበበ', 'father_name_am' => 'ከበደ', 'first_name_en' => 'Dividend Wallet Shareholder',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shareholder = Shareholder::query()->findOrFail($shareholderId);
        $wallet = Wallet::query()->create([
            'tenant_id' => $tenant->id, 'shareholder_id' => $shareholder->id,
            'currency' => 'ETB', 'current_balance' => '0.0000', 'is_active' => true, 'opened_at' => now(),
        ]);
        $distributionId = (int) DB::table('finance_dividend_distributions')->insertGetId([
            'tenant_id' => $tenant->id, 'legal_entity_id' => $entity->id,
            'distribution_reference' => 'GA-DIV-WALLET-001', 'financial_year' => '2026',
            'resolution_reference' => 'GA-RES-WALLET-001', 'resolution_date' => today()->subDays(10)->toDateString(),
            'declared_on' => today()->subDays(9)->toDateString(), 'record_date' => today()->subDays(8)->toDateString(),
            'payment_due_on' => today()->addDays(30)->toDateString(), 'currency' => 'ETB',
            'declared_amount' => '1000.0000', 'allocation_method' => 'pro_rata_shares',
            'withholding_rate_bps' => 0, 'status' => 'approved', 'snapshot_row_count' => 1,
            'eligible_share_quantity' => '100.0000', 'gross_total' => '1000.0000',
            'withholding_total' => '150.0000', 'net_total' => '850.0000',
            'created_by' => $maker->id, 'approved_by' => $checker->id, 'approved_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $payableService = new GovernancePenaltySettlementService(new JournalEntryService(new JournalSourceReferenceResolverRegistry([])));
        $payable = $payableService->createDividendPayable(
            (int) $tenant->id, (int) $entity->id, (int) $shareholder->id,
            'GA-DIV-WALLET-001', today()->subDays(5)->toDateString(), today()->addDays(30)->toDateString(),
            '850.0000', (int) $maker->id,
        );
        $payableService->approveDividendPayable((int) $tenant->id, (int) $payable->id, (int) $checker->id, 'Finance approved dividend payable');
        $taxId = (int) DB::table('finance_dividend_tax_assessments')->insertGetId([
            'tenant_id' => $tenant->id, 'distribution_id' => $distributionId, 'shareholder_id' => $shareholder->id,
            'recipient_type' => 'individual', 'tax_residency' => 'resident', 'treatment' => 'statutory',
            'withholding_rate_bps' => 1500, 'legal_basis' => 'Proclamation 1395/2025 Article 57(1)',
            'effective_from' => '2025-08-07', 'assessed_by' => $checker->id,
            'assessed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('finance_dividend_distribution_items')->insert([
            'tenant_id' => $tenant->id, 'distribution_id' => $distributionId, 'shareholder_id' => $shareholder->id,
            'eligible_share_quantity' => '100.0000', 'weighted_share_quantity' => '100.0000',
            'gross_amount' => '1000.0000', 'withholding_amount' => '150.0000', 'net_amount' => '850.0000',
            'payable_id' => $payable->id, 'tax_assessment_id' => $taxId,
            'tax_treatment' => 'statutory', 'tax_rate_bps' => 1500, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $values = [$tenant, $maker, $checker, $poster, $payable, $wallet];
        if ($withReverser) $values[] = $reverser;
        return $values;
    }

    private function service(): DividendWalletSettlementService
    {
        return new DividendWalletSettlementService(
            new JournalEntryService(new JournalSourceReferenceResolverRegistry([])),
            app(\MaaleArna\Arna\Core\Domains\Wallet\Services\WalletService::class),
        );
    }
    private function assertDecimal(string $expected, mixed $actual): void
    {
        $this->assertSame(0, bccomp((string) $actual, $expected, 4));
    }

}
