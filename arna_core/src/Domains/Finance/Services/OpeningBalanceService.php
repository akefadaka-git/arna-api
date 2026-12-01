<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use MaaleArna\Arna\Core\Domains\Documents\Services\DocumentEvidenceCaptureLifecycle;
use MaaleArna\Arna\Core\Domains\Documents\Services\ImmutableDocumentBinaryStore;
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
        private readonly DocumentEvidenceCaptureLifecycle $captureLifecycle,
        private readonly ImmutableDocumentBinaryStore $immutableFiles,
    ) {
    }

    /**
     * Create an opening-balance draft and immutable provenance atomically.
     * Posting is deliberately a separate, explicit JournalEntryService call.
     *
     * Evidence input must identify a private File Management file/version.
     * The authoritative bytes, digest and immutable reference are resolved
     * through the Documents capture lifecycle; caller-supplied paths/digests
     * are never trusted.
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
        $fileId = (int) ($provenance['evidence_file_id'] ?? 0);
        $fileVersion = (int) ($provenance['evidence_file_version'] ?? 0);
        $sourceType = JournalSourceType::tryFrom($sourceTypeValue);

        if ($sourceType === null || !$sourceType->requiresSourceReference()
            || $sourceReference === '' || strlen($sourceReference) > 128
            || strlen($sourceTypeValue) > 64) {
            throw ValidationException::withMessages([
                'provenance' => 'A supported external source type and non-empty source reference are required.',
            ]);
        }

        if ($tenantId < 1 || $actorId < 1 || $fileId < 1 || $fileVersion < 1) {
            throw ValidationException::withMessages([
                'evidence' => 'A tenant-owned File Management file ID and version are required as supporting evidence.',
            ]);
        }

        // Validate the tenant-scoped legal entity and source mapping before
        // reserving or writing immutable evidence. The same checks are repeated
        // under the accounting transaction to close the validation/use race.
        $preflightEntity = LegalEntity::query()
            ->where('tenant_id', $tenantId)
            ->whereKey((int) ($header['legal_entity_id'] ?? 0))
            ->where('status', 'active')
            ->first();

        if ($preflightEntity === null) {
            throw ValidationException::withMessages([
                'legal_entity_id' => 'An active legal entity in the trusted tenant is required.',
            ]);
        }

        $this->sourceResolvers->assertValid(
            $sourceType,
            $sourceReference,
            $tenantId,
            (int) $preflightEntity->id,
        );

        // This durable reservation/capture happens before the accounting
        // transaction, matching the Documents workflow's crash-safe boundary.
        // If the accounting transaction rolls back, the CAPTURED intent remains
        // available for retry/reconciliation; it is never silently discarded.
        $preparedCapture = $this->captureLifecycle->prepare(
            $tenantId,
            $fileId,
            $fileVersion,
            $actorId,
        );
        $snapshot = $preparedCapture['snapshot'];

        try {
            return DB::transaction(function () use (
                $tenantId,
                $actorId,
                $header,
                $lines,
                $sourceTypeValue,
                $sourceType,
                $sourceReference,
                $fileId,
                $fileVersion,
                $preparedCapture,
                $snapshot,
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

                $file = DB::table('files')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $fileId)
                    ->where('version', $fileVersion)
                    ->whereNull('deleted_at')
                    ->where('is_public', false)
                    ->lockForUpdate()
                    ->first(['id', 'version']);

                if ($file === null || !$this->immutableFiles->verify(
                    (string) $snapshot['disk'],
                    (string) $snapshot['path'],
                    (string) $snapshot['sha256'],
                    (int) $snapshot['size'],
                )) {
                    throw ValidationException::withMessages([
                        'evidence' => 'The tenant-owned immutable evidence version is unavailable or failed integrity verification.',
                    ]);
                }

                $evidenceVersion = DB::table('document_file_versions')
                    ->where('tenant_id', $tenantId)
                    ->where('file_id', $fileId)
                    ->where('file_version', $fileVersion)
                    ->lockForUpdate()
                    ->first();

                if ($evidenceVersion !== null) {
                    $matches = (string) $evidenceVersion->storage_disk === (string) $snapshot['disk']
                        && (string) $evidenceVersion->storage_path === (string) $snapshot['path']
                        && hash_equals((string) $evidenceVersion->sha256, (string) $snapshot['sha256'])
                        && (int) $evidenceVersion->size === (int) $snapshot['size'];

                    if (!$matches) {
                        throw new ConflictHttpException('The File Management version is already bound to different immutable evidence.');
                    }

                    $evidenceVersionId = (int) $evidenceVersion->id;
                } else {
                    $evidenceVersionId = (int) DB::table('document_file_versions')->insertGetId([
                        'tenant_id' => $tenantId,
                        'file_id' => $fileId,
                        'file_version' => $fileVersion,
                        'storage_disk' => $snapshot['disk'],
                        'storage_path' => $snapshot['path'],
                        'sha256' => $snapshot['sha256'],
                        'size' => $snapshot['size'],
                        'captured_by_user_id' => $actorId,
                        'captured_at' => now(),
                    ]);
                }

                // The immutable evidence row and LINKED transition commit or
                // roll back together, exactly as in DocumentWorkflowAggregateService.
                $this->captureLifecycle->markLinked(
                    (int) $preparedCapture['intent_id'],
                    $tenantId,
                    $evidenceVersionId,
                    $actorId,
                );

                $currency = strtoupper(trim((string) ($header['currency'] ?? $entity->base_currency)));
                if ($currency !== strtoupper((string) $entity->base_currency)) {
                    throw ValidationException::withMessages([
                        'currency' => 'Opening-balance currency must match the legal entity base currency.',
                    ]);
                }

                // A source record is consumed once per tenant, not once per
                // legal entity. A mapping reassignment cannot create a second
                // opening-balance representation in another entity.
                $existingSource = JournalOpeningBalanceProvenance::query()
                    ->where('tenant_id', $tenantId)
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

                $evidenceReference = 'document_file_versions:'.$evidenceVersionId;

                if ($existingSource !== null && (int) $existingSource->journal_entry_id !== (int) $draft->id) {
                    throw new ConflictHttpException('This source record already has opening-balance provenance in this tenant; reassignment cannot be used to import it again.');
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
                        && (int) $record->evidence_version_id === $evidenceVersionId
                        && (int) $record->capture_intent_id === (int) $preparedCapture['intent_id']
                        && hash_equals((string) $record->evidence_sha256, (string) $snapshot['sha256']);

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
                    'evidence_sha256' => (string) $snapshot['sha256'],
                    'evidence_version_id' => $evidenceVersionId,
                    'capture_intent_id' => (int) $preparedCapture['intent_id'],
                ]);

                return $draft->load('lines');
            });
        } catch (QueryException $exception) {
            $message = strtolower($exception->getMessage());
            if (str_contains($message, 'opening_balance_source_unique')
                || (str_contains($message, 'journal_opening_balance_provenance')
                    && str_contains($message, 'source_record_type')
                    && str_contains($message, 'source_reference'))) {
                throw new ConflictHttpException('This source record already has opening-balance provenance in this tenant.', $exception);
            }

            throw $exception;
        }
    }
}
