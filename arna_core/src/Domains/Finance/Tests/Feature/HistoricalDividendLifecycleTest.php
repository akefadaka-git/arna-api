<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Finance\Services\AnnualDividendDistributionService;
use MaaleArna\Arna\Core\Domains\Finance\Services\GovernancePenaltySettlementService;
use MaaleArna\Arna\Core\Domains\Finance\Services\HistoricalDividendLifecycleService;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalEntryService;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalSourceReferenceResolverRegistry;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class HistoricalDividendLifecycleTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function historical_actual_payments_are_separate_partial_append_only_records(): void
    {
        [$tenant, $distribution, $maker, $reviewer, $approver, $shareholders, $items] = $this->approvedHistoricalFixture();

        $first = $this->historical()->recordPayment(
            (int) $tenant->id, (int) $distribution->id, (int) $items[1]->id, (int) $maker->id,
            $this->paymentData('HIST-PAY-001', '10.0000'),
        );
        $this->assertSame('pending', $first->status);
        $this->assertSame(0, bccomp((string) $first->entitlement_net_at_record, '34.0000', 4));
        $this->assertSame(0, bccomp((string) $first->outstanding_net_at_record, '34.0000', 4));

        $approvedFirst = $this->historical()->approvePayment(
            (int) $tenant->id, (int) $first->id, (int) $reviewer->id
        );
        $this->assertSame('approved', $approvedFirst->status);
        $this->assertSame((int) $reviewer->id, (int) $approvedFirst->approved_by);

        $second = $this->historical()->recordPayment(
            (int) $tenant->id, (int) $distribution->id, (int) $items[1]->id, (int) $maker->id,
            $this->paymentData('HIST-PAY-002', '20.0000'),
        );
        $approvedSecond = $this->historical()->approvePayment(
            (int) $tenant->id, (int) $second->id, (int) $approver->id
        );
        $this->assertSame('approved', $approvedSecond->status);

        try {
            DB::table('finance_historical_dividend_payments')->where('id', $first->id)->update(['amount' => '11.0000']);
            $this->fail('Approved historical payment records must be immutable.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        $payments = $this->historical()->listPayments((int) $tenant->id, (int) $distribution->id, (int) $items[1]->id);
        $this->assertCount(2, $payments);
        $this->assertSame(0, bccomp((string) DB::table('finance_historical_dividend_payments')
            ->where('tenant_id', $tenant->id)->where('distribution_item_id', $items[1]->id)
            ->where('status', 'approved')->sum('amount'), '30.0000', 4));

        $unchanged = DB::table('finance_dividend_distribution_items')->where('id', $items[1]->id)->first();
        $this->assertSame(0, bccomp((string) $unchanged->gross_amount, '40.0000', 4));
        $this->assertSame(0, bccomp((string) $unchanged->historical_original_gross_amount, '40.0000', 4));
        $this->assertSame(0, bccomp((string) $unchanged->net_amount, '34.0000', 4));

        $this->assertSame(4, DB::table('finance_historical_dividend_lifecycle_events')
            ->where('tenant_id', $tenant->id)->count());
    }

    #[Test]
    public function historical_payments_with_unknown_net_are_recorded_without_fabricating_entitlement_values(): void
    {
        [$tenant, $distribution, $maker, $reviewer, , , $items] = $this->approvedHistoricalFixture();

        $payment = $this->historical()->recordPayment(
            (int) $tenant->id, (int) $distribution->id, (int) $items[0]->id, (int) $maker->id,
            $this->paymentData('HIST-UNKNOWN-NET-001', '5.0000'),
        );

        $this->assertNull($payment->entitlement_net_at_record);
        $this->assertNull($payment->outstanding_net_at_record);
        $this->assertSame('gross_upper_bound', $payment->reconciliation_status);

        $approved = $this->historical()->approvePayment(
            (int) $tenant->id, (int) $payment->id, (int) $reviewer->id
        );
        $this->assertSame('approved', $approved->status);
        $this->assertSame('gross_upper_bound', $approved->reconciliation_status);

        $grossUpperBoundPayment = $this->historical()->recordPayment(
            (int) $tenant->id, (int) $distribution->id, (int) $items[0]->id, (int) $maker->id,
            $this->paymentData('HIST-UNKNOWN-NET-002', '55.0000'),
        );
        $this->historical()->approvePayment(
            (int) $tenant->id, (int) $grossUpperBoundPayment->id, (int) $reviewer->id
        );

        $item = DB::table('finance_dividend_distribution_items')->where('id', $items[0]->id)->first();
        $this->assertNull($item->eligible_share_quantity);
        $this->assertNull($item->withholding_amount);
        $this->assertNull($item->net_amount);

        $downwardAdjustment = $this->historical()->recordAdjustment(
            (int) $tenant->id, (int) $distribution->id, (int) $items[0]->id, (int) $maker->id,
            [
                'gross_delta' => '-1.0000',
                'reason' => 'Correct gross source after actual payment reconciliation',
                'source_reference' => 'HIST-UNKNOWN-GROSS-CORRECTION',
                'evidence_reference' => 'HIST-UNKNOWN-GROSS-EVIDENCE',
            ],
        );
        try {
            $this->historical()->approveAdjustment(
                (int) $tenant->id, (int) $downwardAdjustment->id, (int) $reviewer->id
            );
            $this->fail('An unknown-net adjustment cannot reduce gross below actual payments.');
        } catch (ConflictHttpException) {
            $this->assertTrue(true);
        }

        $upwardAdjustment = $this->historical()->recordAdjustment(
            (int) $tenant->id, (int) $distribution->id, (int) $items[0]->id, (int) $maker->id,
            [
                'gross_delta' => '10.0000',
                'reason' => 'Approve source-supported gross correction',
                'source_reference' => 'HIST-UNKNOWN-GROSS-INCREASE',
                'evidence_reference' => 'HIST-UNKNOWN-GROSS-INCREASE-EVIDENCE',
            ],
        );
        $approvedAdjustment = $this->historical()->approveAdjustment(
            (int) $tenant->id, (int) $upwardAdjustment->id, (int) $reviewer->id
        );
        $this->assertSame('approved', $approvedAdjustment->status);
        $this->assertSame(0, bccomp((string) $approvedAdjustment->after_gross_amount, '70.0000', 4));

        $finalPayment = $this->historical()->recordPayment(
            (int) $tenant->id, (int) $distribution->id, (int) $items[0]->id, (int) $maker->id,
            $this->paymentData('HIST-UNKNOWN-NET-004', '10.0000'),
        );
        $this->historical()->approvePayment(
            (int) $tenant->id, (int) $finalPayment->id, (int) $reviewer->id
        );
        $summary = $this->historical()->summary(
            (int) $tenant->id, (int) $distribution->id, (int) $items[0]->id
        );
        $this->assertNull($summary['effective_entitlement']['net_amount']);
        $this->assertSame(0, bccomp($summary['payments']['gross_upper_bound_outstanding'], '0.0000', 4));

        try {
            $this->historical()->recordPayment(
                (int) $tenant->id, (int) $distribution->id, (int) $items[0]->id, (int) $maker->id,
                $this->paymentData('HIST-UNKNOWN-NET-005', '0.0001'),
            );
            $this->fail('Unknown-net historical payments must not exceed the approved gross upper bound.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
    }

    #[Test]
    public function unknown_gross_and_net_remain_null_and_cannot_be_paid(): void
    {
        [$tenant, $distribution, $maker, $reviewer, $approver, $shareholders, $items] =
            $this->approvedHistoricalFixture(firstGross: null);

        $item = $items[0];
        $this->assertNull($item->gross_amount);
        $this->assertNull($item->historical_original_gross_amount);
        $this->assertNull($item->net_amount);
        $this->assertNull($distribution->gross_total);

        $summary = app(HistoricalDividendLifecycleService::class)->summary(
            (int) $tenant->id,
            (int) $distribution->id,
            (int) $item->id,
        );
        $this->assertNull($summary['source_entitlement']['gross_amount']);
        $this->assertNull($summary['payments']['gross_upper_bound_outstanding']);
        $this->assertSame('unknown', $summary['payments']['entitlement_status']);

        try {
            app(HistoricalDividendLifecycleService::class)->recordPayment(
                (int) $tenant->id,
                (int) $distribution->id,
                (int) $item->id,
                (int) $maker->id,
                $this->paymentData('HIST-UNKNOWN-GROSS-PAY-001', '1.0000'),
            );
            $this->fail('A historical payment must not be recorded when both gross and net source amounts are unknown.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
    }

    #[Test]
    public function historical_adjustments_are_independently_approved_and_preserve_original_amounts(): void
    {
        [$tenant, $distribution, $maker, $reviewer, $approver, , $items] = $this->approvedHistoricalFixture();

        $adjustment = $this->historical()->recordAdjustment(
            (int) $tenant->id, (int) $distribution->id, (int) $items[1]->id, (int) $maker->id,
            [
                'gross_delta' => '-5.0000',
                'withholding_delta' => '-0.7500',
                'net_delta' => '-4.2500',
                'reason' => 'Correct source register transcription',
                'source_reference' => 'CORRECTION-APPROVAL-2016-01',
                'evidence_reference' => 'SIGNED-BOARD-MINUTE-2016-01',
            ],
        );

        $approved = $this->historical()->approveAdjustment(
            (int) $tenant->id, (int) $adjustment->id, (int) $reviewer->id
        );

        $this->assertSame('approved', $approved->status);
        $this->assertSame(0, bccomp((string) $approved->before_gross_amount, '40.0000', 4));
        $this->assertSame(0, bccomp((string) $approved->after_gross_amount, '35.0000', 4));
        $this->assertSame(0, bccomp((string) $approved->before_withholding_amount, '6.0000', 4));
        $this->assertSame(0, bccomp((string) $approved->after_withholding_amount, '5.2500', 4));
        $this->assertSame(0, bccomp((string) $approved->before_net_amount, '34.0000', 4));
        $this->assertSame(0, bccomp((string) $approved->after_net_amount, '29.7500', 4));

        try {
            DB::table('finance_historical_dividend_entitlement_adjustments')
                ->where('id', $adjustment->id)->update(['reason' => 'changed after approval']);
            $this->fail('Approved historical adjustment records must be immutable.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        $summary = $this->historical()->summary(
            (int) $tenant->id, (int) $distribution->id, (int) $items[1]->id
        );
        $this->assertSame(0, bccomp($summary['source_entitlement']['gross_amount'], '40.0000', 4));
        $this->assertSame(0, bccomp($summary['effective_entitlement']['gross_amount'], '35.0000', 4));
        $this->assertSame(0, bccomp($summary['effective_entitlement']['net_amount'], '29.7500', 4));
        $this->assertSame(0, bccomp($summary['payments']['outstanding_amount'], '29.7500', 4));

        $item = DB::table('finance_dividend_distribution_items')->where('id', $items[1]->id)->first();
        $this->assertSame(0, bccomp((string) $item->gross_amount, '40.0000', 4));
        $this->assertSame(0, bccomp((string) $item->historical_original_gross_amount, '40.0000', 4));
        $this->assertSame(0, bccomp((string) $item->net_amount, '34.0000', 4));

        $this->expectException(ValidationException::class);
        $this->historical()->recordPayment(
            (int) $tenant->id, (int) $distribution->id, (int) $items[1]->id, (int) $maker->id,
            $this->paymentData('HIST-OVER-ADJUSTED-NET', '30.0000'),
        );
    }

    #[Test]
    public function invalid_and_future_actual_payment_dates_are_rejected(): void
    {
        [$tenant, $distribution, $maker, , , , $items] = $this->approvedHistoricalFixture();

        foreach (['2025-02-30', today()->addDay()->toDateString()] as $index => $paidOn) {
            $data = $this->paymentData('HIST-INVALID-DATE-'.$index, '1.0000');
            $data['paid_on'] = $paidOn;

            try {
                $this->historical()->recordPayment(
                    (int) $tenant->id, (int) $distribution->id, (int) $items[1]->id, (int) $maker->id, $data
                );
                $this->fail('Invalid or future historical payment dates must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('paid_on', $exception->errors());
            }
        }
    }

    #[Test]
    public function maker_cannot_approve_own_historical_payment_or_adjustment_and_duplicate_payment_refs_are_rejected(): void
    {
        [$tenant, $distribution, $maker, $reviewer, , , $items] = $this->approvedHistoricalFixture();

        $payment = $this->historical()->recordPayment(
            (int) $tenant->id, (int) $distribution->id, (int) $items[1]->id, (int) $maker->id,
            $this->paymentData('HIST-MAKER-CHECK', '5.0000'),
        );

        try {
            $this->historical()->approvePayment((int) $tenant->id, (int) $payment->id, (int) $maker->id);
            $this->fail('A historical payment maker must not approve their own record.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }

        $this->expectException(ConflictHttpException::class);
        $this->historical()->recordPayment(
            (int) $tenant->id, (int) $distribution->id, (int) $items[1]->id, (int) $reviewer->id,
            $this->paymentData('HIST-MAKER-CHECK', '1.0000'),
        );
    }

    #[Test]
    public function historical_payment_http_routes_enforce_permissions_tenant_scope_and_maker_checker(): void
    {
        [$tenant, $distribution, $maker, $reviewer, , , $items] = $this->approvedHistoricalFixture();
        $this->attachTenantMember($tenant, $maker);
        $this->attachTenantMember($tenant, $reviewer);
        $this->grantFinancePermission($maker, $tenant, 'finance.entity.manage');
        $this->grantFinancePermission($reviewer, $tenant, 'finance.entity.manage');

        $storeRoute = route('api.finance.dividend-distributions.historical-entitlements.payments.store', [
            $distribution->id,
            $items[1]->id,
        ]);
        $payment = $this->actingAs($maker, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson($storeRoute, $this->paymentData('HIST-API-PAY-001', '10.0000'))
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        $paymentId = (int) $payment->json('data.id');
        $approveRoute = route('api.finance.historical-dividend-payments.approve', $paymentId);

        $this->actingAs($maker, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson($approveRoute)
            ->assertUnprocessable();

        $this->actingAs($reviewer, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson($approveRoute)
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('finance_historical_dividend_payments', [
            'id' => $paymentId,
            'tenant_id' => $tenant->id,
            'status' => 'approved',
            'approved_by' => $reviewer->id,
        ]);
    }

    #[Test]
    public function historical_payment_http_routes_reject_missing_permissions_and_cross_tenant_reads(): void
    {
        [$tenant, $distribution, , , , , $items] = $this->approvedHistoricalFixture();
        $unauthorized = User::factory()->create();
        $this->attachTenantMember($tenant, $unauthorized);

        $summaryRoute = route('api.finance.dividend-distributions.historical-entitlements.summary', [
            $distribution->id,
            $items[1]->id,
        ]);

        $this->actingAs($unauthorized, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson($summaryRoute)
            ->assertForbidden();

        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenantUser = User::factory()->create();
        $this->attachTenantMember($otherTenant, $otherTenantUser);
        $this->grantFinancePermission($otherTenantUser, $otherTenant, 'finance.entity.view');

        $this->actingAs($otherTenantUser, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $otherTenant->id)
            ->getJson($summaryRoute)
            ->assertNotFound();
    }

    private function approvedHistoricalFixture(?string $firstGross = '60.0000'): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $entityId = (int) DB::table('legal_entities')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'HIST-DIV-'.bin2hex(random_bytes(3)),
            'name_en' => 'Historical Dividend Test Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $maker = User::factory()->create();
        $reviewer = User::factory()->create();
        $approver = User::factory()->create();
        $shareholders = [];
        for ($index = 1; $index <= 2; $index++) {
            $shareholders[] = (int) DB::table('shareholders')->insertGetId([
                'tenant_id' => $tenant->id,
                'shareholder_number' => 'SH-HIST-'.bin2hex(random_bytes(4)),
                'shareholder_type' => 'individual',
                'first_name_en' => 'Historical '.$index,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $distribution = $this->distributionService()->create(
            (int) $tenant->id,
            (int) $maker->id,
            [
                'legal_entity_id' => $entityId,
                'distribution_reference' => 'HIST-'.bin2hex(random_bytes(3)),
                'financial_year' => '2016 E.C.',
                'resolution_reference' => 'GA-HIST-2016',
                'resolution_date' => today()->subYears(2)->subDays(20)->toDateString(),
                'declared_on' => today()->subYears(2)->subDays(19)->toDateString(),
                'record_date' => today()->subYears(2)->subDays(5)->toDateString(),
                'payment_due_on' => today()->subYears(2)->toDateString(),
                'currency' => 'ETB',
                'declared_amount' => '100.0000',
                'allocation_method' => 'pro_rata_shares',
                'approved_balance_sheet_reference' => 'APPROVED-BS-HIST',
                'distributable_profit_amount' => '200.0000',
                'resolution_evidence_reference' => 'GA-EVIDENCE-HIST',
                'payment_method' => 'reinvestment_only',
                'is_historical' => true,
                'historical_source_category' => 'other',
                'historical_evidence_reference' => 'GA-HIST-ARCHIVE-EVIDENCE',
                'historical_import_reason' => 'Manual reconstruction from the archived 2016 register.',
                'accounting_framework' => 'ifrs_sme',
            ],
        );

        $this->distributionService()->certifyProfit((int) $tenant->id, (int) $distribution->id, (int) $reviewer->id);
        $this->distributionService()->recordHistoricalEntitlements(
            (int) $tenant->id,
            (int) $distribution->id,
            (int) $maker->id,
            [
                [
                    'shareholder_id' => $shareholders[0],
                    'gross_amount' => $firstGross,
                    'source_reference' => 'HIST-SOURCE-UNKNOWN',
                    'evidence_reference' => 'HIST-EVIDENCE-UNKNOWN',
                    'import_reason' => 'Transcribed from the signed archived 2016 register.',
                ],
                [
                    'shareholder_id' => $shareholders[1],
                    'gross_amount' => '40.0000',
                    'withholding_amount' => '6.0000',
                    'net_amount' => '34.0000',
                    'source_reference' => 'HIST-SOURCE-KNOWN',
                    'evidence_reference' => 'HIST-EVIDENCE-KNOWN',
                    'import_reason' => 'Reconciled to archived bank evidence and the signed 2016 register.',
                ],
            ],
        );
        $approved = $this->distributionService()->approveHistoricalEntitlements(
            (int) $tenant->id, (int) $distribution->id, (int) $approver->id
        );

        return [$tenant, $approved, $maker, $reviewer, $approver, $shareholders, $approved->items->values()->all()];
    }

    private function attachTenantMember(Tenant $tenant, User $user): void
    {
        $user->forceFill(['default_tenant_id' => $tenant->id])->save();
        $user->tenants()->syncWithoutDetaching([
            $tenant->id => [
                'status' => TenantMembership::STATUS_ACTIVE,
                'joined_at' => now(),
            ],
        ]);
    }

    private function grantFinancePermission(User $user, Tenant $tenant, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            [
                'name_am' => $slug,
                'name_en' => $slug,
                'description_am' => $slug,
                'description_en' => $slug,
                'category' => 'finance',
                'scope' => 'tenant',
                'tenant_id' => $tenant->id,
                'is_active' => true,
                'is_system' => false,
            ],
        );
        $user->permissions()->syncWithoutDetaching([
            $permission->id => ['assigned_at' => now()],
        ]);
        DB::table('scoped_permission_assignments')->insertOrIgnore([
            'tenant_id' => $tenant->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'permission_id' => $permission->id,
            'scope_type' => 'tenant',
            'status' => 'active',
            'assigned_at' => now(),
            'assigned_by' => $user->id,
            'reason' => 'Historical dividend lifecycle test fixture',
            'valid_from' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(AuthorizationService::class)->clearUserCache($user);
    }

    private function paymentData(string $reference, string $amount): array
    {
        return [
            'payment_reference' => $reference,
            'source_reference' => 'APPROVED-VOUCHER-'.$reference,
            'evidence_reference' => 'SCANNED-BANK-RECEIPT-'.$reference,
            'paid_on' => today()->subYears(2)->toDateString(),
            'amount' => $amount,
            'payment_method' => 'bank_transfer',
        ];
    }

    private function distributionService(): AnnualDividendDistributionService
    {
        $journals = new JournalEntryService(new JournalSourceReferenceResolverRegistry([]));
        return new AnnualDividendDistributionService(new GovernancePenaltySettlementService($journals));
    }

    private function historical(): HistoricalDividendLifecycleService
    {
        return new HistoricalDividendLifecycleService();
    }
}
