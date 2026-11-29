<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalEntryType;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalSourceType;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalEntry;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalOpeningBalanceProvenance;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;

final class OpeningBalanceService
{
    public function __construct(
        private readonly JournalEntryService $journals,
        private readonly JournalSourceReferenceResolverRegistry $sourceResolvers,
    ) {
    }

    /**
     * Create an opening-balance draft and immutable provenance atomically.
     * Posting is deliberately a separate, explicit JournalEntryService call.
     *
     * @param array<string, mixed> $header
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed> $provenance
     */
    public function createDraft(
        int $tenantId,
        int $actorId,
        array $header,
        array $lines,
        array $provenance,
    ): JournalEntry {
        $sourceTypeValue = trim((string) ($provenance['source_record_type'] ?? ''));
        $sourceReference = trim((string) ($provenance['source_reference'] ?? ''));
        $evidenceReference = trim((string) ($provenance['evidence_reference'] ?? ''));
        $evidenceDigest = strtolower(trim((string) ($provenance['evidence_sha256'] ?? '')));
        $sourceType = JournalSourceType::tryFrom($sourceTypeValue);

        if ($sourceType === null || !$sourceType->requiresSourceReference()
            || $sourceReference === '' || strlen($sourceReference) > 128
            || strlen($sourceTypeValue) > 64) {
            throw ValidationException::withMessages([
                'provenance' => 'A supported external source type and non-empty source reference are required.',
            ]);
        }

        if ($evidenceReference === '' || strlen($evidenceReference) > 512
            || !preg_match('/^[a-f0-9]{64}$/', $evidenceDigest)) {
            throw ValidationException::withMessages([
                'evidence' => 'A supporting evidence reference and valid SHA-256 digest are required.',
            ]);
        }

        return DB::transaction(function () use (
            $tenantId,
            $actorId,
            $header,
            $lines,
            $sourceTypeValue,
            $sourceType,
            $sourceReference,
            $evidenceReference,
            $evidenceDigest
        ): JournalEntry {
            $entity = LegalEntity::query()
                ->where('tenant_id', $tenantId)
                ->whereKey((int) ($header['legal_entity_id'] ?? 0))
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if (!$entity) {
                throw ValidationException::withMessages([
                    'legal_entity_id' => 'An active legal entity in the trusted tenant is required.',
                ]);
            }

            $this->sourceResolvers->assertValid(
                $sourceType,
                $sourceReference,
                $tenantId,
                (int) $entity->id,
            );

            $currency = strtoupper(trim((string) ($header['currency'] ?? $entity->base_currency)));
            if ($currency !== strtoupper((string) $entity->base_currency)) {
                throw ValidationException::withMessages([
                    'currency' => 'Opening-balance currency must match the legal entity base currency.',
                ]);
            }

            $existingSource = JournalOpeningBalanceProvenance::query()
                ->where('tenant_id', $tenantId)
                ->where('legal_entity_id', $entity->id)
                ->where('source_record_type', $sourceTypeValue)
                ->where('source_reference', $sourceReference)
                ->lockForUpdate()
                ->first();

            $header['journal_type'] = JournalEntryType::OPENING_BALANCE->value;
            $header['source_type'] = $sourceTypeValue;
            $header['source_id'] = $sourceReference;
            $header['currency'] = $currency;

            $draft = $this->journals->createOpeningBalanceDraft(
                $tenantId,
                $actorId,
                $header,
                $lines,
            );

            if ($existingSource !== null && (int) $existingSource->journal_entry_id !== (int) $draft->id) {
                throw new ConflictHttpException('This source record has already been imported for opening balances.');
            }

            $record = JournalOpeningBalanceProvenance::query()
                ->where('tenant_id', $tenantId)
                ->where('legal_entity_id', $entity->id)
                ->where('journal_entry_id', $draft->id)
                ->lockForUpdate()
                ->first();

            if ($record !== null) {
                $same = $record->source_record_type === $sourceTypeValue
                    && $record->source_reference === $sourceReference
                    && $record->effective_date->toDateString() === (string) ($header['effective_date'] ?? '')
                    && $record->currency === $currency
                    && (int) $record->created_by === $actorId
                    && $record->evidence_reference === $evidenceReference
                    && hash_equals((string) $record->evidence_sha256, $evidenceDigest);

                if (!$same) {
                    throw new ConflictHttpException('The idempotency key is already bound to different opening-balance provenance.');
                }

                return $draft->load('lines');
            }

            if ($draft->status !== JournalEntry::DRAFT
                || $draft->journal_type !== JournalEntryType::OPENING_BALANCE) {
                throw new ConflictHttpException('Opening-balance provenance can only be attached to its matching draft journal.');
            }

            JournalOpeningBalanceProvenance::query()->create([
                'tenant_id' => $tenantId,
                'legal_entity_id' => (int) $entity->id,
                'journal_entry_id' => (int) $draft->id,
                'source_record_type' => $sourceTypeValue,
                'source_reference' => $sourceReference,
                'effective_date' => (string) ($header['effective_date'] ?? ''),
                'currency' => $currency,
                'created_by' => $actorId,
                'evidence_reference' => $evidenceReference,
                'evidence_sha256' => $evidenceDigest,
            ]);

            return $draft->load('lines');
        });
    }
}
