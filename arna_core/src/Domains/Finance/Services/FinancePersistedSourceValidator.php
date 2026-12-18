<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Domains\Loan\Events\LoanDisbursed;
use MaaleArna\Arna\Core\Domains\Loan\Events\LoanRepaymentRecorded;
use MaaleArna\Arna\Core\Domains\Loan\Models\Loan;
use MaaleArna\Arna\Core\Domains\Loan\Models\LoanProduct;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Obligation;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Payment;
use MaaleArna\Arna\Core\Domains\Wallet\Models\PaymentAllocation;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Wallet;

/**
 * Re-reads committed source facts and derives tenant ownership from persisted rows.
 *
 * Event-carried Eloquent instances are snapshots, not authority. This validator
 * requires each source transaction and every cross-domain parent to exist in
 * the database and match the immutable facts carried by the event.
 */
class FinancePersistedSourceValidator
{
    public function walletPayment(Payment $eventPayment): int
    {
        $payment = Payment::query()->with('wallet')->whereKey($eventPayment->getKey())->first();
        if (!$payment || !$payment->wallet) {
            $this->reject('The persisted Wallet payment or its owning wallet is unavailable.');
        }

        $this->same($payment->wallet_id, $eventPayment->wallet_id, 'wallet_id');
        $this->same($payment->currency, $eventPayment->currency, 'currency');
        $this->same($payment->amount, $eventPayment->amount, 'amount');
        $this->same($payment->reference_type, $eventPayment->reference_type, 'reference_type');
        $this->same($payment->reference_id, $eventPayment->reference_id, 'reference_id');
        $this->same($this->date($payment->received_at), $this->date($eventPayment->received_at), 'received_at');

        $tenantId = (int) $payment->wallet->tenant_id;
        if ($tenantId < 1
            || strtoupper((string) $payment->wallet->currency) !== strtoupper((string) $payment->currency)
            || !Shareholder::query()->whereKey($payment->wallet->shareholder_id)->where('tenant_id', $tenantId)->exists()) {
            $this->reject('The persisted Wallet payment has no trusted tenant owner or violates wallet currency.');
        }
        $this->assertLoanReference($payment->reference_type, $payment->reference_id, $tenantId);

        return $tenantId;
    }

    public function walletObligation(Obligation $eventObligation): int
    {
        $obligation = Obligation::query()->with('wallet')->whereKey($eventObligation->getKey())->first();
        if (!$obligation || !$obligation->wallet) {
            $this->reject('The persisted Wallet obligation or its owning wallet is unavailable.');
        }

        $this->same($obligation->wallet_id, $eventObligation->wallet_id, 'wallet_id');
        $this->same($obligation->getRawOriginal('component'), $eventObligation->getRawOriginal('component'), 'component');
        $this->same($obligation->currency, $eventObligation->currency, 'currency');
        $this->same($obligation->original_amount, $eventObligation->original_amount, 'original_amount');
        $this->same($obligation->reference_type, $eventObligation->reference_type, 'reference_type');
        $this->same($obligation->reference_id, $eventObligation->reference_id, 'reference_id');
        $this->same($this->date($obligation->occurred_at), $this->date($eventObligation->occurred_at), 'occurred_at');

        $tenantId = (int) $obligation->wallet->tenant_id;
        if ($tenantId < 1
            || strtoupper((string) $obligation->wallet->currency) !== strtoupper((string) $obligation->currency)
            || !Shareholder::query()->whereKey($obligation->wallet->shareholder_id)->where('tenant_id', $tenantId)->exists()) {
            $this->reject('The persisted Wallet obligation has no trusted tenant owner or violates wallet currency.');
        }
        $this->assertLoanReference($obligation->reference_type, $obligation->reference_id, $tenantId);

        return $tenantId;
    }

