<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Domains\Finance\Contracts\JournalSourceReferenceResolver;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalSourceType;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalSourceEntityMapping;
use MaaleArna\Arna\Core\Domains\Loan\Models\Loan;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Wallet;

/**
 * Validates source records and their explicit Finance legal-entity mapping.
 *
 * Only source types with a known authoritative Eloquent model are supported.
 * Other source types remain disabled until their owning domains supply and
 * register a resolver with equivalent ownership and eligibility guarantees.
 */
final class JournalSourceEntityMappingResolver implements JournalSourceReferenceResolver
{
    public function supports(JournalSourceType $sourceType): bool
    {
        return in_array($sourceType, [
            JournalSourceType::SHAREHOLDER,
            JournalSourceType::WALLET,
            JournalSourceType::LOAN,
            JournalSourceType::GOVERNANCE_PENALTY_SETTLEMENT,
        ], true);
    }

    public function assertValid(
        JournalSourceType $sourceType,
        string $sourceId,
        int $tenantId,
        int $legalEntityId,
    ): void {
        $sourceId = trim($sourceId);

        if ($sourceId === '' || $tenantId < 1 || $legalEntityId < 1 || !$this->supports($sourceType)) {
            $this->rejectReference();
        }

        if ($sourceType === JournalSourceType::GOVERNANCE_PENALTY_SETTLEMENT) {
            $sourceExists = DB::table('governance_penalty_settlements as settlements')
                ->join('governance_meeting_penalties as penalties', 'penalties.id', '=', 'settlements.penalty_id')
                ->where('settlements.tenant_id', $tenantId)
                ->where('settlements.id', $sourceId)
                ->whereIn('settlements.status', ['pending_finance', 'pending_legal_finance_review'])
                ->where('penalties.tenant_id', $tenantId)
                ->where('penalties.status', 'assessed')
                ->exists();
        } else {
            $sourceModel = $this->sourceQuery($sourceType);
            $sourceExists = $sourceModel
                ->where('tenant_id', $tenantId)
                ->whereKey($sourceId)
                ->exists();
        }

        if (!$sourceExists) {
            $this->rejectReference();
        }

        // First resolve the candidate without a locking read. The composite
        // source index is useful for lookup, but locking through it together
        // with the entity EXISTS predicate can acquire secondary-index and
        // primary-row locks in opposing order during concurrent imports.
        $mappingId = JournalSourceEntityMapping::query()
            ->where('tenant_id', $tenantId)
            ->where('legal_entity_id', $legalEntityId)
            ->where('source_type', $sourceType->value)
            ->where('source_id', $sourceId)
            ->where('status', JournalSourceEntityMapping::STATUS_APPROVED)
            ->whereNotNull('approved_by')
            ->whereNotNull('approved_at')
            ->value('id');

        if ($mappingId === null) {
            $this->rejectReference();
        }

        // Serialize posting with revoke/reassignment through one stable
        // primary-key lock. This is a current read under InnoDB: if a revoke
        // committed after the non-locking lookup, the refreshed row no longer
        // satisfies the approved-state contract and posting is rejected.
        $mapping = JournalSourceEntityMapping::query()
            ->whereKey((int) $mappingId)
            ->where('tenant_id', $tenantId)
            ->lockForUpdate()
            ->first();

        if (
            !$mapping
            || (int) $mapping->legal_entity_id !== $legalEntityId
            || $mapping->source_type !== $sourceType->value
            || (string) $mapping->source_id !== $sourceId
            || $mapping->status !== JournalSourceEntityMapping::STATUS_APPROVED
            || $mapping->approved_by === null
            || $mapping->approved_at === null
        ) {
            $this->rejectReference();
        }

        $entityIsActive = DB::table('legal_entities')
            ->where('tenant_id', $tenantId)
            ->where('id', $legalEntityId)
            ->where('status', 'active')
            ->exists();

        if (!$entityIsActive) {
            $this->rejectReference();
        }
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Model>
     */
    private function sourceQuery(JournalSourceType $sourceType)
    {
        $modelClass = match ($sourceType) {
            JournalSourceType::SHAREHOLDER => Shareholder::class,
            JournalSourceType::WALLET => Wallet::class,
            JournalSourceType::LOAN => Loan::class,
            default => null,
        };

        if ($modelClass === null) {
            $this->rejectReference();
        }

        return $modelClass::query();
    }

    private function rejectReference(): never
    {
        throw ValidationException::withMessages([
            'source_id' => 'The originating record is unavailable or is not approved for this legal entity.',
        ]);
    }
}
