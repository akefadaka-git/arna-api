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
    )
    {
    }

    /**
     * Create a balanced opening-balance draft and immutable provenance in one
     * transaction. Posting remains a separate, explicitly authorized call.
     *
     * @param array<string, mixed> $header
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed> $provenance
     */
    public function createDraft(int $tenantId, int $actorId, array $header, array $lines, array $provenance): JournalEntry
    {
        $type = trim((string) ($provenance['source_record_type'] ?? ''));
        $reference = trim((string) ($provenance['source_reference'] ?? ''));
        $evidence = trim((string) ($provenance['evidence_reference'] ?? ''));
        $digest = strtolower(trim((string) ($provenance['evidence_sha256'] ?? '')));

        $sourceType = JournalSourceType::tryFrom($type);
        if ($sourceType === null || !$sourceType->requiresSourceReference() || strlen($type) > 64 || $reference === '' || strlen($reference) > 128) {
            throw ValidationException::withMessages(['provenance' => 'A source-record type and source reference are required.']);
        }
        if ($evidence === '' || strlen($evidence) > 512 || !preg_match('/^[a-f0-9]{64}$/', $digest)) {
            throw ValidationException::withMessages(['evidence' => 'A supporting-evidence reference and valid SHA-256 digest are required.']);
        }

        return DB::transaction(function () use ($tenantId, $actorId, $header, $lines, $type, $sourceType, $reference, $evidence, $digest): JournalEntry {
            $entity = LegalEntity::query()->where('tenant_id', $tenantId)
                ->whereKey((int) ($header['legal_entity_id'] ?? 0))->lockForUpdate()->firstOrFail();
            $this->sourceResolvers->assertValid($sourceType, $reference, $tenantId, (int) $entity->id);

            $currency = strtoupper((string) ($header['currency'] ?? $entity->base_currency));
            $date = (string) ($header['effective_date'] ?? '');

            if ($currency !== $entity->base_currency) {
                throw ValidationException::withMessages(['currency' => 'Opening-balance currency must match the legal entity base currency.']);
            }

            $existingSource = JournalOpeningBalanceProvenance::query()
                ->where('tenant_id', $tenantId)->where('legal_entity_id', $entity->id)
                ->where('source_record_type', $type)->where('source_reference', $reference)->first();

            $header['journal_type'] = JournalEntryType::ADJUSTING->value;
            $header['currency'] = $currency;
            $draft = $this->journals->createDraft($tenantId, $actorId, $header, $lines);

            if ($existingSource && (int) $existingSource->journal_entry_id !== (int) $draft->id) {
                throw new ConflictHttpException('This opening-balance source record has already been imported.');
            }

            $record = JournalOpeningBalanceProvenance::query()
                ->where('tenant_id', $tenantId)->where('legal_entity_id', $entity->id)
                ->where('journal_entry_id', $draft->id)->first();

            if ($record) {
                $same = $record->source_record_type === $type
                    && $record->source_reference === $reference
                    && $record->effective_date->toDateString() === $date
                    && $record->currency === $currency
                    && (int) $record->created_by === $actorId
                    && $record->evidence_reference === $evidence
                    && hash_equals((string) $record->evidence_sha256, $digest);
                if (!$same) {
                    throw new ConflictHttpException('The opening-balance idempotency key is already bound to different provenance.');
                }
                return $draft->load('lines', 'openingBalanceProvenance');
            }

            if ($draft->status !== JournalEntry::DRAFT) {
                throw new ConflictHttpException('An opening-balance journal must be a draft before provenance can be attached.');
            }

            $draft->journal_type = JournalEntryType::OPENING_BALANCE;
            $draft->save();

            JournalOpeningBalanceProvenance::query()->create([
                'tenant_id' => $tenantId,
                'legal_entity_id' => $entity->id,
                'journal_entry_id' => $draft->id,
                'source_record_type' => $type,
                'source_reference' => $reference,
                'effective_date' => $date,
                'currency' => $currency,
                'created_by' => $actorId,
                'evidence_reference' => $evidence,
                'evidence_sha256' => $digest,
            ]);

            return $draft->load('lines', 'openingBalanceProvenance');
        });
    }
}