    public function walletAllocation(PaymentAllocation $eventAllocation): int
    {
        $allocation = PaymentAllocation::query()
            ->with(['wallet', 'payment.wallet', 'obligation.wallet'])
            ->whereKey($eventAllocation->getKey())
            ->first();

        if (!$allocation || !$allocation->wallet || !$allocation->payment
            || !$allocation->payment->wallet || !$allocation->obligation || !$allocation->obligation->wallet) {
            $this->reject('The persisted Wallet allocation and all owning records must exist.');
        }

        foreach (['wallet_id', 'payment_id', 'obligation_id', 'amount'] as $field) {
            $this->same($allocation->{$field}, $eventAllocation->{$field}, $field);
        }
        $this->same($this->date($allocation->allocated_at), $this->date($eventAllocation->allocated_at), 'allocated_at');

        $tenantId = (int) $allocation->wallet->tenant_id;
        if ($tenantId < 1
            || (int) $allocation->payment->wallet->tenant_id !== $tenantId
            || (int) $allocation->obligation->wallet->tenant_id !== $tenantId
            || !Shareholder::query()->whereKey($allocation->wallet->shareholder_id)->where('tenant_id', $tenantId)->exists()
            || (int) $allocation->payment->wallet_id !== (int) $allocation->wallet_id
            || (int) $allocation->obligation->wallet_id !== (int) $allocation->wallet_id
            || strtoupper((string) $allocation->wallet->currency) !== strtoupper((string) $allocation->payment->currency)
            || strtoupper((string) $allocation->wallet->currency) !== strtoupper((string) $allocation->obligation->currency)) {
            $this->reject('Wallet allocation, payment, obligation, currency, or tenant ownership is inconsistent.');
        }

        $paymentLoanId = $this->loanReferenceId($allocation->payment->reference_type, $allocation->payment->reference_id);
        $obligationLoanId = $this->loanReferenceId($allocation->obligation->reference_type, $allocation->obligation->reference_id);
        if ($paymentLoanId !== null || $obligationLoanId !== null) {
            if ($paymentLoanId === null || $obligationLoanId === null || $paymentLoanId !== $obligationLoanId) {
                $this->reject('Wallet allocation links inconsistent Loan source records.');
            }
            $this->assertLoanReference('Loan', $paymentLoanId, $tenantId);
        }

        return $tenantId;
    }

    public function loanDisbursement(LoanDisbursed $event): int
    {
        $loan = Loan::query()->whereKey($event->loanId())->first();
        if (!$loan) {
            $this->reject('The persisted Loan aggregate is unavailable.');
        }
        $this->same($loan->tenant_id, $event->tenantId(), 'tenant_id');
        $this->same($loan->principal_amount, $event->loan->principal_amount, 'principal_amount');
        $this->same($loan->currency, $event->loan->currency, 'currency');
        $this->same($loan->borrower_shareholder_id, $event->loan->borrower_shareholder_id, 'borrower_shareholder_id');
        $this->same($this->date($loan->disbursement_date), $this->date($event->loan->disbursement_date), 'disbursement_date');

        $wallet = Wallet::query()->whereKey($event->walletId())->first();
        $obligation = Obligation::query()->whereKey($event->walletObligationId())->first();
        $tenantId = (int) $loan->tenant_id;
        if (!Shareholder::query()->whereKey($loan->borrower_shareholder_id)->where('tenant_id', $tenantId)->exists()
            || !LoanProduct::query()->whereKey($loan->loan_product_id)->where('tenant_id', $tenantId)->exists()
            || !$wallet || !$obligation
            || (int) $wallet->tenant_id !== $tenantId
            || (int) $wallet->shareholder_id !== (int) $loan->borrower_shareholder_id
            || (int) $obligation->wallet_id !== (int) $wallet->getKey()
            || !$this->isLoanReference($obligation->reference_type)
            || (string) $obligation->reference_id !== (string) $loan->getKey()
            || strtoupper((string) $wallet->currency) !== strtoupper((string) $loan->currency)
            || strtoupper((string) $obligation->currency) !== strtoupper((string) $loan->currency)
            || bccomp((string) $obligation->original_amount, (string) $loan->principal_amount, 4) !== 0
            || strtolower((string) $obligation->getRawOriginal('component')) !== 'principal') {
            $this->reject('Loan disbursement does not match its persisted tenant-owned Wallet principal obligation.');
        }

        return $tenantId;
    }

