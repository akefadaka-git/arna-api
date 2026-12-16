<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Finance\Services\AnnualDividendDistributionService;
use MaaleArna\Arna\Core\Domains\Finance\Services\GovernancePenaltySettlementService;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalEntryService;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalSourceReferenceResolverRegistry;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class DividendModeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function historical_manual_mode_preserves_gross_amounts_and_allows_unknown_share_rate_and_tax_data(): void
    {
        [$tenant, $entityId, $maker, $reviewer, $approver, $shareholders] = $this->baseFixture();
        $distribution = $this->service()->create((int) $tenant->id, (int) $maker->id, $this->distributionData(
            $entityId, 'DIV-HIST-2016', '2016 E.C.', '100.0000', 'historical_manual'
        ));

        $this->service()->certifyProfit((int) $tenant->id, (int) $distribution->id, (int) $reviewer->id);
        $created = $this->service()->recordHistoricalEntitlements((int) $tenant->id, (int) $distribution->id, (int) $maker->id, [
            [
                'shareholder_id' => $shareholders[0],
                'gross_amount' => '60.0000',
                'source_reference' => 'LEGACY-REGISTER-2016-001',
                'evidence_reference' => 'SCANNED-REGISTER-PAGE-12',
            ],
            [
                'shareholder_id' => $shareholders[1],
                'gross_amount' => '40.0000',
                'eligible_share_quantity' => '4.0000',
                'dividend_per_share_rate' => '10.0000',
                'withholding_amount' => '6.0000',
                'net_amount' => '34.0000',
                'source_reference' => 'LEGACY-REGISTER-2016-002',
                'evidence_reference' => 'BANK-AND-REGISTER-RECON-002',
            ],
        ]);

        $this->assertCount(2, $created);
        $this->assertNull($created[0]->eligible_share_quantity);
        $this->assertNull($created[0]->historical_dividend_per_share_rate);
        $this->assertNull($created[0]->withholding_amount);
        $this->assertNull($created[0]->net_amount);

        $approved = $this->service()->approveHistoricalEntitlements(
            (int) $tenant->id, (int) $distribution->id, (int) $approver->id
        );

        $this->assertSame('historical_approved', $approved->status);
        $this->assertSame('60.0000', (string) $approved->items->firstWhere('shareholder_id', $shareholders[0])->historical_original_gross_amount);
        $this->assertSame('60.0000', (string) $approved->items->firstWhere('shareholder_id', $shareholders[0])->gross_amount);
        $this->assertSame('40.0000', (string) $approved->items->firstWhere('shareholder_id', $shareholders[1])->gross_amount);
        $this->assertSame(0, DB::table('finance_shareholder_dividend_payables')
            ->where('tenant_id', $tenant->id)->count());
        $this->assertNull($approved->accrual_journal_reference);

        try {
            $this->service()->recordHistoricalEntitlements(
                (int) $tenant->id, (int) $distribution->id, (int) $maker->id, [[
                    'shareholder_id' => $shareholders[0],
                    'gross_amount' => '60.0000',
                    'source_reference' => 'DUPLICATE',
                    'evidence_reference' => 'DUPLICATE-EVIDENCE',
                ]]
            );
            $this->fail('Approved manual entitlements must be immutable.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('distribution', $exception->errors());
        }
    }

    #[Test]
    public function automatic_per_share_mode_uses_approved_rate_and_eligibility_snapshot(): void
    {
        [$tenant, $entityId, $maker, $reviewer, $approver, $shareholders, $classId] = $this->baseFixture(true);
        $distribution = $this->service()->create((int) $tenant->id, (int) $maker->id, $this->distributionData(
            $entityId, 'DIV-AUTO-2019', '2019 E.C.', '250.0000', 'automatic_per_share'
        ) + [
            'dividend_per_share_amount' => '2.5000',
            'dividend_per_share_evidence_reference' => 'GA-RATE-APPROVAL-2019',
            'eligibility_date_evidence_reference' => 'GA-ELIGIBILITY-DATE-2019',
        ]);

        $holdingId = (int) DB::table('share_holdings')->insertGetId([
            'shareholder_id' => $shareholders[0], 'share_class_id' => $classId,
            'current_quantity' => '100.0000', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('share_holding_entries')->insert([
            'share_holding_id' => $holdingId, 'entry_type' => 'allocation',
            'quantity' => '100.0000', 'balance_before' => '0.0000', 'balance_after' => '100.0000',
            'reference_type' => 'DividendModeTest', 'reference_id' => (string) $holdingId,
            'description' => 'Eligibility-date holding snapshot fixture',
            'occurred_at' => today()->subDays(6)->startOfDay(), 'created_by' => $maker->id,
            'reversed_entry_id' => null, 'created_at' => now(),
        ]);
        $this->service()->assessRecipientTax((int) $tenant->id, (int) $distribution->id, $shareholders[0], (int) $reviewer->id, [
            'recipient_type' => 'individual', 'tax_residency' => 'resident',
            'treatment' => 'statutory', 'withholding_rate_bps' => 1500,
            'legal_basis' => 'Applicable statutory dividend withholding',
            'effective_from' => '2025-08-07',
        ]);
        DB::table('shareholders')->where('id', $shareholders[0])->update(['is_active' => false]);
        $certified = $this->service()->certifyProfit((int) $tenant->id, (int) $distribution->id, (int) $reviewer->id);
        $this->assertSame('automatic_per_share', $certified->dividend_mode);
        $this->assertNull($certified->dividend_per_share_approved_by);
        $this->assertNull($certified->eligibility_date_approved_by);

        $rateApproved = $this->service()->approveDividendPerShareRate(
            (int) $tenant->id, (int) $distribution->id, (int) $reviewer->id
        );
        $this->assertSame((int) $reviewer->id, $rateApproved->dividend_per_share_approved_by);
        $this->assertNotNull($rateApproved->dividend_per_share_approved_at);

        $dateApproved = $this->service()->approveEligibilityDate(
            (int) $tenant->id, (int) $distribution->id, (int) $reviewer->id
        );
        $this->assertSame((int) $reviewer->id, $dateApproved->eligibility_date_approved_by);
        $this->assertNotNull($dateApproved->eligibility_date_approved_at);

        $calculated = $this->service()->snapshotAndCalculate(
            (int) $tenant->id, (int) $distribution->id, (int) $maker->id
        );
        $item = $calculated->items->firstWhere('shareholder_id', $shareholders[0]);
        $this->assertSame('100.0000', (string) $item->eligible_share_quantity);
        $this->assertSame('250.0000', (string) $item->gross_amount);
        $this->assertSame('37.5000', (string) $item->withholding_amount);
        $this->assertSame('212.5000', (string) $item->net_amount);
        $this->assertSame('250.0000', (string) $calculated->gross_total);

        try {
            $this->service()->approve((int) $tenant->id, (int) $distribution->id, (int) $reviewer->id);
            $this->fail('The rate/date/profit attestor must not also be the final distribution approver.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('distribution', $exception->errors());
        }
    }

    #[Test]
    public function automatic_per_share_ignores_share_class_weights_and_uses_actual_eligible_shares(): void
    {
        [$tenant, $entityId, $maker, $reviewer, $approver, $shareholders, $firstClassId] = $this->baseFixture(true);
        $secondClassId = (int) DB::table('share_classes')->insertGetId([
            'code' => 'DIVMODE2'.bin2hex(random_bytes(3)), 'name_en' => 'Second Dividend Mode Class',
            'par_value' => '10000.0000', 'currency' => 'ETB', 'is_active' => true,
            'is_treasury_eligible' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $distribution = $this->service()->create((int) $tenant->id, (int) $maker->id, array_merge(
            $this->distributionData(
                $entityId, 'DIV-AUTO-UNWEIGHTED', '2020 E.C.', '100.0000', 'automatic_per_share'
            ),
            [
                'dividend_per_share_amount' => '1.0000',
                'dividend_per_share_evidence_reference' => 'GA-RATE-UNWEIGHTED',
                'eligibility_date_evidence_reference' => 'GA-DATE-UNWEIGHTED',
            ],
        ));

        foreach ([[$firstClassId, 20000], [$secondClassId, 5000]] as [$classId, $weightBps]) {
            $weight = $this->service()->requestShareClassWeight(
                (int) $tenant->id, (int) $distribution->id, (int) $classId,
                (int) $maker->id, (int) $weightBps, 'GA-CLASS-WEIGHT-'.$classId
            );
            $this->service()->approveShareClassWeight(
                (int) $tenant->id, (int) $distribution->id, (int) $weight->id, (int) $reviewer->id
            );
        }

        foreach ([$firstClassId, $secondClassId] as $classId) {
            $holdingId = (int) DB::table('share_holdings')->insertGetId([
                'shareholder_id' => $shareholders[0], 'share_class_id' => $classId,
                'current_quantity' => '50.0000', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('share_holding_entries')->insert([
                'share_holding_id' => $holdingId, 'entry_type' => 'allocation',
                'quantity' => '50.0000', 'balance_before' => '0.0000', 'balance_after' => '50.0000',
                'reference_type' => 'DividendModeTest', 'reference_id' => (string) $holdingId,
                'description' => 'Unweighted per-share calculation fixture',
                'occurred_at' => today()->subDays(6)->startOfDay(), 'created_by' => $maker->id,
                'reversed_entry_id' => null, 'created_at' => now(),
            ]);
        }

        $this->service()->assessRecipientTax((int) $tenant->id, (int) $distribution->id, $shareholders[0], (int) $reviewer->id, [
            'recipient_type' => 'individual', 'tax_residency' => 'resident',
            'treatment' => 'statutory', 'withholding_rate_bps' => 1500,
            'legal_basis' => 'Applicable statutory dividend withholding',
            'effective_from' => '2025-08-07',
        ]);
        $this->service()->certifyProfit((int) $tenant->id, (int) $distribution->id, (int) $reviewer->id);
        $this->service()->approveDividendPerShareRate((int) $tenant->id, (int) $distribution->id, (int) $reviewer->id);
        $this->service()->approveEligibilityDate((int) $tenant->id, (int) $distribution->id, (int) $reviewer->id);

        $calculated = $this->service()->snapshotAndCalculate(
            (int) $tenant->id, (int) $distribution->id, (int) $maker->id
        );
        $item = $calculated->items->firstWhere('shareholder_id', $shareholders[0]);

        $this->assertSame('100.0000', (string) $item->eligible_share_quantity);
        $this->assertSame('100.0000', (string) $item->weighted_share_quantity);
        $this->assertSame('100.0000', (string) $item->gross_amount);
        $this->assertSame('100.0000', (string) $calculated->gross_total);
    }

    #[Test]
    public function automatic_mode_rejects_unapproved_rate_and_manual_mode_rejects_automatic_calculation(): void
    {
        [$tenant, $entityId, $maker, $reviewer, $approver, $shareholders] = $this->baseFixture();
        $automatic = $this->service()->create((int) $tenant->id, (int) $maker->id, $this->distributionData(
            $entityId, 'DIV-AUTO-UNAPPROVED', '2020 E.C.', '100.0000', 'automatic_per_share'
        ) + [
            'dividend_per_share_amount' => '1.0000',
            'dividend_per_share_evidence_reference' => 'GA-RATE-UNAPPROVED',
            'eligibility_date_evidence_reference' => 'GA-DATE-UNAPPROVED',
        ]);

        try {
            $this->service()->approveDividendPerShareRate((int) $tenant->id, (int) $automatic->id, (int) $maker->id);
            $this->fail('The distribution maker must not approve the per-share rate.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('dividend_per_share_amount', $exception->errors());
        }

        try {
            $this->service()->approveEligibilityDate((int) $tenant->id, (int) $automatic->id, (int) $maker->id);
            $this->fail('The distribution maker must not approve the eligibility date.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('eligibility_date_evidence_reference', $exception->errors());
        }

        try {
            $this->service()->snapshotAndCalculate((int) $tenant->id, (int) $automatic->id, (int) $maker->id);
            $this->fail('Automatic per-share calculation must fail until rate and eligibility date are independently approved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('dividend_per_share_amount', $exception->errors());
        }

        $manual = $this->service()->create((int) $tenant->id, (int) $maker->id, $this->distributionData(
            $entityId, 'DIV-HIST-2018', '2018 E.C.', '100.0000', 'historical_manual'
        ));
        try {
            $this->service()->snapshotAndCalculate((int) $tenant->id, (int) $manual->id, (int) $maker->id);
            $this->fail('Manual historical entitlements must not enter the automatic snapshot calculator.');
        } catch (ConflictHttpException $exception) {
            $this->assertStringContainsString('Manual historical entitlements', $exception->getMessage());
        }
    }

    private function baseFixture(bool $withClass = false): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $entityId = (int) DB::table('legal_entities')->insertGetId([
            'tenant_id' => $tenant->id, 'code' => 'DIV-MODE-'.bin2hex(random_bytes(3)),
            'name_en' => 'Dividend Mode Test Entity', 'base_currency' => 'ETB',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $maker = User::factory()->create();
        $reviewer = User::factory()->create();
        $approver = User::factory()->create();
        $shareholders = [];
        for ($i = 1; $i <= 2; $i++) {
            $shareholders[] = (int) DB::table('shareholders')->insertGetId([
                'tenant_id' => $tenant->id, 'shareholder_number' => 'SH-MODE-'.bin2hex(random_bytes(4)),
                'shareholder_type' => 'individual', 'first_name_en' => 'Mode Test '.$i,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $classId = null;
        if ($withClass) {
            $classId = (int) DB::table('share_classes')->insertGetId([
                'code' => 'DIVMODE'.bin2hex(random_bytes(3)), 'name_en' => 'Dividend Mode Class',
                'par_value' => '10000.0000', 'currency' => 'ETB', 'is_active' => true,
                'is_treasury_eligible' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        return [$tenant, $entityId, $maker, $reviewer, $approver, $shareholders, $classId];
    }

    private function distributionData(int $entityId, string $reference, string $year, string $amount, string $mode): array
    {
        return [
            'legal_entity_id' => $entityId,
            'distribution_reference' => $reference,
            'financial_year' => $year,
            'resolution_reference' => 'GA-'.$reference,
            'resolution_date' => today()->subDays(20)->toDateString(),
            'declared_on' => today()->subDays(19)->toDateString(),
            'record_date' => today()->subDays(5)->toDateString(),
            'payment_due_on' => today()->addDays(30)->toDateString(),
            'currency' => 'ETB',
            'declared_amount' => $amount,
            'allocation_method' => 'pro_rata_shares',
            'approved_balance_sheet_reference' => 'APPROVED-BS-'.$reference,
            'distributable_profit_amount' => '500.0000',
            'resolution_evidence_reference' => 'GA-EVIDENCE-'.$reference,
            'payment_method' => 'bank_transfer',
            'accounting_framework' => 'ifrs_sme',
            'dividend_mode' => $mode,
        ];
    }

    private function service(): AnnualDividendDistributionService
    {
        $journals = new JournalEntryService(new JournalSourceReferenceResolverRegistry([]));
        return new AnnualDividendDistributionService(new GovernancePenaltySettlementService($journals));
    }
}
