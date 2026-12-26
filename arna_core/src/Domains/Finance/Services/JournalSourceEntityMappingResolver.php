<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Domains\Finance\Contracts\JournalSourceReferenceResolver;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalSourceType;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalSourceEntityMapping;
use MaaleArna\Arna\Core\Domains\Loan\Models\Loan;
use MaaleArna\Arna\Core\Domains\Loan\Models\LoanProduct;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareHoldingEntry;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Obligation;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Payment;
use MaaleArna\Arna\Core\Domains\Wallet\Models\PaymentAllocation;

/**
 * Validates typed transaction-level source identities and their approved
 * Finance legal-entity mapping. Bare aggregate IDs are intentionally rejected.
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

        if ($legalEntityId < 1) {
            $this->rejectReference();
        }
        $this->assertSourceTransactionExists($sourceType, $sourceId, $tenantId);

        // Serialize validation with mapping revocation/reassignment.
        $mapping = JournalSourceEntityMapping::query()
            ->where('tenant_id', $tenantId)
            ->where('legal_entity_id', $legalEntityId)
            ->where('source_type', $sourceType->value)
            ->where('source_id', $sourceId)
            ->where('status', JournalSourceEntityMapping::STATUS_APPROVED)
            ->whereNotNull('approved_by')
            ->whereNotNull('approved_at')
            ->whereHas('entity', static function ($query) use ($tenantId, $legalEntityId): void {
                $query->where('tenant_id', $tenantId)
                    ->whereKey($legalEntityId)
                    ->where('status', 'active');
            })
            ->lockForUpdate()
            ->first();

        if (!$mapping) {
            $this->rejectReference();
        }
    }

    public function assertSourceTransactionExists(JournalSourceType $sourceType, string $sourceId, int $tenantId): void
    {
        $sourceId = trim($sourceId);
        if ($sourceId === '' || $tenantId < 1 || !$this->supports($sourceType)
            || !$this->sourceTransactionExists($sourceType, $sourceId, $tenantId)) {
            $this->rejectReference();
        }
    }

    private function sourceTransactionExists(JournalSourceType $sourceType, string $sourceId, int $tenantId): bool
    {
        if ($sourceType === JournalSourceType::GOVERNANCE_PENALTY_SETTLEMENT) {
            return DB::table('governance_penalty_settlements as settlements')
                ->join('governance_meeting_penalties as penalties', 'penalties.id', '=', 'settlements.penalty_id')
                ->where('settlements.tenant_id', $tenantId)
                ->where('settlements.id', $sourceId)
                ->whereIn('settlements.status', ['pending_finance', 'pending_legal_finance_review'])
                ->where('penalties.tenant_id', $tenantId)
                ->where('penalties.status', 'assessed')
                ->exists();
        }

        if (!preg_match('/^([a-z_]+):([1-9][0-9]*)$/D', $sourceId, $matches)) {
            return false;
        }

        $kind = $matches[1];
        $id = $matches[2];

        return match ($sourceType) {
            JournalSourceType::SHAREHOLDER => $kind === 'share_holding_entry'
                && ShareHoldingEntry::query()
                    ->whereKey($id)
                    ->whereHas('shareHolding.shareholder', static fn ($query) => $query->where('tenant_id', $tenantId))
                    ->exists(),

            JournalSourceType::WALLET => $this->walletTransactionExists($kind, $id, $tenantId),

            JournalSourceType::LOAN => $this->loanTransactionExists($kind, $id, $tenantId),

            default => false,
        };
    }

    private function walletTransactionExists(string $kind, string $id, int $tenantId): bool
    {
        $walletScope = static fn ($query) => $query
            ->where('tenant_id', $tenantId)
            ->whereHas('shareholder', static fn ($shareholder) => $shareholder->where('tenant_id', $tenantId));

        if ($kind === 'wallet_payment') {
            return Payment::query()->whereKey($id)->whereHas('wallet', $walletScope)->exists();
        }

        if ($kind === 'wallet_obligation') {
            return Obligation::query()->whereKey($id)->whereHas('wallet', $walletScope)->exists();
        }

        if ($kind !== 'wallet_allocation') {
            return false;
        }

        $allocation = PaymentAllocation::query()
            ->with(['wallet.shareholder', 'payment.wallet', 'obligation.wallet'])
            ->whereKey($id)
            ->first();

        return $allocation !== null
            && $allocation->wallet !== null
            && $allocation->payment !== null
            && $allocation->payment->wallet !== null
            && $allocation->obligation !== null
            && $allocation->obligation->wallet !== null
            && (int) $allocation->wallet->tenant_id === $tenantId
            && (int) $allocation->wallet->shareholder?->tenant_id === $tenantId
            && (int) $allocation->payment->wallet_id === (int) $allocation->wallet_id
            && (int) $allocation->obligation->wallet_id === (int) $allocation->wallet_id
            && (int) $allocation->payment->wallet->tenant_id === $tenantId
            && (int) $allocation->obligation->wallet->tenant_id === $tenantId;
    }

    private function loanTransactionExists(string $kind, string $id, int $tenantId): bool
    {
        if ($kind === 'loan_disbursement') {
            $loan = Loan::query()->whereKey($id)->where('tenant_id', $tenantId)->first();

            return $loan !== null
                && $loan->disbursement_date !== null
                && Shareholder::query()->whereKey($loan->borrower_shareholder_id)->where('tenant_id', $tenantId)->exists()
                && LoanProduct::query()->whereKey($loan->loan_product_id)->where('tenant_id', $tenantId)->exists()
                && Obligation::query()
                    ->whereIn('reference_type', ['Loan', Loan::class])
                    ->where('reference_id', (string) $loan->getKey())
                    ->where('component', 'principal')
                    ->whereHas('wallet', static function ($query) use ($tenantId, $loan): void {
                        $query->where('tenant_id', $tenantId)
                            ->where('shareholder_id', $loan->borrower_shareholder_id)
                            ->where('currency', $loan->currency);
                    })
                    ->exists();
        }

        if ($kind !== 'loan_repayment') {
            return false;
        }

        $payment = Payment::query()->with('wallet.shareholder')->whereKey($id)->first();
        if (!$payment || !$payment->wallet
            || (int) $payment->wallet->tenant_id !== $tenantId
            || (int) $payment->wallet->shareholder?->tenant_id !== $tenantId
            || strtolower(class_basename((string) $payment->reference_type)) !== 'loanrepayment') {
            return false;
        }

        $loan = Loan::query()->whereKey($payment->reference_id)->where('tenant_id', $tenantId)->first();

        return $loan !== null
            && (int) $payment->wallet->shareholder_id === (int) $loan->borrower_shareholder_id
            && strtoupper((string) $payment->currency) === strtoupper((string) $loan->currency)
            && Shareholder::query()->whereKey($loan->borrower_shareholder_id)->where('tenant_id', $tenantId)->exists()
            && LoanProduct::query()->whereKey($loan->loan_product_id)->where('tenant_id', $tenantId)->exists();
    }

    private function rejectReference(): never
    {
        throw ValidationException::withMessages([
            'source_id' => 'The originating transaction is unavailable or is not approved for this legal entity.',
        ]);
    }
}