    public function loanRepayment(LoanRepaymentRecorded $event): int
    {
        $loan = Loan::query()->whereKey($event->loanId())->first();
        $payment = Payment::query()->with('wallet')->whereKey($event->paymentId())->first();
        $tenantId = $loan ? (int) $loan->tenant_id : 0;

        if (!$loan || !$payment || !$payment->wallet || $tenantId < 1
            || !Shareholder::query()->whereKey($loan->borrower_shareholder_id)->where('tenant_id', $tenantId)->exists()
            || !LoanProduct::query()->whereKey($loan->loan_product_id)->where('tenant_id', $tenantId)->exists()
            || (int) $event->tenantId() !== $tenantId
            || (int) $payment->wallet->tenant_id !== $tenantId
            || (int) $payment->wallet->shareholder_id !== (int) $loan->borrower_shareholder_id
            || strtoupper((string) $payment->wallet->currency) !== strtoupper((string) $loan->currency)
            || (int) $payment->wallet_id !== (int) $event->walletId()
            || strtoupper((string) $payment->currency) !== strtoupper((string) $loan->currency)
            || !$this->isLoanReference($payment->reference_type)
            || (string) $payment->reference_id !== (string) $loan->getKey()) {
            $this->reject('Loan repayment payment is missing or crosses tenant, wallet, currency, or Loan identity boundaries.');
        }

        $this->same($loan->tenant_id, $event->loan->tenant_id, 'loan.tenant_id');
        $this->same($loan->principal_amount, $event->loan->principal_amount, 'loan.principal_amount');
        $this->same($loan->currency, $event->loan->currency, 'loan.currency');
        $this->same($loan->borrower_shareholder_id, $event->loan->borrower_shareholder_id, 'loan.borrower_shareholder_id');
        $this->same($payment->wallet_id, $event->payment->wallet_id, 'payment.wallet_id');
        $this->same($payment->currency, $event->payment->currency, 'payment.currency');
        $this->same($payment->amount, $event->payment->amount, 'payment.amount');
        $this->same($payment->reference_type, $event->payment->reference_type, 'payment.reference_type');
        $this->same($payment->reference_id, $event->payment->reference_id, 'payment.reference_id');
        $this->same($payment->unapplied_amount, $event->payment->unapplied_amount, 'payment.unapplied_amount');
        $this->same($this->date($payment->received_at), $this->date($event->payment->received_at), 'payment.received_at');
        $this->same($payment->amount, $event->amount(), 'repayment.amount');
        $this->same($payment->received_at?->toIso8601String(), $event->receivedAt(), 'repayment.received_at');
        $total = '0.0000';
        foreach ($event->allocations as $eventAllocation) {
            if (!$eventAllocation instanceof PaymentAllocation) {
                $this->reject('Loan repayment contains an invalid allocation reference.');
            }
            $allocation = PaymentAllocation::query()
                ->with(['wallet', 'payment', 'obligation.wallet'])
                ->whereKey($eventAllocation->getKey())
                ->first();

            if (!$allocation || !$allocation->wallet || !$allocation->payment || !$allocation->obligation
                || !$allocation->obligation->wallet
                || (int) $allocation->payment_id !== (int) $payment->getKey()
                || (int) $allocation->wallet_id !== (int) $payment->wallet_id
                || (int) $allocation->obligation->wallet_id !== (int) $payment->wallet_id
                || (int) $allocation->wallet->tenant_id !== $tenantId
                || (int) $allocation->obligation->wallet->tenant_id !== $tenantId
                || !$this->isLoanReference($allocation->obligation->reference_type)
                || (string) $allocation->obligation->reference_id !== (string) $loan->getKey()) {
                $this->reject('Loan repayment allocation is not backed by a persisted same-tenant Loan obligation.');
            }

            foreach (['wallet_id', 'payment_id', 'obligation_id', 'amount'] as $field) {
                $this->same($allocation->{$field}, $eventAllocation->{$field}, 'allocation.' . $field);
            }
            $this->same($this->date($allocation->allocated_at), $this->date($eventAllocation->allocated_at), 'allocation.allocated_at');
            if (strtoupper((string) $allocation->wallet->currency) !== strtoupper((string) $loan->currency)
                || strtoupper((string) $allocation->obligation->currency) !== strtoupper((string) $loan->currency)) {
                $this->reject('Loan repayment allocation currency differs from the persisted Loan currency.');
            }
            $total = bcadd($total, (string) $allocation->amount, 4);
        }

        if (bccomp($total, (string) $event->amount(), 4) !== 0) {
            $this->reject('Persisted Loan repayment allocations do not equal the committed repayment amount.');
        }

        return $tenantId;
    }

    private function assertLoanReference(?string $type, ?string $id, int $tenantId): void
    {
        if (!$this->isLoanReference($type)) {
            return;
        }
        if ($id === null || !Loan::query()->whereKey($id)->where('tenant_id', $tenantId)->exists()) {
            $this->reject('A Wallet record references a missing or cross-tenant Loan.');
        }
    }

    private function loanReferenceId(?string $type, ?string $id): ?string
    {
        return $this->isLoanReference($type) && $id !== null ? (string) $id : null;
    }

    private function isLoanReference(?string $type): bool
    {
        return in_array(strtolower(class_basename((string) $type)), ['loan', 'loanrepayment'], true);
    }

    private function same(mixed $persisted, mixed $event, string $field): void
    {
        if ((string) $persisted !== (string) $event) {
            $this->reject('The event snapshot differs from persisted source field: ' . $field . '.');
        }
    }

    private function date(mixed $value): ?string
    {
        return $value === null ? null : $value->format('Y-m-d H:i:s');
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['source_event' => $message]);
    }
}
