<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalEntryType;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalSourceType;
use MaaleArna\Arna\Core\Domains\Finance\Events\JournalDraftCreated;
use MaaleArna\Arna\Core\Domains\Finance\Events\JournalPosted;
use MaaleArna\Arna\Core\Domains\Finance\Events\JournalCancelled;
use MaaleArna\Arna\Core\Domains\Finance\Events\JournalReversed;
use MaaleArna\Arna\Core\Domains\Finance\Models\AccountingPeriod;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalEntry;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalOpeningBalanceProvenance;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalLine;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalLineDimension;
use MaaleArna\Arna\Core\Domains\Finance\Models\FinanceDimension;
use MaaleArna\Arna\Core\Domains\Finance\Models\FinanceDimensionValue;
use MaaleArna\Arna\Core\Domains\Finance\Models\LedgerAccount;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalSourceReferenceResolverRegistry;

final class JournalEntryService
{
    public function __construct(
        private readonly JournalSourceReferenceResolverRegistry $sourceReferenceResolvers,
    ) {
    }

    /**
     * Create an immutable-identity draft with entity-scoped, validated lines.
     * Ordinary callers may create standard or adjusting journals only.
     * Amounts remain decimal strings and are never converted to PHP floats.
     *
     * @param array<string, mixed> $header
     * @param list<array<string, mixed>> $lines
     */
    public function createDraft(int $tenantId, int $actorId, array $header, array $lines): JournalEntry
    {
        return $this->createDraftInternal($tenantId, $actorId, $header, $lines, false);
    }

    /**
     * Dedicated system-service path for opening balances. Ordinary callers
     * continue to use createDraft(), which rejects OPENING_BALANCE.
     *
     * @param array<string, mixed> $header
     * @param list<array<string, mixed>> $lines
     */
    public function createOpeningBalanceDraft(int $tenantId, int $actorId, array $header, array $lines): JournalEntry
    {
        $header['journal_type'] = JournalEntryType::OPENING_BALANCE->value;

        return $this->createDraftInternal($tenantId, $actorId, $header, $lines, true);
    }

