<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalSourceType;
use MaaleArna\Arna\Core\Domains\Wallet\Events\ObligationRecorded;
use MaaleArna\Arna\Core\Domains\Wallet\Events\PaymentAllocated;
use MaaleArna\Arna\Core\Domains\Wallet\Events\PaymentReceived;
use Throwable;

/**
 * Captures committed Wallet facts in the Finance inbox.
 *
 * Intake deliberately does not create journals. Every event remains
 * quarantined until the relevant source-to-account mapping and accounting
 * treatment have been explicitly approved and registered.
 */
final class WalletFinanceSourceEventAdapter
{
    private const VERSION = '1';

    public function __construct(
        private readonly FinanceSubledgerInboxService $inbox,
        private readonly FinancePersistedSourceValidator $sourceValidator,
    ) {
    }

    public function paymentReceived(PaymentReceived $event): void
    {
        $payment = $event->payment;
        try {
            $tenantId = $this->sourceValidator->walletPayment($payment);
        } catch (Throwable $exception) {
            Log::warning('Finance rejected a Wallet payment event that failed persisted-source validation.', ['source_event_id' => 'payment:' . (string) $payment->getKey(), 'exception' => $exception::class]);
            return;
        }
        $this->capture(
            $tenantId,
            'payment:' . (string) $payment->getKey(),
            'wallet.payment.received',
            [
                'source_record' => ['type' => 'wallet_payment', 'id' => (string) $payment->getKey()],
                'correlation' => [
                    'wallet_id' => (int) $payment->wallet_id,
                    'payment_id' => (int) $payment->getKey(),
                    'wallet_reference_type' => $payment->reference_type,
                    'wallet_reference_id' => $payment->reference_id,
                ],
                'economic_effect' => [
                    'owner' => 'wallet',
                    'kind' => 'cash_settlement',
                    'claim_key' => 'wallet-cash-settlement:' . (string) $payment->getKey(),
                ],
                'payment' => [                    'currency' => strtoupper((string) $payment->currency),
                    'amount' => (string) $payment->amount,
                    'received_at' => $payment->received_at?->toIso8601String(),
                ],
            ],
        );
    }

    public function obligationRecorded(ObligationRecorded $event): void
    {
        $obligation = $event->obligation;
        try {
            $tenantId = $this->sourceValidator->walletObligation($obligation);
        } catch (Throwable $exception) {
            Log::warning('Finance rejected a Wallet obligation event that failed persisted-source validation.', ['source_event_id' => 'obligation:' . (string) $obligation->getKey(), 'exception' => $exception::class]);
            return;
        }
        $this->capture(
            $tenantId,
            'obligation:' . (string) $obligation->getKey(),
            'wallet.obligation.recorded',
            [
                'source_record' => ['type' => 'wallet_obligation', 'id' => (string) $obligation->getKey()],
                'correlation' => [
                    'wallet_id' => (int) $obligation->wallet_id,
                    'wallet_obligation_id' => (int) $obligation->getKey(),
                    'wallet_reference_type' => $obligation->reference_type,
                    'wallet_reference_id' => $obligation->reference_id,
                ],
                'economic_effect' => ['owner' => 'wallet', 'kind' => 'obligation_record'],
                'obligation' => [                    'component' => (string) ($obligation->getAttributes()['component'] ?? ''),
                    'currency' => strtoupper((string) $obligation->currency),
                    'original_amount' => (string) $obligation->original_amount,
                    'occurred_at' => $obligation->occurred_at?->toIso8601String(),
                    'due_at' => $obligation->due_at?->toIso8601String(),
                ],
            ],
        );
    }

