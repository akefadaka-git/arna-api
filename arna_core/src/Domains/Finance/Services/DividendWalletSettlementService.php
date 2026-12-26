<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalSourceType;
use MaaleArna\Arna\Core\Domains\Finance\Models\GovernanceSettlementAccountMapping;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalEntry;
use MaaleArna\Arna\Core\Domains\Finance\Models\ShareholderDividendPayable;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Wallet;
use MaaleArna\Arna\Core\Domains\Wallet\Models\WalletEntry;
use MaaleArna\Arna\Core\Domains\Wallet\Enums\WalletEntryType;
use MaaleArna\Arna\Core\Domains\Wallet\Services\WalletService;

final class DividendWalletSettlementService
{
    public function __construct(
        private readonly JournalEntryService $journals,
        private readonly WalletService $wallets,
    ) {
    }

    /**
     * Atomically settle an independently approved Finance dividend payable into
     * the shareholder's existing Wallet. Finance retains entitlement and journal
     * authority; WalletService remains the only wallet-ledger writer.
     *
     * @return array<string, int|string|bool>
     */
    public function settle(
        int $tenantId,
        int $payableId,
        int $actorId,
        string $amount,
        string $effectiveDate,
        string $settlementReference,
        string $evidenceReference,
        string $idempotencyKey,
    ): array {
        $value = $this->money($amount);
        $effectiveDate = CarbonImmutable::parse($effectiveDate)->toDateString();
        $reference = trim($settlementReference);
        $evidence = trim($evidenceReference);
        $key = trim($idempotencyKey);
        if (bccomp($value, '0.0000', 4) <= 0 || $payableId < 1
            || $reference === '' || strlen($reference) > 150
            || $evidence === '' || strlen($evidence) > 500
            || $key === '' || strlen($key) > 128) {
            throw ValidationException::withMessages(['settlement' => 'A positive amount, settlement reference, evidence and unique idempotency key are required.']);
        }

        return DB::transaction(function () use ($tenantId, $payableId, $actorId, $value, $effectiveDate, $reference, $evidence, $key): array {
            $itemLookup = DB::table('finance_dividend_distribution_items')
                ->where('tenant_id', $tenantId)->where('payable_id', $payableId)->first();
            if (!$itemLookup) {
                throw ValidationException::withMessages(['payable_id' => 'The payable has no Finance distribution allocation.']);
            }

            // Distribution is the serialization root shared by cash and
            // reinvestment settlement paths.
            $distribution = DB::table('finance_dividend_distributions')
                ->where('tenant_id', $tenantId)->where('id', (int) $itemLookup->distribution_id)
                ->lockForUpdate()->first();
            // Re-check after the distribution lock: concurrent retries may have
            // committed the same source key while this request was waiting.
            $existing = DB::table('finance_dividend_wallet_settlements')
                ->where('tenant_id', $tenantId)->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                if ((int) $existing->payable_id !== $payableId
                    || bccomp((string) $existing->amount, $value, 4) !== 0
                    || (string) $existing->settlement_reference !== $reference
                    || (string) $existing->evidence_reference !== $evidence
                    || (string) $existing->effective_date !== $effectiveDate
                    || $existing->status !== 'posted') {
                    throw new ConflictHttpException('The dividend Wallet settlement idempotency key is already bound to a different or reversed settlement.');
                }
                return $this->result($existing, true);
            }
            $referenceUsed = DB::table('finance_dividend_wallet_settlements')
                ->where('tenant_id', $tenantId)->where('settlement_reference', $reference)->exists();
            if ($referenceUsed) {
                throw new ConflictHttpException('The dividend Wallet settlement reference has already been used in this tenant.');
            }
            $item = DB::table('finance_dividend_distribution_items')
                ->where('tenant_id', $tenantId)->where('distribution_id', (int) $itemLookup->distribution_id)
                ->where('id', (int) $itemLookup->id)->lockForUpdate()->first();
            $payable = ShareholderDividendPayable::query()
                ->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($payableId);

            if (!$distribution || (int) $distribution->legal_entity_id !== (int) $payable->legal_entity_id
                || (string) $payable->distribution_reference !== (string) $distribution->distribution_reference
                || $distribution->approved_by === null || $distribution->approved_at === null
                || !in_array((string) $distribution->status, ['approved', 'posted', 'partially_paid'], true)
                || (bool) $distribution->is_historical
                || (string) $distribution->payment_method === 'reinvestment_only') {
                throw ValidationException::withMessages(['distribution' => 'Only a current, approved, cash-capable dividend distribution can settle into Wallet.']);
            }
            if (!$item || (int) $item->payable_id !== (int) $payable->id
                || (int) $item->shareholder_id !== (int) $payable->shareholder_id
                || $item->tax_assessment_id === null
                || bccomp((string) $item->net_amount, (string) $payable->net_payable_amount, 4) !== 0) {
                throw ConflictHttpException('The Finance allocation, recipient tax assessment and approved payable do not reconcile.');
            }
            $tax = DB::table('finance_dividend_tax_assessments')
                ->where('tenant_id', $tenantId)->where('distribution_id', $distribution->id)
                ->where('shareholder_id', $payable->shareholder_id)->where('id', $item->tax_assessment_id)->first();
            $statutoryRate = $effectiveDate >= '2025-08-07' ? 1500 : ($effectiveDate < '2025-07-08' ? 1000 : null);
            if (!$tax || $statutoryRate === null
                || (int) $item->tax_rate_bps !== (int) $tax->withholding_rate_bps
                || (string) $tax->effective_from > $effectiveDate
                || ($tax->evidence_expires_on !== null && (string) $tax->evidence_expires_on < $effectiveDate)
                || ($tax->treatment === 'statutory' && (int) $tax->withholding_rate_bps !== $statutoryRate)
                || ($tax->treatment === 'treaty' && (int) $tax->withholding_rate_bps > $statutoryRate)) {
                throw ValidationException::withMessages(['tax_assessment' => 'The recipient-specific tax assessment is missing, expired, not yet effective or inconsistent with the actual Wallet settlement date.']);
            }
            if ($payable->status !== ShareholderDividendPayable::STATUS_PAYABLE
                || $payable->approved_by === null || $payable->approved_at === null
                || in_array($actorId, array_map('intval', array_filter([
                    $distribution->created_by, $distribution->approved_by,
                    $payable->created_by, $payable->approved_by,
                ])), true)) {
                throw ValidationException::withMessages(['payable' => 'Wallet settlement requires an approved payable and an independent settlement officer.']);
            }

            $wallet = Wallet::query()->where('tenant_id', $tenantId)
                ->where('shareholder_id', $payable->shareholder_id)
                ->lockForUpdate()->first();
            if (!$wallet || !$wallet->is_active || $wallet->closed_at !== null || strtoupper((string) $wallet->currency) !== 'ETB') {
                throw ValidationException::withMessages(['wallet' => 'An existing active ETB wallet for this tenant shareholder is required; Wallet is never opened lazily.']);
            }

            $cashReserved = (string) DB::table('finance_dividend_payment_batch_items as bi')
                ->join('finance_dividend_payment_batches as b', function ($join) {
                    $join->on('b.id', '=', 'bi.batch_id')->on('b.tenant_id', '=', 'bi.tenant_id');
                })
                ->where('bi.tenant_id', $tenantId)->where('bi.payable_id', $payableId)
                ->where('bi.status', 'pending')->whereIn('b.status', ['draft', 'approved', 'partially_paid'])
                ->sum('bi.amount');
            $reinvestmentReserved = (string) DB::table('finance_dividend_reinvestments')
                ->where('tenant_id', $tenantId)->where('distribution_item_id', (int) $item->id)
                ->whereIn('status', ['pending', 'approved'])->sum('applied_amount');
            $available = bcsub($payable->remainingPayable(), bcadd($cashReserved, $reinvestmentReserved, 4), 4);
            if (bccomp($value, $available, 4) > 0) {
                throw new ConflictHttpException('The requested Wallet credit exceeds the unreserved net dividend entitlement.');
            }

            $mappings = GovernanceSettlementAccountMapping::query()
                ->forEntity($tenantId, (int) $payable->legal_entity_id)->approved()->get()->keyBy('account_role');
            foreach ([GovernanceSettlementAccountMapping::ROLE_DIVIDEND_PAYABLE, GovernanceSettlementAccountMapping::ROLE_WALLET_LIABILITY] as $role) {
                if (!$mappings->has($role)) {
                    throw ValidationException::withMessages(['account_mapping' => 'Finance must approve dividend-payable and Wallet-liability account mappings before settlement.']);
                }
            }

            $settlementId = (int) DB::table('finance_dividend_wallet_settlements')->insertGetId([
                'tenant_id' => $tenantId,
                'legal_entity_id' => (int) $payable->legal_entity_id,
                'distribution_id' => (int) $distribution->id,
                'distribution_item_id' => (int) $item->id,
                'payable_id' => (int) $payable->id,
                'shareholder_id' => (int) $payable->shareholder_id,
                'wallet_id' => (int) $wallet->id,
                'amount' => $value,
                'effective_date' => $effectiveDate,
                'settlement_reference' => $reference,
                'evidence_reference' => $evidence,
                'idempotency_key' => $key,
                'status' => 'processing',
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $journal = $this->journals->createDraft($tenantId, $actorId, [
                'legal_entity_id' => (int) $payable->legal_entity_id,
                'journal_number' => 'DIV-WALLET-'.$settlementId,
                'effective_date' => $effectiveDate,
                'currency' => 'ETB',
                'description' => 'Dividend Wallet settlement '.$reference,
                'source_type' => JournalSourceType::SYSTEM->value,
                'idempotency_key' => 'dividend-wallet-journal:'.$tenantId.':'.$settlementId,
            ], [
                ['account_id' => (int) $mappings[GovernanceSettlementAccountMapping::ROLE_DIVIDEND_PAYABLE]->ledger_account_id,
                    'debit_amount' => $value, 'credit_amount' => '0.0000', 'description' => 'Clear approved shareholder dividend payable'],
                ['account_id' => (int) $mappings[GovernanceSettlementAccountMapping::ROLE_WALLET_LIABILITY]->ledger_account_id,
                    'debit_amount' => '0.0000', 'credit_amount' => $value, 'description' => 'Recognize shareholder Wallet liability'],
            ]);
            if ($journal->status === JournalEntry::DRAFT) {
                $journal = $this->journals->post($tenantId, $actorId, (int) $journal->id);
            } elseif ($journal->status !== JournalEntry::POSTED) {
                throw new ConflictHttpException('The idempotent Wallet settlement journal exists but is not posted.');
            }

            $walletEntry = $this->wallets->creditDividendSettlement(
                $tenantId, (int) $payable->shareholder_id, $wallet, $value, $settlementId,
                'dividend-wallet:'.$tenantId.':'.$settlementId, $actorId,
                CarbonImmutable::parse($effectiveDate)->startOfDay()
            );

            $payable->wallet_credited_amount = bcadd((string) ($payable->wallet_credited_amount ?? '0.0000'), $value, 4);
            $payable->status = bccomp($payable->remainingPayable(), '0.0000', 4) === 0
                ? ShareholderDividendPayable::STATUS_SETTLED
                : ShareholderDividendPayable::STATUS_PAYABLE;
            $payable->save();

            DB::table('finance_dividend_wallet_settlements')->where('tenant_id', $tenantId)->where('id', $settlementId)->update([
                'status' => 'posted', 'wallet_entry_id' => (int) $walletEntry->id,
                'journal_entry_id' => (int) $journal->id, 'posted_by' => $actorId,
                'posted_at' => now(), 'updated_at' => now(),
            ]);

            return [
                'settlement_id' => $settlementId, 'wallet_id' => (int) $wallet->id,
                'wallet_entry_id' => (int) $walletEntry->id, 'journal_id' => (int) $journal->id,
                'status' => 'posted', 'amount' => $value, 'idempotent_replay' => false,
            ];
        });
    }

    /**
     * Reverse the Finance journal and Wallet credit together. Both corrections
     * are append-only compensating records; the original entries are retained.
     *
     * @return array<string, int|string|bool>
     */
    public function reverse(int $tenantId, int $settlementId, int $actorId, string $effectiveDate, string $reason): array
    {
        $effectiveDate = CarbonImmutable::parse($effectiveDate)->toDateString();
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'A reversal reason of 1–500 characters is required.']);
        }

        return DB::transaction(function () use ($tenantId, $settlementId, $actorId, $effectiveDate, $reason): array {
            $lookup = DB::table('finance_dividend_wallet_settlements')
                ->where('tenant_id', $tenantId)->where('id', $settlementId)->first();
            if (!$lookup) {
                throw ValidationException::withMessages(['settlement' => 'The Wallet settlement does not exist in this tenant.']);
            }
            $distribution = DB::table('finance_dividend_distributions')
                ->where('tenant_id', $tenantId)->where('id', (int) $lookup->distribution_id)
                ->lockForUpdate()->first();
            $item = DB::table('finance_dividend_distribution_items')
                ->where('tenant_id', $tenantId)->where('distribution_id', (int) $lookup->distribution_id)
                ->where('id', (int) $lookup->distribution_item_id)->lockForUpdate()->first();
            $payable = ShareholderDividendPayable::query()
                ->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail((int) $lookup->payable_id);
            $settlement = DB::table('finance_dividend_wallet_settlements')
                ->where('tenant_id', $tenantId)->where('id', $settlementId)->lockForUpdate()->first();

            if ($settlement->status === 'reversed') {
                if ((string) $settlement->reversal_reason !== $reason) {
                    throw new ConflictHttpException('The dividend Wallet settlement was already reversed for a different reason.');
                }
                return [
                    'settlement_id' => $settlementId, 'wallet_entry_id' => (int) $settlement->wallet_entry_id,
                    'reversal_wallet_entry_id' => (int) $settlement->reversal_wallet_entry_id,
                    'reversal_journal_id' => (int) $settlement->reversal_journal_entry_id,
                    'status' => 'reversed', 'idempotent_replay' => true,
                ];
            }
            if (!$distribution || !$item || $settlement->status !== 'posted'
                || in_array($actorId, array_map('intval', array_filter([
                    $settlement->created_by, $settlement->posted_by,
                    $distribution->created_by, $distribution->approved_by,
                    $payable->created_by, $payable->approved_by,
                ])), true)) {
                throw ValidationException::withMessages(['settlement' => 'A posted settlement must be reversed by an independent officer with a documented reason.']);
            }

            $originalWalletEntry = WalletEntry::query()->whereKey((int) $settlement->wallet_entry_id)->firstOrFail();
            if ($originalWalletEntry->entry_type !== WalletEntryType::DividendCredit
                || $originalWalletEntry->reference_type !== 'DividendWalletSettlement'
                || (string) $originalWalletEntry->reference_id !== (string) $settlementId
                || bccomp((string) $originalWalletEntry->signed_quantity, (string) $settlement->amount, 4) !== 0) {
                throw new ConflictHttpException('The original Wallet ledger entry does not match this Finance dividend settlement.');
            }
            $walletReversal = $this->wallets->reverseEntry($originalWalletEntry, $actorId, 'Dividend Wallet settlement reversal: '.$reason);
            $journalReversal = $this->journals->reverse(
                $tenantId, $actorId, (int) $settlement->journal_entry_id,
                'DIV-WALLET-REV-'.$settlementId, $effectiveDate, trim($reason)
            );

            $payable->wallet_credited_amount = bcsub((string) ($payable->wallet_credited_amount ?? '0.0000'), (string) $settlement->amount, 4);
            if (bccomp((string) $payable->wallet_credited_amount, '0.0000', 4) < 0) {
                throw new ConflictHttpException('Wallet settlement reversal would make the payable wallet-credit total negative.');
            }
            $payable->status = bccomp($payable->remainingPayable(), '0.0000', 4) === 0
                ? ShareholderDividendPayable::STATUS_SETTLED
                : ShareholderDividendPayable::STATUS_PAYABLE;
            $payable->save();

            DB::table('finance_dividend_wallet_settlements')->where('tenant_id', $tenantId)->where('id', $settlementId)->update([
                'status' => 'reversed', 'reversed_by' => $actorId, 'reversed_at' => now(),
                'reversal_reason' => $reason, 'reversal_wallet_entry_id' => (int) $walletReversal->id,
                'reversal_journal_entry_id' => (int) $journalReversal->id, 'updated_at' => now(),
            ]);

            return [
                'settlement_id' => $settlementId, 'wallet_entry_id' => (int) $settlement->wallet_entry_id,
                'reversal_wallet_entry_id' => (int) $walletReversal->id,
                'reversal_journal_id' => (int) $journalReversal->id,
                'status' => 'reversed', 'idempotent_replay' => false,
            ];
        });
    }

    private function result(object $row, bool $replay): array
    {
        return [
            'settlement_id' => (int) $row->id, 'wallet_id' => (int) $row->wallet_id,
            'wallet_entry_id' => (int) $row->wallet_entry_id, 'journal_id' => (int) $row->journal_entry_id,
            'status' => (string) $row->status, 'amount' => (string) $row->amount,
            'idempotent_replay' => $replay,
        ];
    }

    private function money(string $value): string
    {
        $value = trim($value);
        if (!preg_match('/^\d{1,16}(?:\.\d{1,4})?$/', $value)) {
            throw ValidationException::withMessages(['amount' => 'Money must be a non-negative decimal with up to four fractional digits.']);
        }
        return bcadd($value, '0', 4);
    }
}
