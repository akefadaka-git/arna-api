<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalSourceType;
use MaaleArna\Arna\Core\Domains\Finance\Models\FinanceInboxEvent;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalEntry;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalEntryService;
use MaaleArna\Arna\Core\Domains\Finance\Services\FinanceSourceEventEnvelope;
use MaaleArna\Arna\Core\Domains\Finance\Services\FinanceSubledgerInboxService;
use MaaleArna\Arna\Core\Domains\Finance\Services\FinancePersistedSourceValidator;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalSourceReferenceResolverRegistry;
use MaaleArna\Arna\Core\Domains\Finance\Services\SubledgerIntegrationService;
use MaaleArna\Arna\Core\Domains\Finance\Services\WalletFinanceSourceEventAdapter;
use MaaleArna\Arna\Core\Domains\Finance\Services\LoanFinanceSourceEventAdapter;
use MaaleArna\Arna\Core\Domains\Loan\Events\LoanDisbursed;
use MaaleArna\Arna\Core\Domains\Loan\Events\LoanRepaymentRecorded;
use MaaleArna\Arna\Core\Domains\Loan\Models\Loan;
use MaaleArna\Arna\Core\Domains\Wallet\Events\ObligationRecorded;
use MaaleArna\Arna\Core\Domains\Wallet\Events\PaymentAllocated;
use MaaleArna\Arna\Core\Domains\Wallet\Events\PaymentReceived;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Obligation;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Payment;
use MaaleArna\Arna\Core\Domains\Wallet\Models\PaymentAllocation;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Wallet;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class FinanceWalletLoanSourceEventAdapterTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_captures_wallet_and_loan_facts_with_shared_payment_and_obligation_keys(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $sourceValidator = \Mockery::mock(FinancePersistedSourceValidator::class);
        $sourceValidator->shouldReceive('walletPayment')->twice()->andReturn((int) $tenant->id);
        $sourceValidator->shouldReceive('walletObligation')->once()->andReturn((int) $tenant->id);
        $sourceValidator->shouldReceive('walletAllocation')->once()->andReturn((int) $tenant->id);
        $sourceValidator->shouldReceive('loanDisbursement')->once()->andReturn((int) $tenant->id);
        $sourceValidator->shouldReceive('loanRepayment')->twice()->andReturn((int) $tenant->id);
        app()->instance(FinancePersistedSourceValidator::class, $sourceValidator);

        $wallet = new Wallet();
        $wallet->forceFill([
            'id' => 701,
            'tenant_id' => (int) $tenant->id,
            'currency' => 'ETB',
        ]);

        $payment = new Payment();
        $payment->forceFill([
            'id' => 901,
            'wallet_id' => 701,
            'currency' => 'ETB',
            'amount' => '50.0000',
            'unapplied_amount' => '0.0000',
            'received_at' => '2026-12-01 10:00:00',
            'reference_type' => 'Loan',
            'reference_id' => '501',
        ]);
        $payment->setRelation('wallet', $wallet);

        $obligation = new Obligation();
        $obligation->forceFill([
            'id' => 801,
            'wallet_id' => 701,
            'component' => 'principal',
            'currency' => 'ETB',
            'original_amount' => '100.0000',
            'outstanding_amount' => '50.0000',
            'occurred_at' => '2026-12-01 09:00:00',
            'reference_type' => 'Loan',
            'reference_id' => '501',
        ]);
        $obligation->setRelation('wallet', $wallet);

        $allocation = new PaymentAllocation();
        $allocation->forceFill([
            'id' => 1001,
            'wallet_id' => 701,
            'payment_id' => 901,
            'obligation_id' => 801,
            'amount' => '50.0000',
            'allocated_at' => '2026-12-01 10:01:00',
        ]);
        $allocation->setRelation('wallet', $wallet);
        $allocation->setRelation('payment', $payment);
        $allocation->setRelation('obligation', $obligation);

        $loan = new Loan();
        $loan->forceFill([
            'id' => 501,
            'tenant_id' => (int) $tenant->id,
            'borrower_shareholder_id' => 301,
            'loan_product_id' => 41,
            'principal_amount' => '100.0000',
            'currency' => 'ETB',
            'disbursement_date' => '2026-11-01 09:00:00',
        ]);

        $walletAdapter = app(WalletFinanceSourceEventAdapter::class);
        $loanAdapter = app(LoanFinanceSourceEventAdapter::class);

        $walletAdapter->paymentReceived(new PaymentReceived($payment));
        $walletAdapter->obligationRecorded(new ObligationRecorded($obligation));
        $walletAdapter->paymentAllocated(new PaymentAllocated($allocation));
        $loanAdapter->disbursed(new LoanDisbursed($loan, 701, 801));
        $loanAdapter->repaymentRecorded(new LoanRepaymentRecorded($loan, $payment, [$allocation], '50.0000'));

        $mismatchedPayment = new Payment();
        $mismatchedPayment->forceFill([
            'id' => 902,
            'wallet_id' => 701,
            'currency' => 'ETB',
            'amount' => '25.0000',
            'unapplied_amount' => '25.0000',
            'received_at' => '2026-12-01 10:02:00',
        ]);
        $loanAdapter->repaymentRecorded(new LoanRepaymentRecorded($loan, $mismatchedPayment, [$allocation], '25.0000'));

        // Replaying the same immutable Wallet event is idempotent.
        $walletAdapter->paymentReceived(new PaymentReceived($payment));

        $this->assertSame(5, FinanceInboxEvent::query()->where('tenant_id', $tenant->id)->count());

        $walletPayment = FinanceInboxEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('source_type', JournalSourceType::WALLET->value)
            ->where('event_type', 'wallet.payment.received')
            ->firstOrFail();
        $walletObligation = FinanceInboxEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('source_type', JournalSourceType::WALLET->value)
            ->where('event_type', 'wallet.obligation.recorded')
            ->firstOrFail();
        $walletAllocation = FinanceInboxEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('source_type', JournalSourceType::WALLET->value)
            ->where('event_type', 'wallet.payment.allocated')
            ->firstOrFail();
        $loanDisbursement = FinanceInboxEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('source_type', JournalSourceType::LOAN->value)
            ->where('event_type', 'loan.disbursement.recorded')
            ->firstOrFail();
        $loanRepayment = FinanceInboxEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('source_type', JournalSourceType::LOAN->value)
            ->where('source_event_id', 'repayment:901')
            ->firstOrFail();
        $this->assertSame('1.0.0', $walletPayment->payload['_finance_event']['contract_version']);
        $this->assertSame((int) $tenant->id, $walletPayment->payload['_finance_event']['tenant_id']);
        $this->assertSame('wallet', $walletPayment->payload['_finance_event']['source_aggregate_type']);
        $this->assertSame('701', $walletPayment->payload['_finance_event']['source_aggregate_id']);
        $this->assertSame('901', $walletPayment->payload['_finance_event']['source_transaction_id']);
        $this->assertSame('loan:501', $walletPayment->payload['_finance_event']['correlation_id']);
        $this->assertSame('loan:501', $loanRepayment->payload['_finance_event']['correlation_id']);
        $this->assertSame('loan:501', $walletObligation->payload['_finance_event']['correlation_id']);
        $this->assertSame('loan:501', $walletAllocation->payload['_finance_event']['correlation_id']);
        $this->assertSame('non_cash_settlement_allocation', $walletAllocation->payload['payload']['economic_effect']['kind']);
        $this->assertSame('cash_settlement', $walletPayment->payload['payload']['economic_effect']['kind']);
        $this->assertSame('loan', $loanDisbursement->payload['_finance_event']['source_aggregate_type']);
        $this->assertSame('501', $loanDisbursement->payload['_finance_event']['source_aggregate_id']);
        $this->assertSame('501', $loanDisbursement->payload['_finance_event']['source_transaction_id']);
        $this->assertSame('disbursement:501', $loanDisbursement->payload['_finance_event']['source_event_id']);
        $this->assertSame('901', $loanRepayment->payload['_finance_event']['source_transaction_id']);
        $this->assertSame('repayment:901', $loanRepayment->payload['_finance_event']['source_event_id']);
        $this->assertSame(901, $walletPayment->payload['payload']['correlation']['payment_id']);
        $this->assertSame(801, $walletObligation->payload['payload']['correlation']['wallet_obligation_id']);
        $this->assertSame(901, $walletAllocation->payload['payload']['correlation']['payment_id']);
        $this->assertSame(801, $walletAllocation->payload['payload']['correlation']['wallet_obligation_id']);
        $this->assertSame(801, $loanDisbursement->payload['payload']['correlation']['wallet_obligation_id']);
        $this->assertSame(901, $loanRepayment->payload['payload']['correlation']['payment_id']);
        $this->assertTrue($loanRepayment->payload['payload']['correlation']['correlation_consistent']);
        $this->assertSame(1001, $loanRepayment->payload['payload']['repayment']['allocations'][0]['allocation_id']);

        foreach ([$walletPayment, $walletObligation, $walletAllocation, $loanDisbursement, $loanRepayment] as $inboxEvent) {
            $this->assertSame(FinanceInboxEvent::QUARANTINED, $inboxEvent->status);
            $this->assertNull($inboxEvent->journal_id);
        }

        $this->assertSame(0, JournalEntry::query()->count());
    }


    #[Test]
    public function it_derives_wallet_tenant_from_persisted_records_and_rejects_tampered_source_snapshots(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $now = now();

        $shareholderA = DB::table('shareholders')->insertGetId([
            'tenant_id' => (int) $tenantA->id,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Finance Test A',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $shareholderB = DB::table('shareholders')->insertGetId([
            'tenant_id' => (int) $tenantB->id,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Finance Test B',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $walletA = DB::table('wallets')->insertGetId([
            'tenant_id' => (int) $tenantA->id,
            'shareholder_id' => $shareholderA,
            'currency' => 'ETB',
            'current_balance' => '0.0000',
            'is_active' => true,
            'opened_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $walletB = DB::table('wallets')->insertGetId([
            'tenant_id' => (int) $tenantB->id,
            'shareholder_id' => $shareholderB,
            'currency' => 'ETB',
            'current_balance' => '0.0000',
            'is_active' => true,
            'opened_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $paymentId = DB::table('wallet_payments')->insertGetId([
            'wallet_id' => $walletA,
            'currency' => 'ETB',
            'amount' => '50.0000',
            'unapplied_amount' => '50.0000',
            'received_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $validator = app(FinancePersistedSourceValidator::class);
        $persistedSnapshot = Payment::query()->findOrFail($paymentId);
        $this->assertSame((int) $tenantA->id, $validator->walletPayment($persistedSnapshot));

        $crossTenantSnapshot = clone $persistedSnapshot;
        $crossTenantSnapshot->forceFill(['wallet_id' => $walletB]);
        try {
            $validator->walletPayment($crossTenantSnapshot);
            $this->fail('A Wallet event snapshot cannot redirect a persisted payment to another tenant wallet.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $alteredAmountSnapshot = clone $persistedSnapshot;
        $alteredAmountSnapshot->forceFill(['amount' => '500.0000']);
        try {
            $validator->walletPayment($alteredAmountSnapshot);
            $this->fail('A Wallet event snapshot cannot change the persisted payment amount.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    #[Test]
    public function it_rejects_loan_disbursement_snapshots_with_tampered_tenant_or_borrower_identity(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $now = now();

        $borrowerA = DB::table('shareholders')->insertGetId([
            'tenant_id' => (int) $tenantA->id,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Loan Source A',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $borrowerB = DB::table('shareholders')->insertGetId([
            'tenant_id' => (int) $tenantB->id,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Loan Source B',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $productId = DB::table('loan_products')->insertGetId([
            'tenant_id' => (int) $tenantA->id,
            'code' => 'FIN-VAL-01',
            'name_en' => 'Finance validation product',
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
            'tenant_id' => (int) $tenantA->id,
            'borrower_shareholder_id' => $borrowerA,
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

        $persistedLoan = Loan::query()->findOrFail($loanId);
        $validator = app(FinancePersistedSourceValidator::class);

        $crossTenantSnapshot = clone $persistedLoan;
        $crossTenantSnapshot->forceFill(['tenant_id' => (int) $tenantB->id]);
        try {
            $validator->loanDisbursement(new LoanDisbursed($crossTenantSnapshot, 1, 1));
            $this->fail('A Loan event cannot claim a different tenant from its persisted Loan.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $alteredBorrowerSnapshot = clone $persistedLoan;
        $alteredBorrowerSnapshot->forceFill(['borrower_shareholder_id' => $borrowerB]);
        try {
            $validator->loanDisbursement(new LoanDisbursed($alteredBorrowerSnapshot, 1, 1));
            $this->fail('A Loan event cannot substitute a different borrower for its persisted Loan.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    #[Test]
    public function it_rejects_tampered_persisted_loan_repayment_payment_and_allocation_snapshots(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $now = now();
        $shareholderId = DB::table('shareholders')->insertGetId([
            'tenant_id' => (int) $tenant->id,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Loan Repayment Source',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $productId = DB::table('loan_products')->insertGetId([
            'tenant_id' => (int) $tenant->id,
            'code' => 'FIN-REPAY-VAL-01',
            'name_en' => 'Finance repayment validation product',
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
            'status' => 'active',
            'principal_amount' => '100.0000',
            'term_months' => 12,
            'currency' => 'ETB',
            'settled_amount' => '20.0000',
            'outstanding_principal' => '80.0000',
            'outstanding_interest' => '0.0000',
            'outstanding_penalty' => '0.0000',
            'application_date' => $now,
            'disbursement_date' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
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
            'unapplied_amount' => '0.0000',
            'received_at' => $now,
            'reference_type' => 'LoanRepayment',
            'reference_id' => (string) $loanId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $obligationId = DB::table('wallet_obligations')->insertGetId([
            'wallet_id' => $walletId,
            'component' => 'principal',
            'currency' => 'ETB',
            'original_amount' => '100.0000',
            'outstanding_amount' => '80.0000',
            'occurred_at' => $now,
            'reference_type' => 'Loan',
            'reference_id' => (string) $loanId,
            'created_at' => $now,
            'updated_at' => $now,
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

        $loan = Loan::query()->findOrFail($loanId);
        $payment = Payment::query()->findOrFail($paymentId);
        $allocation = PaymentAllocation::query()->findOrFail($allocationId);
        $validator = new FinancePersistedSourceValidator();

        $alteredPayment = clone $payment;
        $alteredPayment->forceFill(['amount' => '200.0000']);
        try {
            $validator->loanRepayment(new LoanRepaymentRecorded($loan, $alteredPayment, [$allocation], '20.0000'));
            $this->fail('A repayment event cannot change the persisted Wallet payment amount.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $alteredAllocation = clone $allocation;
        $alteredAllocation->forceFill(['obligation_id' => 999999]);
        try {
            $validator->loanRepayment(new LoanRepaymentRecorded($loan, $payment, [$alteredAllocation], '20.0000'));
            $this->fail('A repayment event cannot redirect a persisted allocation to another obligation.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    #[Test]
    public function it_rejects_wallet_event_snapshots_without_authoritative_persisted_source_records(): void
    {
        $validator = app(FinancePersistedSourceValidator::class);

        $payment = new Payment();
        $payment->forceFill(['id' => 99001, 'wallet_id' => 88001, 'currency' => 'ETB', 'amount' => '10.0000', 'received_at' => '2026-12-01 10:00:00']);
        try {
            $validator->walletPayment($payment);
            $this->fail('An event snapshot without a persisted payment must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $obligation = new Obligation();
        $obligation->forceFill(['id' => 99002, 'wallet_id' => 88001, 'component' => 'principal', 'currency' => 'ETB', 'original_amount' => '10.0000', 'occurred_at' => '2026-12-01 10:00:00']);
        try {
            $validator->walletObligation($obligation);
            $this->fail('An event snapshot without a persisted obligation must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $allocation = new PaymentAllocation();
        $allocation->forceFill(['id' => 99003, 'wallet_id' => 88001, 'payment_id' => 99001, 'obligation_id' => 99002, 'amount' => '10.0000', 'allocated_at' => '2026-12-01 10:00:00']);
        try {
            $validator->walletAllocation($allocation);
            $this->fail('An event snapshot without a persisted allocation must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $loan = new Loan();
        $loan->forceFill(['id' => 99004, 'tenant_id' => 1, 'principal_amount' => '10.0000', 'currency' => 'ETB']);
        try {
            $validator->loanDisbursement(new LoanDisbursed($loan, 88001, 88002));
            $this->fail('A disbursement event without a persisted Loan must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $repaymentPayment = new Payment();
        $repaymentPayment->forceFill(['id' => 99005, 'wallet_id' => 88001, 'currency' => 'ETB', 'amount' => '10.0000', 'received_at' => '2026-12-01 10:00:00']);
        try {
            $validator->loanRepayment(new LoanRepaymentRecorded($loan, $repaymentPayment, [], '10.0000'));
            $this->fail('A repayment event without a persisted Loan and payment must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    #[Test]
    public function it_rejects_reuse_of_a_transaction_identity_with_a_different_event_identity(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $inbox = app(FinanceSubledgerInboxService::class);

        $first = new FinanceSourceEventEnvelope(
            tenantId: (int) $tenant->id,
            sourceType: JournalSourceType::WALLET->value,
            sourceAggregateType: 'wallet',
            sourceAggregateId: '701',
            sourceTransactionId: '901',
            sourceEventId: 'payment:901',
            sourceEventVersion: '1',
            eventType: 'wallet.payment.received',
            occurredAt: '2026-12-01T10:00:00+00:00',
            effectiveAt: '2026-12-01T10:00:00+00:00',
            correlationId: null,
            causationId: null,
            reversalOfEventId: null,
            currency: 'ETB',
            evidenceRefs: [],
            payload: ['amount' => '50.0000'],
        );

        $inbox->receiveEnvelope($first);

        $second = new FinanceSourceEventEnvelope(
            tenantId: (int) $tenant->id,
            sourceType: JournalSourceType::WALLET->value,
            sourceAggregateType: 'wallet',
            sourceAggregateId: '701',
            sourceTransactionId: '901',
            sourceEventId: 'payment:901:replayed',
            sourceEventVersion: '1',
            eventType: 'wallet.payment.received',
            occurredAt: '2026-12-01T10:00:00+00:00',
            effectiveAt: '2026-12-01T10:00:00+00:00',
            correlationId: null,
            causationId: null,
            reversalOfEventId: null,
            currency: 'ETB',
            evidenceRefs: [],
            payload: ['amount' => '50.0000'],
        );

        $this->expectException(ConflictHttpException::class);
        $inbox->receiveEnvelope($second);
    }

    #[Test]
    public function no_wallet_loan_or_shareholder_source_can_post_without_a_registered_accounting_adapter(): void
    {
        $posting = new SubledgerIntegrationService(
            new JournalEntryService(new JournalSourceReferenceResolverRegistry()),
            [],
        );

        foreach ([JournalSourceType::WALLET, JournalSourceType::LOAN, JournalSourceType::SHAREHOLDER] as $sourceType) {
            try {
                $posting->postSource($sourceType, 1, 1, 1, 'source-100');
                $this->fail('A source without an approved posting adapter must remain disabled.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    #[Test]
    public function cross_source_reuse_of_one_economic_effect_claim_is_rejected_and_kept_quarantined(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $inbox = app(FinanceSubledgerInboxService::class);
        $effectKey = 'shared-cash-effect:tenant:' . (string) $tenant->id . ':payment:901';

        $walletEvent = new FinanceSourceEventEnvelope(
            tenantId: (int) $tenant->id,
            sourceType: JournalSourceType::WALLET->value,
            sourceAggregateType: 'wallet',
            sourceAggregateId: '701',
            sourceTransactionId: '901',
            sourceEventId: 'wallet-payment:901',
            sourceEventVersion: '1',
            eventType: 'wallet.payment.received',
            occurredAt: '2026-12-01T10:00:00+00:00',
            effectiveAt: '2026-12-01T10:00:00+00:00',
            correlationId: 'loan:501',
            causationId: null,
            reversalOfEventId: null,
            currency: 'ETB',
            evidenceRefs: [],
            payload: ['economic_effect' => ['owner' => 'wallet', 'kind' => 'cash_settlement'], 'amount' => '50.0000'],
            economicEffectKey: $effectKey,
        );
        $inbox->receiveEnvelope($walletEvent);

        $loanEvent = new FinanceSourceEventEnvelope(
            tenantId: (int) $tenant->id,
            sourceType: JournalSourceType::LOAN->value,
            sourceAggregateType: 'loan',
            sourceAggregateId: '501',
            sourceTransactionId: '901',
            sourceEventId: 'loan-repayment:901',
            sourceEventVersion: '1',
            eventType: 'loan.repayment.recorded',
            occurredAt: '2026-12-01T10:00:00+00:00',
            effectiveAt: '2026-12-01T10:00:00+00:00',
            correlationId: 'loan:501',
            causationId: null,
            reversalOfEventId: null,
            currency: 'ETB',
            evidenceRefs: [],
            payload: ['economic_effect' => ['owner' => 'loan', 'kind' => 'cash_settlement'], 'amount' => '50.0000'],
            economicEffectKey: $effectKey,
        );

        try {
            $inbox->receiveEnvelope($loanEvent);
            $this->fail('A second source must not claim the same economic effect.');
        } catch (ConflictHttpException) {
            $this->assertSame(1, DB::table('finance_economic_effect_claims')->where('tenant_id', $tenant->id)->count());
        }

        $this->assertSame(1, FinanceInboxEvent::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(FinanceInboxEvent::QUARANTINED, FinanceInboxEvent::query()->firstOrFail()->status);
        $this->assertSame(0, JournalEntry::query()->count());
    }

    #[Test]
    public function same_owner_claim_replay_is_idempotent_but_changed_effect_payload_is_rejected(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $claims = app(\MaaleArna\Arna\Core\Domains\Finance\Services\FinanceEconomicEffectClaimService::class);
        $args = [
            'tenantId' => (int) $tenant->id,
            'economicEffectKey' => 'wallet-cash-settlement:' . (string) $tenant->id . ':payment:902',
            'sourceType' => JournalSourceType::WALLET->value,
            'sourceTransactionId' => '902',
            'sourceEventId' => 'wallet-payment:902',
            'effectKind' => 'cash_settlement',
        ];

        $first = $claims->claim(...$args, effectPayload: ['amount' => '20.0000', 'currency' => 'ETB']);
        $replay = $claims->claim(...$args, effectPayload: ['currency' => 'ETB', 'amount' => '20.0000']);
        $this->assertTrue($first['created']);
        $this->assertTrue($replay['idempotent_replay']);

        $this->expectException(ConflictHttpException::class);
        $claims->claim(...$args, effectPayload: ['amount' => '21.0000', 'currency' => 'ETB']);
    }


}