    public function paymentAllocated(PaymentAllocated $event): void
    {
        $allocation = $event->allocation;
        try {
            $tenantId = $this->sourceValidator->walletAllocation($allocation);
        } catch (Throwable $exception) {
            Log::warning('Finance rejected a Wallet allocation event that failed persisted-source validation.', ['source_event_id' => 'allocation:' . (string) $allocation->getKey(), 'exception' => $exception::class]);
            return;
        }
        $allocation->loadMissing(['wallet', 'payment', 'obligation']);
        $wallet = $allocation->wallet;
        $payment = $allocation->payment;
        $obligation = $allocation->obligation;
        $correlationConsistent = $wallet !== null && $payment !== null && $obligation !== null
            && (int) $allocation->payment_id === (int) $payment->getKey()
            && (int) $allocation->obligation_id === (int) $obligation->getKey()
            && (int) $allocation->wallet_id === (int) $wallet->getKey()
            && (int) $payment->wallet_id === (int) $wallet->getKey()
            && (int) $obligation->wallet_id === (int) $wallet->getKey();
        if (!$correlationConsistent) {
            Log::warning('Finance rejected a Wallet allocation with inconsistent payment, obligation or wallet identities.', [
                'source_event_id' => 'allocation:' . (string) $allocation->getKey(),
            ]);

            return;
        }

        $this->capture(
            $tenantId,
            'allocation:' . (string) $allocation->getKey(),
            'wallet.payment.allocated',
            [
                'source_record' => ['type' => 'wallet_payment_allocation', 'id' => (string) $allocation->getKey()],
                'correlation' => [
                    'wallet_id' => (int) $allocation->wallet_id,
                    'payment_id' => (int) $allocation->payment_id,
                    'wallet_obligation_id' => (int) $allocation->obligation_id,
                    'wallet_reference_type' => $payment?->reference_type,
                    'wallet_reference_id' => $payment?->reference_id,
                ],
                'economic_effect' => ['owner' => 'wallet', 'kind' => 'non_cash_settlement_allocation'],
                'allocation' => [                    'amount' => (string) $allocation->amount,
                    'currency' => $payment === null ? null : strtoupper((string) $payment->currency),
                    'allocated_at' => $allocation->allocated_at?->toIso8601String(),
                ],
            ],
        );
    }

    private function capture(int $tenantId, string $eventId, string $eventType, array $payload): void
    {
        if ($tenantId < 1) {
            Log::error('Finance could not capture a Wallet event without a trusted tenant relation.', [
                'source_event_id' => $eventId,
                'event_type' => $eventType,
            ]);

            return;
        }

        try {
            $sourceRecord = (array) ($payload['source_record'] ?? []);
            $correlation = (array) ($payload['correlation'] ?? []);
            $walletId = (string) ($correlation['wallet_id'] ?? '');
            $referenceType = strtolower(class_basename((string) ($correlation['wallet_reference_type'] ?? '')));
            $referenceId = (string) ($correlation['wallet_reference_id'] ?? '');
            $loanId = $referenceType === 'loan' && $referenceId !== '' ? $referenceId : null;
            $detail = (array) ($payload['payment'] ?? $payload['obligation'] ?? $payload['allocation'] ?? []);
            $occurredAt = $detail['received_at'] ?? $detail['occurred_at'] ?? $detail['allocated_at'] ?? null;
            $effectiveAt = $detail['effective_at'] ?? $detail['occurred_at'] ?? $detail['received_at'] ?? $detail['allocated_at'] ?? null;
            $currency = $detail['currency'] ?? null;

            $this->inbox->receiveEnvelope(new FinanceSourceEventEnvelope(
                tenantId: $tenantId,
                sourceType: JournalSourceType::WALLET->value,
                sourceAggregateType: 'wallet',
                sourceAggregateId: $walletId,
                sourceTransactionId: (string) ($sourceRecord['id'] ?? $eventId),
                sourceEventId: $eventId,
                sourceEventVersion: self::VERSION,
                eventType: $eventType,
                occurredAt: $occurredAt === null ? null : (string) $occurredAt,
                effectiveAt: $effectiveAt === null ? null : (string) $effectiveAt,
                correlationId: $loanId === null ? null : 'loan:' . $loanId,
                causationId: null,
                reversalOfEventId: null,
                currency: $currency === null ? null : (string) $currency,
                evidenceRefs: [],
                payload: $payload,
                economicEffectKey: isset($payload['economic_effect']['claim_key']) ? (string) $payload['economic_effect']['claim_key'] : null,
            ));
        } catch (Throwable $exception) {
            // Wallet has already committed its business transaction. Do not
            // turn a downstream Finance intake failure into a false rollback.
            Log::error('Finance Wallet source-event capture failed after source commit.', [
                'tenant_id' => $tenantId,
                'source_event_id' => $eventId,
                'event_type' => $eventType,
                'exception' => $exception::class,
            ]);
        }
    }
}
