<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Validation\ValidationException;

/**
 * Immutable, versioned identity envelope for committed subledger events.
 *
 * Tenant identity is supplied by the trusted owning-domain adapter, never
 * accepted from the event payload. The envelope records source transaction
 * identity separately from aggregate and event identity.
 */
final class FinanceSourceEventEnvelope
{
    public const CONTRACT_VERSION = '1.0.0';

    public function __construct(
        public readonly int $tenantId,
        public readonly string $sourceType,
        public readonly string $sourceAggregateType,
        public readonly string $sourceAggregateId,
        public readonly string $sourceTransactionId,
        public readonly string $sourceEventId,
        public readonly string $sourceEventVersion,
        public readonly string $eventType,
        public readonly ?string $occurredAt,
        public readonly ?string $effectiveAt,
        public readonly ?string $correlationId,
        public readonly ?string $causationId,
        public readonly ?string $reversalOfEventId,
        public readonly ?string $currency,
        public readonly array $evidenceRefs,
        public readonly array $payload,
        public readonly ?string $economicEffectKey = null,
    ) {
        $required = [
            'source_type' => $sourceType,
            'source_aggregate_type' => $sourceAggregateType,
            'source_aggregate_id' => $sourceAggregateId,
            'source_transaction_id' => $sourceTransactionId,
            'source_event_id' => $sourceEventId,
            'source_event_version' => $sourceEventVersion,
            'event_type' => $eventType,
        ];

        if ($tenantId < 1) {
            throw ValidationException::withMessages(['tenant_id' => 'A trusted positive tenant identity is required.']);
        }

        foreach ($required as $field => $value) {
            if (trim($value) === '' || mb_strlen($value) > 128) {
                throw ValidationException::withMessages([$field => 'The source event identity field is required and must not exceed 128 characters.']);
            }
        }

        if ($currency !== null && (trim($currency) === '' || mb_strlen($currency) > 3)) {
            throw ValidationException::withMessages(['currency' => 'Currency must be a non-empty ISO-style code of at most three characters.']);
        }

        if ($economicEffectKey !== null && (trim($economicEffectKey) === '' || mb_strlen($economicEffectKey) > 191)) {
            throw ValidationException::withMessages(['economic_effect_key' => 'Economic effect claim keys must be non-empty and at most 191 characters.']);
        }

        if (count($evidenceRefs) > 50) {
            throw ValidationException::withMessages(['evidence_refs' => 'No more than 50 evidence references may be attached to one source event.']);
        }
    }

    /**
     * Metadata is nested and namespaced so domain payload fields cannot
     * overwrite the canonical identity contract.
     */
    public function toInboxPayload(): array
    {
        return [
            '_finance_event' => [
                'contract_version' => self::CONTRACT_VERSION,
                'tenant_id' => $this->tenantId,
                'source_type' => $this->sourceType,
                'source_aggregate_type' => $this->sourceAggregateType,
                'source_aggregate_id' => $this->sourceAggregateId,
                'source_transaction_id' => $this->sourceTransactionId,
                'source_event_id' => $this->sourceEventId,
                'source_event_version' => $this->sourceEventVersion,
                'event_type' => $this->eventType,
                'occurred_at' => $this->occurredAt,
                'effective_at' => $this->effectiveAt,
                'correlation_id' => $this->correlationId,
                'causation_id' => $this->causationId,
                'reversal_of_event_id' => $this->reversalOfEventId,
                'currency' => $this->currency === null ? null : strtoupper($this->currency),
                'evidence_refs' => $this->evidenceRefs,
                'economic_effect_key' => $this->economicEffectKey,
            ],
            'payload' => $this->payload,
        ];
    }
}
