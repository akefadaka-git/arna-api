<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalSourceType;
use MaaleArna\Arna\Core\Domains\Loan\Events\LoanDisbursed;
use MaaleArna\Arna\Core\Domains\Loan\Events\LoanRepaymentRecorded;
use MaaleArna\Arna\Core\Domains\Wallet\Models\PaymentAllocation;
use Throwable;

/**
 * Captures Loan events together with the Wallet identifiers that the Loan
 * domain already carries as its authoritative cross-domain correlation keys.
 *
 * Intake is evidence-only. It never infers a journal from a loan state or
 * activates posting without an approved accounting mapping.
 */
final class LoanFinanceSourceEventAdapter
{
    private const VERSION = '1';

    public function __construct(
        private readonly FinanceSubledgerInboxService $inbox,
        private readonly FinancePersistedSourceValidator $sourceValidator,
    ) {
    }

    public function disbursed(LoanDisbursed $event): void
    {
        $loan = $event->loan;
        try {
            $tenantId = $this->sourceValidator->loanDisbursement($event);
        } catch (Throwable $exception) {
            Log::warning('Finance rejected a Loan disbursement event that failed persisted-source validation.', ['source_event_id' => 'disbursement:' . (string) $event->loanId(), 'exception' => $exception::class]);
            return;
        }

        $this->capture(
            $tenantId,
            'disbursement:' . (string) $event->loanId(),
            'loan.disbursement.recorded',
            [
                'source_record' => ['type' => 'loan', 'id' => (string) $event->loanId()],
                'correlation' => [
                    'loan_id' => $event->loanId(),
                    'borrower_shareholder_id' => $event->borrowerId(),
                    'wallet_id' => $event->walletId(),
                    'wallet_obligation_id' => $event->walletObligationId(),
                ],
                'economic_effect' => [
                    'owner' => 'loan',
                    'kind' => 'principal_obligation',
                    'cash_settlement_owner' => 'wallet',
                    'claim_key' => 'loan-principal-obligation:' . (string) $event->loanId(),
                ],
                'disbursement' => [                    'principal_amount' => (string) $loan->principal_amount,
                    'currency' => $loan->currency === null ? null : strtoupper((string) $loan->currency),
                    'effective_on' => $event->disbursementDate() === null
                        ? null
                        : substr((string) $event->disbursementDate(), 0, 10),
                ],
            ],
        );
    }

    public function repaymentRecorded(LoanRepaymentRecorded $event): void
    {
        $paymentId = $event->paymentId();
        $walletId = $event->walletId();
        try {
            $tenantId = $this->sourceValidator->loanRepayment($event);
        } catch (Throwable $exception) {
            Log::warning('Finance rejected a Loan repayment event that failed persisted-source validation.', ['source_event_id' => 'repayment:' . (string) $paymentId, 'exception' => $exception::class]);
            return;
        }
        $allocations = [];
        $correlationConsistent = (int) $event->payment->getKey() === $paymentId
            && (int) $event->payment->wallet_id === $walletId
            && (int) $event->loan->getKey() === (int) $event->loanId();

        foreach ($event->allocations as $allocation) {
            if (!$allocation instanceof PaymentAllocation) {
                $correlationConsistent = false;
                continue;
            }

            $allocation->loadMissing('obligation');
            $obligation = $allocation->obligation;
            $allocationPaymentId = (int) $allocation->payment_id;
            $allocationWalletId = (int) $allocation->wallet_id;
            if ($allocationPaymentId !== $paymentId || $allocationWalletId !== $walletId
                || $obligation === null
                || (int) $allocation->obligation_id !== (int) $obligation->getKey()
                || (int) $obligation->wallet_id !== $walletId) {
                $correlationConsistent = false;
            }

            $allocations[] = [
                'allocation_id' => (int) $allocation->getKey(),
                'payment_id' => $allocationPaymentId,
                'wallet_obligation_id' => (int) $allocation->obligation_id,
                'amount' => (string) $allocation->amount,
            ];
        }

        $this->capture(
            $tenantId,
            'repayment:' . (string) $paymentId,
            'loan.repayment.recorded',
            [
                'source_record' => ['type' => 'loan_repayment', 'id' => (string) $paymentId],
                'correlation' => [
                    'loan_id' => $event->loanId(),
                    'borrower_shareholder_id' => $event->borrowerId(),
                    'wallet_id' => $walletId,
                    'payment_id' => $paymentId,
                    'correlation_consistent' => $correlationConsistent,
                ],
                'economic_effect' => [
                    'owner' => 'loan',
                    'kind' => 'principal_interest_penalty_allocation',
                    'cash_settlement_owner' => 'wallet',
                    'claim_key' => 'loan-repayment-allocation:' . (string) $event->loanId() . ':' . (string) $paymentId,
                ],
                'repayment' => [                    'amount' => $event->amount(),
                    'payment_amount' => (string) $event->payment->amount,
                    'currency' => strtoupper((string) $event->payment->currency),
                    'received_at' => $event->receivedAt(),
                    'unapplied_amount' => (string) $event->payment->unapplied_amount,
                    'allocations' => $allocations,
                ],
            ],
        );
    }

