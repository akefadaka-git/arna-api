<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class MyDividendStatementsControllerTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function me_dividend_statements_include_direct_and_representative_accounts_with_historical_reconciliation(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $maker = User::factory()->create();
        $reviewer = User::factory()->create();

        $user->forceFill(['default_tenant_id' => $tenant->id])->save();
        $user->tenants()->attach($tenant->id, ['status' => 'active', 'joined_at' => now()]);
        $this->grantTenantPermission($user, $tenant, 'shareholder.view_own');

        $directId = $this->createShareholder($tenant, [
            'shareholder_number' => 'SH-MY-DIV-001',
            'shareholder_type' => 'individual',
            'first_name_am' => 'አበበ',
            'father_name_am' => 'ከበደ',
            'user_id' => $user->id,
        ]);
        $representedId = $this->createShareholder($tenant, [
            'shareholder_number' => 'SH-MY-DIV-002',
            'shareholder_type' => 'company',
            'entity_name_am' => 'የተወከለ ድርጅት',
            'entity_name_en' => 'Represented Entity',
            'representative_user_id' => $user->id,
        ]);
        $unrelatedId = $this->createShareholder($tenant, [
            'shareholder_number' => 'SH-MY-DIV-003',
            'shareholder_type' => 'individual',
            'first_name_am' => 'ሌላ',
            'father_name_am' => 'ባለአክሲዮን',
            'user_id' => $otherUser->id,
        ]);

        $entity = LegalEntity::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'MY-DIV-STATEMENT',
            'name_en' => 'Shareholder Statement Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
        ]);

        $distributionId = (int) DB::table('finance_dividend_distributions')->insertGetId([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'distribution_reference' => 'MY-DIV-STATEMENT-2016',
            'financial_year' => '2016 E.C.',
            'resolution_reference' => 'GA-MY-DIV-2016-001',
            'resolution_date' => '2026-12-01',
            'declared_on' => '2026-12-02',
            'record_date' => '2026-12-03',
            'payment_due_on' => '2027-01-30',
            'currency' => 'ETB',
            'declared_amount' => '300.0000',
            'allocation_method' => 'pro_rata_shares',
            'withholding_rate_bps' => 0,
            'status' => 'historical_approved',
            'snapshot_row_count' => 3,
            'eligible_share_quantity' => null,
            'gross_total' => null,
            'withholding_total' => null,
            'net_total' => null,
            'snapshot_sha256' => hash('sha256', 'my-dividend-statement'),
            'snapshot_at' => now(),
            'created_by' => $maker->id,
            'approved_by' => $reviewer->id,
            'approved_at' => now(),
            'approved_balance_sheet_reference' => 'ARCHIVE-BS-2016',
            'distributable_profit_amount' => '300.0000',
            'resolution_evidence_reference' => 'GA-ARCHIVE-2016',
            'payment_method' => 'reinvestment_only',
            'is_historical' => true,
            'dividend_mode' => 'historical_manual',
            'historical_source_category' => 'other',
            'historical_evidence_reference' => 'ARCHIVE-2016-DIVIDEND-REGISTER',
            'historical_import_reason' => 'Reconstructed from signed historical registers.',
            'historical_imported_at' => now(),
            'historical_timing_exception' => true,
            'accounting_framework' => 'ifrs_sme',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $itemIds = [];
        foreach ([
            $directId => ['gross' => '100.0000', 'withholding' => '0.0000', 'net' => '100.0000'],
            $representedId => ['gross' => '100.0000', 'withholding' => null, 'net' => null],
            $unrelatedId => ['gross' => '100.0000', 'withholding' => '0.0000', 'net' => '100.0000'],
        ] as $shareholderId => $amounts) {
            $itemIds[$shareholderId] = (int) DB::table('finance_dividend_distribution_items')->insertGetId([
                'tenant_id' => $tenant->id,
                'distribution_id' => $distributionId,
                'shareholder_id' => $shareholderId,
                'eligible_share_quantity' => null,
                'weighted_share_quantity' => null,
                'gross_amount' => $amounts['gross'],
                'withholding_amount' => $amounts['withholding'],
                'net_amount' => $amounts['net'],
                'historical_original_gross_amount' => $amounts['gross'],
                'historical_dividend_per_share_rate' => null,
                'historical_source_reference' => 'ARCHIVE-REGISTER-'.$shareholderId,
                'historical_evidence_reference' => 'ARCHIVE-EVIDENCE-'.$shareholderId,
                'historical_import_reason' => 'Transcribed from the signed 2016 shareholder register.',
                'historical_entered_by' => $maker->id,
                'historical_approved_by' => $reviewer->id,
                'historical_approved_at' => now(),
                'payable_id' => null,
                'tax_assessment_id' => null,
                'tax_treatment' => 'manual',
                'tax_rate_bps' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('finance_historical_dividend_payments')->insert([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'distribution_id' => $distributionId,
            'distribution_item_id' => $itemIds[$directId],
            'shareholder_id' => $directId,
            'payment_reference' => 'HIST-MY-DIV-PAY-001',
            'source_reference' => 'ARCHIVE-BANK-RECEIPT-001',
            'evidence_reference' => 'HIST-BANK-EVIDENCE-001',
            'paid_on' => '2016-12-15',
            'amount' => '25.0000',
            'entitlement_net_at_record' => '100.0000',
            'outstanding_net_at_record' => '100.0000',
            'currency' => 'ETB',
            'payment_method' => 'bank_transfer',
            'status' => 'approved',
            'reconciliation_status' => 'entitlement_bounded',
            'created_by' => $maker->id,
            'approved_by' => $reviewer->id,
            'approved_at' => now(),
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('finance_historical_dividend_entitlement_adjustments')->insert([
            'tenant_id' => $tenant->id,
            'distribution_id' => $distributionId,
            'distribution_item_id' => $itemIds[$directId],
            'shareholder_id' => $directId,
            'gross_delta' => '10.0000',
            'withholding_delta' => '0.0000',
            'net_delta' => '10.0000',
            'before_gross_amount' => '100.0000',
            'after_gross_amount' => '110.0000',
            'before_withholding_amount' => '0.0000',
            'after_withholding_amount' => '0.0000',
            'before_net_amount' => '100.0000',
            'after_net_amount' => '110.0000',
            'reason' => 'Approved correction from archived register evidence.',
            'source_reference' => 'ARCHIVE-REGISTER-CORRECTION-001',
            'evidence_reference' => 'HIST-ADJUSTMENT-EVIDENCE-001',
            'status' => 'approved',
            'created_by' => $maker->id,
            'approved_by' => $reviewer->id,
            'approved_at' => now(),
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($user, ['*']);
        $response = $this->withHeaders(['X-Tenant-ID' => (string) $tenant->id])
            ->getJson('/api/shareholders/me/dividends');

        $response->assertOk();
        $rows = collect($response->json('data'));
        $this->assertCount(2, $rows);
        $returnedIds = $rows->pluck('shareholder_id')->map(fn ($id): int => (int) $id)->all();
        $this->assertEqualsCanonicalizing([$directId, $representedId], $returnedIds);
        $this->assertNotContains($unrelatedId, $returnedIds);

        $direct = $rows->firstWhere('shareholder_id', $directId);
        $this->assertSame('historical_manual', $direct['dividend_mode']);
        $this->assertSame(0, bccomp((string) $direct['historical_paid_amount'], '25.0000', 4));
        $this->assertSame(0, bccomp((string) $direct['historical_adjustment_net_amount'], '10.0000', 4));
        $this->assertSame(0, bccomp((string) $direct['remaining_payable_amount'], '85.0000', 4));
        $this->assertNull($direct['historical_gross_upper_bound_outstanding']);

        $represented = $rows->firstWhere('shareholder_id', $representedId);
        $this->assertNull($represented['remaining_payable_amount']);
        $this->assertSame(0, bccomp((string) $represented['historical_gross_upper_bound_outstanding'], '100.0000', 4));
    }

    private function createShareholder(Tenant $tenant, array $attributes): int
    {
        return (int) DB::table('shareholders')->insertGetId(array_merge([
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    private function grantTenantPermission(User $user, Tenant $tenant, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            [
                'name_am' => $slug,
                'name_en' => $slug,
                'description_am' => $slug,
                'description_en' => $slug,
                'category' => 'shareholder',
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
            'reason' => 'My dividend statement test fixture',
            'valid_from' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(AuthorizationService::class)->clearUserCache($user);
    }
}
