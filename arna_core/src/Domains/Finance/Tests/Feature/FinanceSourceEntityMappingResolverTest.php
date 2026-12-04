<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use MaaleArna\Arna\Core\Auth\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalSourceType;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalSourceEntityMapping;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalSourceEntityMappingResolver;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalSourceReferenceResolverRegistry;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class FinanceSourceEntityMappingResolverTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_valid_source_record_and_active_mapping_for_requested_entity_are_accepted(): void
    {
        [$tenant, $entity] = $this->tenantAndEntity();
        $sourceId = $this->createShareHoldingEntry((int) $tenant->id);
        $this->createMapping((int) $tenant->id, (int) $entity->id, $sourceId);

        app(JournalSourceEntityMappingResolver::class)->assertValid(
            JournalSourceType::SHAREHOLDER,
            $sourceId,
            (int) $tenant->id,
            (int) $entity->id,
        );

        $this->assertTrue(true);
    }

    #[Test]
    public function test_container_registry_composes_transaction_resolver_and_fails_closed_for_unmapped_types(): void
    {
        [$tenant, $entity] = $this->tenantAndEntity();
        $sourceId = $this->createShareHoldingEntry((int) $tenant->id);
        $this->createMapping((int) $tenant->id, (int) $entity->id, $sourceId);

        DB::transaction(function () use ($tenant, $entity, $sourceId): void {
            app(JournalSourceReferenceResolverRegistry::class)->assertValid(
                JournalSourceType::SHAREHOLDER,
                $sourceId,
                (int) $tenant->id,
                (int) $entity->id,
            );
        });

        $this->expectException(ValidationException::class);
        app(JournalSourceReferenceResolverRegistry::class)->assertValid(
            JournalSourceType::PROCUREMENT,
            'procurement:1',
            (int) $tenant->id,
            (int) $entity->id,
        );
    }

    #[Test]
    public function test_wallet_payment_and_loan_disbursement_transaction_ids_require_persisted_tenant_records_and_mappings(): void
    {
        [$tenant, $entity] = $this->tenantAndEntity();
        $shareholderId = $this->createShareholder((int) $tenant->id);
        $now = now();

        $walletId = DB::table('wallets')->insertGetId([
            'tenant_id' => (int) $tenant->id,
            'shareholder_id' => $shareholderId,
            'currency' => 'ETB',
            'current_balance' => '0.0000',
            'is_active' => true,
            'opened_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $paymentId = DB::table('wallet_payments')->insertGetId([
            'wallet_id' => $walletId,
            'currency' => 'ETB',
            'amount' => '20.0000',
            'unapplied_amount' => '20.0000',
            'received_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $walletSourceId = 'wallet_payment:' . $paymentId;

        $productId = DB::table('loan_products')->insertGetId([
            'tenant_id' => (int) $tenant->id,
            'code' => 'FIN-RESOLVER-LOAN',
            'name_en' => 'Finance resolver loan product',
            'currency' => 'ETB',
            'min_principal' => '10.0000',
            'max_principal' => '1000.0000',
            'min_term_months' => 1,
            'max_term_months' => 24,
            'default_installment_frequency' => 'monthly',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $loanId = DB::table('loans')->insertGetId([
            'tenant_id' => (int) $tenant->id,
            'borrower_shareholder_id' => $shareholderId,
            'loan_product_id' => $productId,
            'status' => 'disbursed',
            'principal_amount' => '100.0000',
            'term_months' => 12,
            'currency' => 'ETB',
            'settled_amount' => '0.0000',
            'outstanding_principal' => '100.0000',
            'outstanding_interest' => '0.0000',
            'outstanding_penalty' => '0.0000',
            'application_date' => $now,
            'disbursement_date' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $obligationId = DB::table('wallet_obligations')->insertGetId([
            'wallet_id' => $walletId,
            'component' => 'principal',
            'currency' => 'ETB',
            'original_amount' => '100.0000',
            'outstanding_amount' => '100.0000',
            'occurred_at' => $now,
            'reference_type' => 'Loan',
            'reference_id' => (string) $loanId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('wallet_payments')->where('id', $paymentId)->update([
            'reference_type' => 'LoanRepayment',
            'reference_id' => (string) $loanId,
        ]);
        $allocationId = DB::table('wallet_payment_allocations')->insertGetId([
            'wallet_id' => $walletId,
            'payment_id' => $paymentId,
            'obligation_id' => $obligationId,
            'amount' => '20.0000',
            'allocated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $walletObligationSourceId = 'wallet_obligation:' . $obligationId;
        $walletAllocationSourceId = 'wallet_allocation:' . $allocationId;
        $loanSourceId = 'loan_disbursement:' . $loanId;
        $loanRepaymentSourceId = 'loan_repayment:' . $paymentId;
        $this->createMapping((int) $tenant->id, (int) $entity->id, $walletSourceId, JournalSourceEntityMapping::STATUS_ACTIVE, JournalSourceType::WALLET);
        $this->createMapping((int) $tenant->id, (int) $entity->id, $walletObligationSourceId, JournalSourceEntityMapping::STATUS_ACTIVE, JournalSourceType::WALLET);
        $this->createMapping((int) $tenant->id, (int) $entity->id, $walletAllocationSourceId, JournalSourceEntityMapping::STATUS_ACTIVE, JournalSourceType::WALLET);
        $this->createMapping((int) $tenant->id, (int) $entity->id, $loanSourceId, JournalSourceEntityMapping::STATUS_ACTIVE, JournalSourceType::LOAN);
        $this->createMapping((int) $tenant->id, (int) $entity->id, $loanRepaymentSourceId, JournalSourceEntityMapping::STATUS_ACTIVE, JournalSourceType::LOAN);

        DB::transaction(function () use ($tenant, $entity, $walletSourceId, $walletObligationSourceId, $walletAllocationSourceId, $loanSourceId, $loanRepaymentSourceId): void {
            $registry = app(JournalSourceReferenceResolverRegistry::class);
            $registry->assertValid(JournalSourceType::WALLET, $walletSourceId, (int) $tenant->id, (int) $entity->id);
            $registry->assertValid(JournalSourceType::WALLET, $walletObligationSourceId, (int) $tenant->id, (int) $entity->id);
            $registry->assertValid(JournalSourceType::WALLET, $walletAllocationSourceId, (int) $tenant->id, (int) $entity->id);
            $registry->assertValid(JournalSourceType::LOAN, $loanSourceId, (int) $tenant->id, (int) $entity->id);
            $registry->assertValid(JournalSourceType::LOAN, $loanRepaymentSourceId, (int) $tenant->id, (int) $entity->id);
        });
        $this->assertSame(5, JournalSourceEntityMapping::query()->where('tenant_id', $tenant->id)->count());
    }

    #[Test]
    public function test_missing_source_record_is_rejected_even_if_mapping_row_exists(): void
    {
        [$tenant, $entity] = $this->tenantAndEntity();
        $this->createMapping((int) $tenant->id, (int) $entity->id, 'share_holding_entry:999999');

        $this->assertRejected(
            JournalSourceType::SHAREHOLDER,
            'share_holding_entry:999999',
            (int) $tenant->id,
            (int) $entity->id,
        );
    }

    #[Test]
    public function test_bare_shareholder_aggregate_id_is_not_accepted_as_a_transaction_reference(): void
    {
        [$tenant, $entity] = $this->tenantAndEntity();
        $shareholderId = $this->createShareholder((int) $tenant->id);
        $this->createMapping((int) $tenant->id, (int) $entity->id, (string) $shareholderId);

        $this->assertRejected(
            JournalSourceType::SHAREHOLDER,
            (string) $shareholderId,
            (int) $tenant->id,
            (int) $entity->id,
        );
    }

    #[Test]
    public function test_inactive_source_mapping_is_rejected(): void
    {
        [$tenant, $entity] = $this->tenantAndEntity();
        $sourceId = $this->createShareHoldingEntry((int) $tenant->id);
        $this->createMapping(
            (int) $tenant->id,
            (int) $entity->id,
            $sourceId,
            JournalSourceEntityMapping::STATUS_INACTIVE,
        );

        $this->assertRejected(
            JournalSourceType::SHAREHOLDER,
            $sourceId,
            (int) $tenant->id,
            (int) $entity->id,
        );
    }

    #[Test]
    public function test_source_record_owned_by_another_tenant_is_rejected(): void
    {
        [$tenant, $entity] = $this->tenantAndEntity();
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $sourceId = $this->createShareHoldingEntry((int) $otherTenant->id);
        $this->createMapping((int) $tenant->id, (int) $entity->id, $sourceId);

        $this->assertRejected(
            JournalSourceType::SHAREHOLDER,
            $sourceId,
            (int) $tenant->id,
            (int) $entity->id,
        );
    }

    #[Test]
    public function test_mapping_to_a_different_legal_entity_is_rejected(): void
    {
        [$tenant, $entity] = $this->tenantAndEntity();
        $otherEntity = $this->createEntity((int) $tenant->id, 'OTHER');
        $sourceId = $this->createShareHoldingEntry((int) $tenant->id);
        $this->createMapping((int) $tenant->id, (int) $entity->id, $sourceId);

        $this->assertRejected(
            JournalSourceType::SHAREHOLDER,
            $sourceId,
            (int) $tenant->id,
            (int) $otherEntity->id,
        );
    }

    #[Test]
    public function test_governance_penalty_settlement_is_registered_but_missing_or_ineligible_source_is_rejected(): void
    {
        [$tenant, $entity] = $this->tenantAndEntity();

        $this->assertTrue(
            app(JournalSourceEntityMappingResolver::class)->supports(JournalSourceType::GOVERNANCE_PENALTY_SETTLEMENT)
        );

        $this->assertRejected(
            JournalSourceType::GOVERNANCE_PENALTY_SETTLEMENT,
            'missing-settlement-999',
            (int) $tenant->id,
            (int) $entity->id,
        );
    }

    #[Test]
    public function test_unsupported_source_type_is_rejected_by_resolver(): void
    {
        [$tenant, $entity] = $this->tenantAndEntity();

        $this->assertFalse(
            app(JournalSourceEntityMappingResolver::class)->supports(JournalSourceType::PROCUREMENT)
        );

        $this->assertRejected(
            JournalSourceType::PROCUREMENT,
            'procurement-1',
            (int) $tenant->id,
            (int) $entity->id,
        );
    }

    /**
     * @return array{Tenant, LegalEntity}
     */
    private function tenantAndEntity(): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);

        return [$tenant, $this->createEntity((int) $tenant->id, 'MAIN')];
    }

    private function createEntity(int $tenantId, string $code): LegalEntity
    {
        return LegalEntity::query()->create([
            'tenant_id' => $tenantId,
            'code' => $code,
            'name_en' => 'Test ' . $code,
            'base_currency' => 'ETB',
            'status' => 'active',
        ]);
    }

    private function createShareholder(int $tenantId): int
    {
        return (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenantId,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Resolver Test',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createShareHoldingEntry(int $tenantId): string
    {
        $shareholderId = $this->createShareholder($tenantId);
        $now = now();
        $shareClassId = DB::table('share_classes')->insertGetId([
            'code' => 'FIN-RESOLVER-CLASS',
            'name_en' => 'Finance resolver test class',
            'par_value' => '1.0000',
            'currency' => 'ETB',
            'is_active' => true,
            'is_treasury_eligible' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $holdingId = DB::table('share_holdings')->insertGetId([
            'shareholder_id' => $shareholderId,
            'share_class_id' => $shareClassId,
            'current_quantity' => '1.0000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $entryId = DB::table('share_holding_entries')->insertGetId([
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

    private function createMapping(
        int $tenantId,
        int $legalEntityId,
        int|string $sourceId,
        string $status = JournalSourceEntityMapping::STATUS_ACTIVE,
        JournalSourceType $sourceType = JournalSourceType::SHAREHOLDER,
    ): void {
        $mapping = new JournalSourceEntityMapping();
        $mapping->fill([
            'tenant_id' => $tenantId,
            'legal_entity_id' => $legalEntityId,
            'source_type' => $sourceType->value,
            'source_id' => (string) $sourceId,
            'created_by' => null,
            'mapping_reason' => 'Automated resolver regression test fixture',
        ]);
        $approver = User::factory()->create();
        $mapping->forceFill([
            'status' => $status,
            'approved_by' => $status === JournalSourceEntityMapping::STATUS_APPROVED ? $approver->id : null,
            'approved_at' => $status === JournalSourceEntityMapping::STATUS_APPROVED ? now() : null,
        ]);
        $mapping->save();
    }

    private function assertRejected(
        JournalSourceType $sourceType,
        string $sourceId,
        int $tenantId,
        int $legalEntityId,
    ): void {
        try {
            app(JournalSourceEntityMappingResolver::class)->assertValid(
                $sourceType,
                $sourceId,
                $tenantId,
                $legalEntityId,
            );
            $this->fail('The resolver should reject this source reference.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source_id', $exception->errors());
        }
    }
}