    private function capture(int $tenantId, string $eventId, string $eventType, array $payload): void
    {
        if ($tenantId < 1) {
            Log::error('Finance could not capture a Loan event without a trusted tenant.', [
                'source_event_id' => $eventId,
                'event_type' => $eventType,
            ]);

            return;
        }

        try {
            $correlation = (array) ($payload['correlation'] ?? []);
            if ($eventType === 'loan.repayment.recorded' && ($correlation['correlation_consistent'] ?? false) !== true) {
                Log::warning('Finance rejected a Loan repayment event with inconsistent Wallet payment/allocation references.', [
                    'tenant_id' => $tenantId,
                    'source_event_id' => $eventId,
                ]);

                return;
            }

            $sourceRecord = (array) ($payload['source_record'] ?? []);
            $detail = (array) ($payload['disbursement'] ?? $payload['repayment'] ?? []);
            $loanId = (string) ($correlation['loan_id'] ?? '');
            $occurredAt = $detail['received_at'] ?? $detail['effective_on'] ?? null;
            $effectiveAt = $detail['effective_at'] ?? $detail['received_at'] ?? $detail['effective_on'] ?? null;
            $currency = $detail['currency'] ?? null;

            $this->inbox->receiveEnvelope(new FinanceSourceEventEnvelope(
                tenantId: $tenantId,
                sourceType: JournalSourceType::LOAN->value,
                sourceAggregateType: 'loan',
                sourceAggregateId: $loanId,
                sourceTransactionId: (string) ($sourceRecord['id'] ?? $eventId),
                sourceEventId: $eventId,
                sourceEventVersion: self::VERSION,
                eventType: $eventType,
                occurredAt: $occurredAt === null ? null : (string) $occurredAt,
                effectiveAt: $effectiveAt === null ? null : (string) $effectiveAt,
                correlationId: $loanId === '' ? null : 'loan:' . $loanId,
                causationId: null,
                reversalOfEventId: null,
                currency: $currency === null ? null : (string) $currency,
                evidenceRefs: [],
                payload: $payload,
                economicEffectKey: isset($payload['economic_effect']['claim_key']) ? (string) $payload['economic_effect']['claim_key'] : null,
            ));
        } catch (Throwable $exception) {
            // Loan has already committed its business transaction. Preserve
            // that fact and surface the failed downstream intake in logs.
            Log::error('Finance Loan source-event capture failed after source commit.', [
                'tenant_id' => $tenantId,
                'source_event_id' => $eventId,
                'event_type' => $eventType,
                'exception' => $exception::class,
            ]);
        }
    }
}