    /**
     * @param array<string, mixed> $header
     * @param list<array<string, mixed>> $lines
     */
    private function createDraftInternal(
        int $tenantId,
        int $actorId,
        array $header,
        array $lines,
        bool $allowOpeningBalance,
        bool $allowHistoricalDimensionValues = false,
    ): JournalEntry
    {
        $typeValue = (string) ($header['journal_type'] ?? JournalEntryType::STANDARD->value);
        $journalType = JournalEntryType::tryFrom($typeValue);

        if ($journalType === null || (!$journalType->isOrdinaryManualEntryAllowed() && !($allowOpeningBalance && $journalType === JournalEntryType::OPENING_BALANCE))) {
            throw ValidationException::withMessages([
                'journal_type' => 'Only standard or adjusting journals may be created through the ordinary draft workflow.',
            ]);
        }

        // Normalize effective enum values before hashing so semantically identical
        // requests produce the same idempotency fingerprint.
        $header['journal_type'] = $journalType->value;

        $sourceValue = trim((string) ($header['source_type'] ?? JournalSourceType::MANUAL->value));
        $sourceType = JournalSourceType::tryFrom($sourceValue);
        if ($sourceType === null) {
            throw ValidationException::withMessages([
                'source_type' => 'Source type must be a supported Finance provenance value.',
            ]);
        }
        $sourceId = trim((string) ($header['source_id'] ?? ''));
        if ($sourceType->requiresSourceReference() && $sourceId === '') {
            throw ValidationException::withMessages([
                'source_id' => 'This source type requires an originating business reference.',
            ]);
        }
        $header['source_type'] = $sourceType->value;
        $header['source_id'] = $sourceId === '' ? null : $sourceId;

        try {
            return DB::transaction(function () use ($tenantId, $actorId, $header, $lines, $journalType, $sourceType, $allowHistoricalDimensionValues): JournalEntry {
                if (count($lines) < 2) {
                    throw ValidationException::withMessages(['lines' => 'A journal must contain at least two lines.']);
                }

                $entity = LegalEntity::query()->where('tenant_id', $tenantId)
                    ->whereKey((int) ($header['legal_entity_id'] ?? 0))
                    ->where('status', 'active')->lockForUpdate()->first();

                if (!$entity) {
                    throw (new ModelNotFoundException())->setModel(LegalEntity::class);
                }

                // Validate source provenance against the resolved tenant and
                // legal entity before accepting or returning an idempotent draft.
                $this->sourceReferenceResolvers->assertValid(
                    $sourceType,
                    isset($header['source_id']) ? (string) $header['source_id'] : null,
                    $tenantId,
                    (int) $entity->id,
                );

                if ($allowHistoricalDimensionValues && $sourceType !== JournalSourceType::SYSTEM) {
                    throw ValidationException::withMessages([
                        'dimensions' => 'Historical dimension references are reserved for system-generated journal reversals.',
                    ]);
                }

                $date = (string) ($header['effective_date'] ?? '');
                $currency = strtoupper((string) ($header['currency'] ?? $entity->base_currency));
                if ($currency !== $entity->base_currency) {
                    throw ValidationException::withMessages(['currency' => 'Foreign-currency journals are disabled until the approved FX contract is implemented.']);
                }

                $key = trim((string) ($header['idempotency_key'] ?? ''));
                if ($key === '' || strlen($key) > 128) {
                    throw ValidationException::withMessages(['idempotency_key' => 'A non-empty idempotency key of at most 128 characters is required.']);
                }

                $requestHash = hash('sha256', json_encode($this->canonicalize(['header' => $header, 'lines' => $lines]), JSON_THROW_ON_ERROR));
                $existing = JournalEntry::query()->where('tenant_id', $tenantId)
                    ->where('legal_entity_id', $entity->id)->where('idempotency_key', $key)->first();
                if ($existing) {
                    if (hash_equals((string) $existing->request_hash, $requestHash)) {
                        return $this->loadLinesWithDimensions($existing);
                    }
                    throw new ConflictHttpException('Idempotency key was already used for a different journal payload.');
                }

                $period = AccountingPeriod::query()->where('tenant_id', $tenantId)
                    ->where('legal_entity_id', $entity->id)
                    ->whereDate('starts_on', '<=', $date)->whereDate('ends_on', '>=', $date)
                    ->lockForUpdate()->first();

                if (!$period || $period->status !== AccountingPeriod::OPEN) {
                    throw ValidationException::withMessages(['effective_date' => 'The effective date must belong to an open accounting period.']);
                }

                $entry = JournalEntry::query()->create([
                    'tenant_id' => $tenantId,
                    'legal_entity_id' => $entity->id,
                    'accounting_period_id' => $period->id,
                    'journal_number' => trim((string) ($header['journal_number'] ?? '')),
                    'journal_type' => $journalType,
                    'effective_date' => $date,
                    'status' => JournalEntry::DRAFT,
                    'currency' => $currency,
                    'description' => trim((string) ($header['description'] ?? '')),
                    'source_type' => $header['source_type'] ?? null,
                    'source_id' => isset($header['source_id']) ? (string) $header['source_id'] : null,
                    'idempotency_key' => $key,
                    'request_hash' => $requestHash,
                    'created_by' => $actorId,
                    'reversal_of_id' => null,
                ]);

                foreach (array_values($lines) as $index => $line) {
                    $accountId = (int) ($line['account_id'] ?? 0);
                    $account = LedgerAccount::query()->where('tenant_id', $tenantId)
                        ->where('legal_entity_id', $entity->id)->whereKey($accountId)
                        ->where('status', 'active')->where('is_posting_allowed', true)->first();

                    if (!$account) {
                        throw ValidationException::withMessages(["lines.{$index}.account_id" => 'Account is unavailable for posting in this legal entity.']);
                    }

                    $debit = $this->money((string) ($line['debit_amount'] ?? '0'), "lines.{$index}.debit_amount");
                    $credit = $this->money((string) ($line['credit_amount'] ?? '0'), "lines.{$index}.credit_amount");
                    $hasDebit = $this->isPositive($debit);
                    $hasCredit = $this->isPositive($credit);

                    if ($hasDebit === $hasCredit) {
                        throw ValidationException::withMessages(["lines.{$index}" => 'Each journal line must have exactly one positive debit or credit amount.']);
                    }

                    JournalLine::query()->create([
                        'tenant_id' => $tenantId,
                        'legal_entity_id' => $entity->id,
                        'journal_entry_id' => $entry->id,
                        'account_id' => $account->id,
                        'line_number' => $index + 1,
                        'description' => isset($line['description']) ? trim((string) $line['description']) : null,
                        'debit_amount' => $debit,
                        'credit_amount' => $credit,
                    ]);

                    $assignments = $line['dimensions'] ?? [];
                    if (! is_array($assignments)) {
                        throw ValidationException::withMessages(["lines.{$index}.dimensions" => 'Dimension assignments must be an array.']);
                    }

                    $seenDimensionIds = [];
                    foreach ($assignments as $assignmentIndex => $assignment) {
                        $dimensionId = (int) ($assignment['dimension_id'] ?? 0);
                        $valueId = (int) ($assignment['dimension_value_id'] ?? 0);
                        if ($dimensionId < 1 || $valueId < 1 || isset($seenDimensionIds[$dimensionId])) {
                            throw ValidationException::withMessages(["lines.{$index}.dimensions.{$assignmentIndex}" => 'Each dimension may be assigned once per journal line and must include a valid value.']);
                        }
                        $seenDimensionIds[$dimensionId] = true;

                        $dimensionQuery = FinanceDimension::query()
                            ->where('tenant_id', $tenantId)
                            ->where('legal_entity_id', $entity->id);
                        if (! $allowHistoricalDimensionValues) {
                            $dimensionQuery->where('status', 'active');
                        }
                        $dimension = $dimensionQuery->find($dimensionId);

                        $valueQuery = FinanceDimensionValue::query()
                            ->where('tenant_id', $tenantId)
                            ->where('legal_entity_id', $entity->id)
                            ->where('dimension_id', $dimensionId)
                            ->whereKey($valueId);
                        if (! $allowHistoricalDimensionValues) {
                            $valueQuery->where('status', 'active')
                                ->where(function ($query) use ($date): void {
                                    $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', $date);
                                })
                                ->where(function ($query) use ($date): void {
                                    $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date);
                                });
                        }
                        $value = $valueQuery->first();

                        if ($dimension === null || $value === null) {
                            throw ValidationException::withMessages(["lines.{$index}.dimensions.{$assignmentIndex}" => 'The dimension and value must belong to this tenant and legal entity and satisfy the applicable status and effective-date policy.']);
                        }

                        JournalLineDimension::query()->create([
                            'tenant_id' => $tenantId,
                            'legal_entity_id' => $entity->id,
                            'journal_entry_id' => $entry->id,
                            'line_number' => $index + 1,
                            'dimension_id' => $dimensionId,
                            'dimension_value_id' => $valueId,
                        ]);
                    }
                }

                $this->assertBalanced($entry);
                $entry = $this->loadLinesWithDimensions($entry);
                event(new JournalDraftCreated($entry, $actorId));

                return $entry;
            });
        } catch (QueryException $exception) {
            // Concurrent requests can race at the unique idempotency constraint.
            // Re-read only after the failed transaction has rolled back.
            $key = trim((string) ($header['idempotency_key'] ?? ''));
            $entityId = (int) ($header['legal_entity_id'] ?? 0);
            if ($key !== '' && $entityId > 0) {
                $existing = JournalEntry::query()->where('tenant_id', $tenantId)
                    ->where('legal_entity_id', $entityId)->where('idempotency_key', $key)->first();
                if ($existing) {
                    $requestHash = hash('sha256', json_encode(
                        $this->canonicalize(['header' => $header, 'lines' => $lines]),
                        JSON_THROW_ON_ERROR
                    ));
                    if (hash_equals((string) $existing->request_hash, $requestHash)) {
                        return $this->loadLinesWithDimensions($existing);
                    }
                    throw new ConflictHttpException('Idempotency key was already used for a different journal payload.', 0, $exception);
                }
            }

            throw $exception;
        }
    }

    public function cancelDraft(int $tenantId, int $actorId, int $journalId, string $reason): JournalEntry
    {
        return DB::transaction(function () use ($tenantId, $actorId, $journalId, $reason): JournalEntry {
            $entry = JournalEntry::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($journalId);
            if ($entry->status !== JournalEntry::DRAFT) {
                throw ValidationException::withMessages(['status' => 'Only draft journals can be cancelled.']);
            }

            if (trim($reason) === '') {
                throw ValidationException::withMessages(['reason' => 'A cancellation reason is required.']);
            }

            $period = AccountingPeriod::query()->where('tenant_id', $tenantId)
                ->where('legal_entity_id', $entry->legal_entity_id)
                ->lockForUpdate()->findOrFail($entry->accounting_period_id);
            if ($period->status !== AccountingPeriod::OPEN) {
                throw ValidationException::withMessages(['accounting_period' => 'A draft can only be cancelled while its accounting period is open.']);
            }

            $entry->status = JournalEntry::CANCELLED;
            $entry->cancelled_by = $actorId;
            $entry->cancelled_at = now();
            $entry->cancellation_reason = trim($reason);
            $entry->save();
            $entry = $this->loadLinesWithDimensions($entry);
            event(new JournalCancelled($entry, $actorId, trim($reason)));

            return $entry;
        });
    }

    public function post(int $tenantId, int $actorId, int $journalId): JournalEntry
    {
        return DB::transaction(function () use ($tenantId, $actorId, $journalId): JournalEntry {
            $entry = JournalEntry::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($journalId);

            if ($entry->status !== JournalEntry::DRAFT) {
                throw ValidationException::withMessages(['status' => 'Only draft journals can be posted.']);
            }

            $type = $entry->journal_type instanceof JournalEntryType
                ? $entry->journal_type
                : JournalEntryType::tryFrom((string) $entry->journal_type);

            if ($type === null) {
                throw ValidationException::withMessages(['journal_type' => 'Journal type is invalid.']);
            }

            if ($type->requiresReversalReference()) {
                if ($entry->reversal_of_id === null) {
                    throw ValidationException::withMessages(['reversal_of_id' => 'A reversal journal must reference its original journal.']);
                }

                $original = JournalEntry::query()->where('tenant_id', $tenantId)
                    ->where('legal_entity_id', $entry->legal_entity_id)
                    ->whereKey($entry->reversal_of_id)->lockForUpdate()->first();

                if (!$original || $original->status !== JournalEntry::POSTED || $original->reversal_of_id !== null) {
                    throw ValidationException::withMessages(['reversal_of_id' => 'The referenced journal is not eligible for reversal.']);
                }
            } elseif ($entry->reversal_of_id !== null || (!$type->isOrdinaryManualEntryAllowed() && $type !== JournalEntryType::OPENING_BALANCE)) {
                throw ValidationException::withMessages(['journal_type' => 'This journal type is not permitted through the ordinary posting workflow.']);
            }

            if ($type === JournalEntryType::OPENING_BALANCE) {
                $provenance = JournalOpeningBalanceProvenance::query()
                    ->where('tenant_id', $tenantId)
                    ->where('legal_entity_id', $entry->legal_entity_id)
                    ->where('journal_entry_id', $entry->id)
                    ->whereDate('effective_date', $entry->effective_date->toDateString())
                    ->where('currency', $entry->currency)
                    ->where('created_by', $entry->created_by)
                    ->where('source_record_type', (string) $entry->source_type)
                    ->where('source_reference', (string) $entry->source_id)
                    ->first();

                if (!$provenance
                    || trim((string) $provenance->source_record_type) === ''
                    || trim((string) $provenance->source_reference) === ''
                    || trim((string) $provenance->evidence_reference) === ''
                    || !preg_match('/^[a-f0-9]{64}$/', (string) $provenance->evidence_sha256)) {
                    throw ValidationException::withMessages([
                        'provenance' => 'A complete, matching immutable evidence record is required before an opening balance can be posted.',
                    ]);
                }

                $provenanceSourceType = JournalSourceType::tryFrom((string) $provenance->source_record_type);
                if ($provenanceSourceType === null || !$provenanceSourceType->requiresSourceReference()) {
                    throw ValidationException::withMessages([
                        'provenance' => 'The opening-balance source type is not enabled for authoritative ownership verification.',
                    ]);
                }

                // The resolver rechecks source existence and approved tenant/entity
                // mapping inside this posting transaction. Revocation is fail-closed.
                $this->sourceReferenceResolvers->assertValid(
                    $provenanceSourceType,
                    (string) $provenance->source_reference,
                    $tenantId,
                    (int) $entry->legal_entity_id,
                );
            }

            $period = AccountingPeriod::query()->where('tenant_id', $tenantId)
                ->where('legal_entity_id', $entry->legal_entity_id)
                ->lockForUpdate()->findOrFail($entry->accounting_period_id);

            if ($period->status !== AccountingPeriod::OPEN
                || $entry->effective_date->lt($period->starts_on)
                || $entry->effective_date->gt($period->ends_on)) {
                throw ValidationException::withMessages(['accounting_period' => 'The accounting period is not open for this journal date.']);
            }

            $this->assertBalanced($entry);
            // A reversal must remain possible for historical journals even if
            // the entity adds new required dimensions after the original post.
            if (! $type->requiresReversalReference()) {
                $this->assertRequiredDimensionsAssigned($entry);
            }
            $entry->status = JournalEntry::POSTED;
            $entry->posted_by = $actorId;
            $entry->posted_at = now();
            $entry->save();
            $entry = $this->loadLinesWithDimensions($entry);
            event(new JournalPosted($entry, $actorId));

            return $entry;
        });
    }

    public function reverse(int $tenantId, int $actorId, int $journalId, string $reversalNumber, string $reversalDate, string $reason): JournalEntry
    {
        return DB::transaction(function () use ($tenantId, $actorId, $journalId, $reversalNumber, $reversalDate, $reason): JournalEntry {
            $original = JournalEntry::query()->where('tenant_id', $tenantId)
                ->lockForUpdate()->findOrFail($journalId);

            if (trim($reason) === '' || trim($reversalNumber) === '') {
                throw ValidationException::withMessages(['reason' => 'A reversal number and reason are required.']);
            }
            if ($original->reversal_of_id !== null) {
                throw ValidationException::withMessages(['journal' => 'A reversal journal cannot itself be reversed.']);
            }

            $originalLines = $original->lines()->orderBy('line_number')->get();
            $reversalHeader = [
                'legal_entity_id' => $original->legal_entity_id,
                'journal_number' => trim($reversalNumber),
                'effective_date' => $reversalDate,
                'currency' => $original->currency,
                'description' => 'Reversal of '.$original->journal_number.': '.trim($reason),
                // A reversal is generated by the Finance system, while source_id
                // preserves its relationship to the originating journal.
                'source_type' => JournalSourceType::SYSTEM->value,
                'source_id' => (string) $original->id,
                'idempotency_key' => 'reversal:'.$original->id,
            ];
            $reversalLines = $originalLines->map(function (JournalLine $line) use ($original): array {
                $dimensions = JournalLineDimension::query()
                    ->where('tenant_id', $original->tenant_id)
                    ->where('legal_entity_id', $original->legal_entity_id)
                    ->where('journal_entry_id', $original->id)
                    ->where('line_number', $line->line_number)
                    ->get();

                return [
                    'account_id' => $line->account_id,
                    'debit_amount' => $line->credit_amount,
                    'credit_amount' => $line->debit_amount,
                    'description' => $line->description,
                    'dimensions' => $dimensions->map(static fn (JournalLineDimension $dimension): array => [
                        'dimension_id' => $dimension->dimension_id,
                        'dimension_value_id' => $dimension->dimension_value_id,
                    ])->all(),
                ];
            })->all();

            // A retried request after a successful reversal returns the already
            // persisted reversal only when the full request fingerprint matches.
            if ($original->status === JournalEntry::REVERSED) {
                $existing = JournalEntry::query()->where('tenant_id', $tenantId)
                    ->where('legal_entity_id', $original->legal_entity_id)
                    ->where('idempotency_key', 'reversal:'.$original->id)->first();

                if (!$existing) {
                    throw new ConflictHttpException('Original journal is marked reversed but its reversal record is missing.');
                }

                $sameRequest = $this->createDraftInternal($tenantId, $actorId, $reversalHeader, $reversalLines, false, true);
                if ((int) $sameRequest->id !== (int) $existing->id
                    || $existing->status !== JournalEntry::POSTED
                    || (int) $existing->reversal_of_id !== (int) $original->id) {
                    throw new ConflictHttpException('The persisted reversal does not match the original journal state.');
                }

                return $this->loadLinesWithDimensions($existing);
            }

            if ($original->status !== JournalEntry::POSTED) {
                throw ValidationException::withMessages(['journal' => 'Only a posted, non-reversal journal can be reversed.']);
            }

            $reversal = $this->createDraftInternal($tenantId, $actorId, $reversalHeader, $reversalLines, false, true);

            // Only this controlled reversal path may assign REVERSAL and its reference.
            $reversal->journal_type = JournalEntryType::REVERSAL;
            $reversal->reversal_of_id = $original->id;
            $reversal->save();

            $postedReversal = $this->post($tenantId, $actorId, (int) $reversal->id);
            $original->status = JournalEntry::REVERSED;
            $original->reversed_at = now();
            $original->save();
            event(new JournalReversed($original->fresh(), $postedReversal, $actorId, trim($reason)));

            return $postedReversal;
        });
    }

    /** @param array<string, mixed> $value */
    private function canonicalize(array $value): array
    {
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = $this->canonicalize($item);
            }
        }
        unset($item);

        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function loadLinesWithDimensions(JournalEntry $entry): JournalEntry
    {
        $entry->load('lines');
        $assignments = JournalLineDimension::query()
            ->with(['dimension', 'value'])
            ->where('tenant_id', $entry->tenant_id)
            ->where('legal_entity_id', $entry->legal_entity_id)
            ->where('journal_entry_id', $entry->id)
            ->orderBy('line_number')
            ->get()
            ->groupBy('line_number');

        foreach ($entry->lines as $line) {
            $line->setRelation('dimensions', $assignments->get((int) $line->line_number, collect()));
        }

        return $entry;
    }

    private function assertRequiredDimensionsAssigned(JournalEntry $entry): void
    {
        $requiredDimensionIds = FinanceDimension::query()
            ->where('tenant_id', $entry->tenant_id)
            ->where('legal_entity_id', $entry->legal_entity_id)
            ->where('status', 'active')
            ->where('is_required_for_post', true)
            ->orderBy('id')
            ->pluck('id');

        if ($requiredDimensionIds->isEmpty()) {
            return;
        }

        $lineNumbers = JournalLine::query()
            ->where('tenant_id', $entry->tenant_id)
            ->where('legal_entity_id', $entry->legal_entity_id)
            ->where('journal_entry_id', $entry->id)
            ->orderBy('line_number')
            ->pluck('line_number');

        foreach ($lineNumbers as $lineNumber) {
            $assigned = JournalLineDimension::query()
                ->where('tenant_id', $entry->tenant_id)
                ->where('legal_entity_id', $entry->legal_entity_id)
                ->where('journal_entry_id', $entry->id)
                ->where('line_number', $lineNumber)
                ->whereIn('dimension_id', $requiredDimensionIds)
                ->pluck('dimension_id')
                ->all();

            if ($requiredDimensionIds->diff($assigned)->isNotEmpty()) {
                throw ValidationException::withMessages([
                    "lines.{$lineNumber}.dimensions" => 'Every journal line must include all dimensions required by the legal entity before posting.',
                ]);
            }
        }
    }

    private function assertBalanced(JournalEntry $entry): void
    {
        $totals = JournalLine::query()->where('tenant_id', $entry->tenant_id)
            ->where('legal_entity_id', $entry->legal_entity_id)
            ->where('journal_entry_id', $entry->id)
            ->selectRaw('COUNT(*) AS line_count, COALESCE(SUM(debit_amount), 0) AS total_debits, COALESCE(SUM(credit_amount), 0) AS total_credits')
            ->first();

        if ((int) $totals->line_count < 2
            || $this->normalizeDecimal((string) $totals->total_debits) !== $this->normalizeDecimal((string) $totals->total_credits)
            || !$this->isPositive((string) $totals->total_debits)) {
            throw ValidationException::withMessages(['lines' => 'Journal debits and credits must be equal and greater than zero.']);
        }
    }

    private function money(string $value, string $field): string
    {
        $value = trim($value);
        if (!preg_match('/^\d{1,16}(?:\.\d{1,4})?$/', $value)) {
            throw ValidationException::withMessages([$field => 'Amount must be a non-negative decimal with at most four fractional digits.']);
        }

        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return ltrim($whole, '0') === '' ? '0.'.str_pad($fraction, 4, '0') : ltrim($whole, '0').'.'.str_pad($fraction, 4, '0');
    }

    private function isPositive(string $value): bool
    {
        return $this->normalizeDecimal($value) !== '0';
    }

    private function normalizeDecimal(string $value): string
    {
        // Exact string normalization; never cast monetary values to float.
        [$whole, $fraction] = array_pad(explode('.', trim($value), 2), 2, '');
        $whole = ltrim($whole, '0') ?: '0';
        $fraction = rtrim($fraction, '0');
        return $fraction === '' ? $whole : $whole.'.'.$fraction;
    }
}
