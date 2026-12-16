<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use MaaleArna\Arna\Core\Domains\Finance\Models\DividendDistribution;
use MaaleArna\Arna\Core\Domains\Finance\Models\DividendDistributionItem;

final class AnnualDividendDistributionService
{
    public function __construct(private readonly GovernancePenaltySettlementService $payables) {}

    public function create(int $tenantId, int $actorId, array $data): DividendDistribution
    {
        foreach (['approved_balance_sheet_reference', 'distributable_profit_amount', 'resolution_evidence_reference', 'payment_method', 'accounting_framework'] as $required) {
            if (!isset($data[$required]) || trim((string) $data[$required]) === '') {
                throw ValidationException::withMessages([$required => 'Approved financial and General Meeting evidence is mandatory before a dividend distribution can be created.']);
            }
        }

        $dividendMode = isset($data['dividend_mode']) ? (string) $data['dividend_mode'] : null;
        if ($dividendMode !== null && !in_array($dividendMode, ['historical_manual', 'automatic_per_share'], true)) {
            throw ValidationException::withMessages(['dividend_mode' => 'Choose historical_manual or automatic_per_share.']);
        }
        $financialYearMatch = preg_match('/^\\s*(\\d{4})/', (string) $data['financial_year'], $yearParts);
        $financialYear = $financialYearMatch === 1 ? (int) $yearParts[1] : null;
        if ($dividendMode === 'historical_manual'
            && (!in_array($financialYear, [2016, 2017, 2018], true) || (bool) ($data['is_historical'] ?? false))) {
            throw ValidationException::withMessages(['dividend_mode' => 'Manual historical entitlements are restricted to 2016–2018 E.C. and use the separate historical settlement workflow.']);
        }
        if ($dividendMode === 'automatic_per_share') {
            if ($financialYear === null || $financialYear < 2019) {
                throw ValidationException::withMessages(['dividend_mode' => 'Automatic per-share calculation is available only from 2019 E.C. onward.']);
            }
            if (!isset($data['dividend_per_share_amount'])
                || bccomp($this->money((string) $data['dividend_per_share_amount']), '0.0000', 4) <= 0
                || trim((string) ($data['dividend_per_share_evidence_reference'] ?? '')) === ''
                || trim((string) ($data['eligibility_date_evidence_reference'] ?? '')) === '') {
                throw ValidationException::withMessages(['dividend_per_share_amount' => 'An approved positive per-share rate and evidence for both the rate and eligibility date are required.']);
            }
        }
        $isHistorical = (bool) ($data['is_historical'] ?? false);
        if ($isHistorical) {
            foreach (['historical_source_category', 'historical_evidence_reference', 'historical_import_reason'] as $required) {
                if (!isset($data[$required]) || trim((string) $data[$required]) === '') {
                    throw ValidationException::withMessages([$required => 'Historical dividend imports require source classification, documentary evidence and an import reason.']);
                }
            }
            if (!in_array((string) $data['historical_source_category'], ['internal_revenue', 'other'], true)) {
                throw ValidationException::withMessages(['historical_source_category' => 'Unsupported historical source classification.']);
            }
        }
        $amount = $this->money((string) $data['declared_amount']);
        $distributableProfit = $this->money((string) $data['distributable_profit_amount']);
        if (bccomp($distributableProfit, $amount, 4) < 0) {
            throw ValidationException::withMessages(['declared_amount' => 'The declared dividend cannot exceed the certified distributable net profit.']);
        }
        if (bccomp($amount, '0.0000', 4) <= 0) {
            throw ValidationException::withMessages(['declared_amount' => 'The GA-declared distribution amount must be positive.']);
        }
        if (($data['currency'] ?? 'ETB') !== 'ETB') {
            throw ValidationException::withMessages(['currency' => 'Only the legal entity base currency ETB is enabled for this distribution workflow.']);
        }
        if (!in_array((string) $data['payment_method'], ['bank_transfer', 'account_payee_cheque', 'account_payee_bank_draft', 'nbe_authorized_payment', 'reinvestment_only'], true)
            || ((string) $data['payment_method'] === 'reinvestment_only' && !$isHistorical)
            || ($isHistorical && (string) $data['payment_method'] !== 'reinvestment_only')) {
            throw ValidationException::withMessages(['payment_method' => 'Use an approved bank instrument for current distributions; historical reinvestment records must use reinvestment_only.']);
        }
        $resolutionDate = CarbonImmutable::parse((string) $data['resolution_date'])->startOfDay();
        $declaredDate = CarbonImmutable::parse((string) $data['declared_on'])->startOfDay();
        if ($declaredDate->lessThan($resolutionDate)) {
            throw ValidationException::withMessages(['declared_on' => 'The dividend declaration date cannot precede the General Meeting resolution.']);
        }
        $paymentDueDate = CarbonImmutable::parse((string) $data['payment_due_on'])->startOfDay();
        if (!$isHistorical && $paymentDueDate->greaterThan($resolutionDate->addMonths(4))) {
            throw ValidationException::withMessages([
                'payment_due_on' => 'Commercial Code Article 438(3): the general meeting payment date must not be later than four months after the profit-distribution resolution.',
            ]);
        }
        if (CarbonImmutable::parse((string) $data['record_date'])->startOfDay()->greaterThan($paymentDueDate)) {
            throw ValidationException::withMessages(['record_date' => 'The shareholder record date cannot be later than the dividend payment due date.']);
        }

        if (($data['allocation_method'] ?? 'pro_rata_shares') !== 'pro_rata_shares') {
            throw ValidationException::withMessages(['allocation_method' => 'This release supports pro-rata allocation by eligible shares only.']);
        }

        $entityExists = DB::table('legal_entities')
            ->where('tenant_id', $tenantId)
            ->where('id', (int) $data['legal_entity_id'])
            ->where('status', 'active')
            ->exists();
        if (!$entityExists) {
            throw ValidationException::withMessages(['legal_entity_id' => 'An active legal entity in the resolved tenant is required.']);
        }

        $replacesDistributionId = isset($data['replaces_distribution_id']) ? (int) $data['replaces_distribution_id'] : null;
        $replacementReason = trim((string) ($data['replacement_reason'] ?? ''));
        if ($replacesDistributionId !== null) {
            $replaced = DividendDistribution::query()->where('tenant_id', $tenantId)
                ->where('legal_entity_id', (int) $data['legal_entity_id'])
                ->whereKey($replacesDistributionId)->where('status', 'cancelled')->first();
            if (!$replaced || $replacementReason === ''
                || DividendDistribution::query()->where('tenant_id', $tenantId)
                    ->where('replaces_distribution_id', $replacesDistributionId)->exists()) {
                throw ValidationException::withMessages(['replaces_distribution_id' => 'A replacement must reference one cancelled distribution in the same entity and include a reason; only one replacement is permitted.']);
            }
        } elseif ($replacementReason !== '') {
            throw ValidationException::withMessages(['replacement_reason' => 'A replacement reason requires a cancelled distribution reference.']);
        }

        return DividendDistribution::query()->create([
            'tenant_id' => $tenantId,
            'legal_entity_id' => (int) $data['legal_entity_id'],
            'distribution_reference' => trim($data['distribution_reference']),
            'financial_year' => trim($data['financial_year']),
            'resolution_reference' => trim($data['resolution_reference']),
            'resolution_date' => $data['resolution_date'],
            'declared_on' => $data['declared_on'],
            'record_date' => $data['record_date'],
            'payment_due_on' => $data['payment_due_on'],
            'currency' => 'ETB',
            'declared_amount' => $amount,
            'approved_balance_sheet_reference' => trim((string) $data['approved_balance_sheet_reference']),
            'distributable_profit_amount' => $distributableProfit,
            'resolution_evidence_reference' => trim((string) $data['resolution_evidence_reference']),
            'payment_method' => trim((string) $data['payment_method']),
            'is_historical' => $isHistorical,
            'dividend_mode' => $dividendMode,
            'dividend_per_share_amount' => $dividendMode === 'automatic_per_share' ? $this->money((string) $data['dividend_per_share_amount']) : null,
            'dividend_per_share_evidence_reference' => $dividendMode === 'automatic_per_share' ? trim((string) $data['dividend_per_share_evidence_reference']) : null,
            'eligibility_date_evidence_reference' => $dividendMode === 'automatic_per_share' ? trim((string) $data['eligibility_date_evidence_reference']) : null,
            'historical_timing_exception' => $isHistorical && $paymentDueDate->greaterThan($resolutionDate->addMonths(4)),
            'historical_source_category' => $isHistorical ? (string) $data['historical_source_category'] : null,
            'historical_evidence_reference' => $isHistorical ? trim((string) $data['historical_evidence_reference']) : null,
            'historical_import_reason' => $isHistorical ? trim((string) $data['historical_import_reason']) : null,
            'historical_imported_at' => $isHistorical ? now() : null,
            'accounting_framework' => trim((string) $data['accounting_framework']),
            'replaces_distribution_id' => $replacesDistributionId,
            'replacement_reason' => $replacesDistributionId !== null ? $replacementReason : null,
            'allocation_method' => 'pro_rata_shares',
            // Legacy aggregate column retained for schema compatibility only.
            // Tax is assessed and snapshotted per shareholder below.
            'withholding_rate_bps' => 0,
            'status' => 'draft',
            'created_by' => $actorId,
        ]);
    }

    /**
     * Independent Finance officer attests that the referenced approved balance
     * sheet supports the declared distributable profit. This is an evidence
     * attestation; it does not replace external audit/legal review.
     */
    public function certifyProfit(int $tenantId, int $distributionId, int $actorId): DividendDistribution
    {
        return DB::transaction(function () use ($tenantId, $distributionId, $actorId) {
            $d = DividendDistribution::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($distributionId);
            if ($d->status !== 'draft' || (int) $d->created_by === $actorId) {
                throw ValidationException::withMessages(['distribution' => 'Only a different Finance officer may certify a draft distribution.']);
            }
            if ($d->profit_certified_by !== null || $d->profit_certified_at !== null) {
                throw new ConflictHttpException('Profit certification is immutable once recorded; correct the source evidence through a controlled cancellation and replacement.');
            }
            if (trim((string) $d->approved_balance_sheet_reference) === ''
                || trim((string) $d->resolution_evidence_reference) === ''
                || bccomp((string) $d->distributable_profit_amount, (string) $d->declared_amount, 4) < 0) {
                throw ValidationException::withMessages(['profit' => 'Approved balance-sheet, GA resolution evidence and sufficient distributable profit are required.']);
            }
            $d->forceFill([
                'profit_certified_by' => $actorId,
                'profit_certified_at' => now(),
            ])->save();
            return $d->fresh();
        });
    }

    /**
     * Independently attest the approved per-share rate. Profit certification,
     * rate approval and eligibility-date approval are separate decisions.
     */
    public function approveDividendPerShareRate(int $tenantId, int $distributionId, int $actorId): DividendDistribution
    {
        return DB::transaction(function () use ($tenantId, $distributionId, $actorId) {
            $d = DividendDistribution::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($distributionId);
            if ($d->status !== 'draft' || $d->dividend_mode !== 'automatic_per_share'
                || (int) $d->created_by === $actorId
                || $d->dividend_per_share_approved_at !== null
                || bccomp((string) $d->dividend_per_share_amount, '0.0000', 4) <= 0
                || trim((string) $d->dividend_per_share_evidence_reference) === '') {
                throw ValidationException::withMessages(['dividend_per_share_amount' => 'A positive, evidenced automatic per-share rate must be independently approved once while the distribution is draft.']);
            }

            $d->forceFill([
                'dividend_per_share_approved_by' => $actorId,
                'dividend_per_share_approved_at' => now(),
            ])->save();

            return $d->fresh();
        });
    }

    /**
     * Independently attest the eligibility/record-date basis. This is a
     * separate action and audit stamp from rate and profit certification.
     */
    public function approveEligibilityDate(int $tenantId, int $distributionId, int $actorId): DividendDistribution
    {
        return DB::transaction(function () use ($tenantId, $distributionId, $actorId) {
            $d = DividendDistribution::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($distributionId);
            if ($d->status !== 'draft' || $d->dividend_mode !== 'automatic_per_share'
                || (int) $d->created_by === $actorId
                || $d->eligibility_date_approved_at !== null
                || trim((string) $d->eligibility_date_evidence_reference) === '') {
                throw ValidationException::withMessages(['eligibility_date_evidence_reference' => 'An evidenced eligibility date must be independently approved once while the distribution is draft.']);
            }

            $d->forceFill([
                'eligibility_date_approved_by' => $actorId,
                'eligibility_date_approved_at' => now(),
            ])->save();

            return $d->fresh();
        });
    }

    /**
     * Record a recipient-specific tax decision. Every decision is independently
     * reviewed by someone other than the distribution maker.
     */
    public function assessRecipientTax(int $tenantId, int $distributionId, int $shareholderId, int $actorId, array $data): object
    {
        return DB::transaction(function () use ($tenantId, $distributionId, $shareholderId, $actorId, $data) {
            $d = DividendDistribution::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($distributionId);
            if ($d->status !== 'draft' || (int) $d->created_by === $actorId) {
                throw ValidationException::withMessages(['tax' => 'Tax assessment must be completed by an independent reviewer while the distribution is draft.']);
            }
            $shareholder = DB::table('shareholders')->where('tenant_id', $tenantId)->where('id', $shareholderId)
                ->where('is_active', true)->whereNull('deleted_at')->first(['shareholder_type']);
            if (!$shareholder) {
                throw ValidationException::withMessages(['shareholder_id' => 'The shareholder does not belong to this tenant or is inactive.']);
            }
            $actualRecipientType = in_array((string) $shareholder->shareholder_type, ['individual', 'company'], true)
                ? (string) $shareholder->shareholder_type : 'other';
            if ((string) ($data['recipient_type'] ?? '') !== $actualRecipientType) {
                throw ValidationException::withMessages(['recipient_type' => 'Recipient classification must match the verified shareholder record.']);
            }
            $rate = (int) ($data['withholding_rate_bps'] ?? -1);
            if ($rate < 0 || $rate > 10000) {
                throw ValidationException::withMessages(['withholding_rate_bps' => 'A recipient-specific withholding rate from 0 to 10000 basis points is required.']);
            }
            $treatment = (string) ($data['treatment'] ?? '');
            if (!in_array($treatment, ['statutory', 'treaty', 'exempt', 'special'], true)) {
                throw ValidationException::withMessages(['treatment' => 'A supported, explicit tax treatment is required.']);
            }
            $effectiveFrom = CarbonImmutable::parse((string) $data['effective_from'])->toDateString();
            if ($effectiveFrom > $d->payment_due_on->toDateString()) {
                throw ValidationException::withMessages(['effective_from' => 'The tax treatment must be effective no later than the scheduled dividend payment date.']);
            }
            if ($effectiveFrom >= '2025-08-07') {
                $statutoryRate = 1500;
            } elseif ($effectiveFrom < '2025-07-08') {
                $statutoryRate = 1000;
            } else {
                throw ValidationException::withMessages(['effective_from' => 'Dividend payments in the 8 July–6 August 2025 transition window require a documented tax-director determination; the system will not infer the withholding treatment.']);
            }
            if (!in_array((string) $data['tax_residency'], ['resident', 'non_resident'], true)) {
                throw ValidationException::withMessages(['tax_residency' => 'Residency must be established before tax can be assessed.']);
            }
            if ($treatment === 'statutory' && $rate !== $statutoryRate) {
                throw ValidationException::withMessages(['withholding_rate_bps' => 'The statutory dividend rate is 15% for Schedule D dividend payments on or after 7 August 2025 under Proclamation 1395/2025, and 10% before 8 July 2025; the 8 July–6 August transition window requires a documented tax-director determination.']);
            }
            if ($treatment === 'treaty' && ($rate > $statutoryRate || trim((string) ($data['evidence_reference'] ?? '')) === '')) {
                throw ValidationException::withMessages(['withholding_rate_bps' => 'A treaty rate must not exceed the domestic statutory rate and requires valid treaty/residency evidence.']);
            }
            if (($treatment === 'exempt' || $treatment === 'special') && trim((string) ($data['evidence_reference'] ?? '')) === '') {
                throw ValidationException::withMessages(['evidence_reference' => 'Exempt and special treatments require documentary evidence.']);
            }
            if ($treatment === 'exempt' && ($rate !== 0
                || (string) $data['recipient_type'] !== 'company'
                || (string) $data['tax_residency'] !== 'resident')) {
                throw ValidationException::withMessages(['withholding_rate_bps' => 'Dividend exemption requires a resident company recipient, a zero rate and evidence of the applicable group-company exemption.']);
            }
            if ($treatment === 'special' && $rate > $statutoryRate) {
                throw ValidationException::withMessages(['withholding_rate_bps' => 'A special treatment cannot exceed the statutory dividend rate without an independently documented legal basis.']);
            }
            $legalBasis = trim((string) $data['legal_basis']);
            if ($treatment === 'statutory') {
                $legalBasis = $effectiveFrom >= '2025-08-07'
                    ? ((string) $data['tax_residency'] === 'resident'
                        ? 'Federal Income Tax Proclamation 979/2016 as amended by Proclamation 1395/2025, Article 57(1); 15% dividend rate under Article 57(1); Schedule D tax collection effective 7 August 2025.'
                        : 'Federal Income Tax Proclamation 979/2016 as amended by Proclamation 1395/2025, Article 52(2)(b); non-resident dividend tax at 15%.')
                    : ((string) $data['tax_residency'] === 'resident'
                        ? 'Federal Income Tax Proclamation 979/2016, Article 55 (pre-amendment statutory dividend rate).'
                        : 'Federal Income Tax Proclamation 979/2016, Article 51(2)(b) (pre-amendment non-resident dividend rate).');
            }
            $payload = [
                'tenant_id' => $tenantId, 'distribution_id' => $distributionId, 'shareholder_id' => $shareholderId,
                'recipient_type' => (string) $data['recipient_type'], 'tax_residency' => (string) $data['tax_residency'],
                'treatment' => $treatment, 'withholding_rate_bps' => $rate,
                'legal_basis' => $legalBasis,
                'evidence_reference' => isset($data['evidence_reference']) ? trim((string) $data['evidence_reference']) : null,
                'effective_from' => (string) $data['effective_from'],
                'evidence_expires_on' => $data['evidence_expires_on'] ?? null,
                'assessed_by' => $actorId, 'assessed_at' => now(), 'updated_at' => now(),
            ];
            $existing = DB::table('finance_dividend_tax_assessments')->where('tenant_id', $tenantId)->where('distribution_id', $distributionId)->where('shareholder_id', $shareholderId)->first();
            if ($existing) {
                DB::table('finance_dividend_tax_assessments')->where('id', $existing->id)->update($payload);
                return (object) array_merge((array) $existing, $payload);
            }
            $payload['created_at'] = now();
            $id = DB::table('finance_dividend_tax_assessments')->insertGetId($payload);
            return DB::table('finance_dividend_tax_assessments')->where('id', $id)->first();
        });
    }

    /**
     * Snapshot eligible holdings from the append-only holding ledger as at the
     * approved record date. Current-state projections are deliberately not used.
     */
    public function requestShareClassWeight(
        int $tenantId,
        int $distributionId,
        int $shareClassId,
        int $actorId,
        int $weightBps,
        string $evidenceReference,
    ): object {
        if ($weightBps < 0 || $weightBps > 100000 || trim($evidenceReference) === '') {
            throw ValidationException::withMessages(['weight_bps' => 'A class weight from 0 to 10x and its GA resolution evidence are required.']);
        }
        return DB::transaction(function () use ($tenantId, $distributionId, $shareClassId, $actorId, $weightBps, $evidenceReference) {
            $d = DividendDistribution::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($distributionId);
            if ($d->status !== 'draft' || (int) $d->created_by !== $actorId || $d->items()->exists()) {
                throw ValidationException::withMessages(['distribution' => 'Only the maker may request a class weight while the distribution is an unsnapshotted draft.']);
            }
            if (!DB::table('share_classes')->where('id', $shareClassId)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['share_class_id' => 'The share class is not active.']);
            }
            $existing = DB::table('finance_dividend_share_class_weights')->where('tenant_id', $tenantId)
                ->where('distribution_id', $distributionId)->where('share_class_id', $shareClassId)->lockForUpdate()->first();
            if ($existing && $existing->status === 'approved') {
                throw new ConflictHttpException('An approved class weight is immutable for this distribution.');
            }
            $payload = [
                'weight_bps' => $weightBps, 'evidence_reference' => trim($evidenceReference),
                'status' => 'pending', 'created_by' => $actorId, 'approved_by' => null,
                'approved_at' => null, 'updated_at' => now(),
            ];
            if ($existing) {
                DB::table('finance_dividend_share_class_weights')->where('id', $existing->id)->update($payload);
                return DB::table('finance_dividend_share_class_weights')->where('id', $existing->id)->first();
            }
            $payload += ['tenant_id' => $tenantId, 'distribution_id' => $distributionId,
                'share_class_id' => $shareClassId, 'created_at' => now()];
            $id = DB::table('finance_dividend_share_class_weights')->insertGetId($payload);
            return DB::table('finance_dividend_share_class_weights')->where('id', $id)->first();
        });
    }

    public function approveShareClassWeight(int $tenantId, int $distributionId, int $weightId, int $actorId): object
    {
        return DB::transaction(function () use ($tenantId, $distributionId, $weightId, $actorId) {
            $d = DividendDistribution::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($distributionId);
            $weight = DB::table('finance_dividend_share_class_weights')->where('tenant_id', $tenantId)
                ->where('distribution_id', $distributionId)->where('id', $weightId)->lockForUpdate()->first();
            if ($d->status !== 'draft' || !$weight || $weight->status !== 'pending'
                || (int) $weight->created_by === $actorId || (int) $d->created_by === $actorId) {
                throw ValidationException::withMessages(['weight' => 'A different Finance reviewer must approve a pending class weight before snapshot creation.']);
            }
            DB::table('finance_dividend_share_class_weights')->where('tenant_id', $tenantId)->where('id', $weightId)
                ->update(['status' => 'approved', 'approved_by' => $actorId, 'approved_at' => now(), 'updated_at' => now()]);
            return DB::table('finance_dividend_share_class_weights')->where('tenant_id', $tenantId)->where('id', $weightId)->first();
        });
    }

    /**
     * Append manually evidenced 2016–2018 E.C. entitlement amounts.
     * Original gross amounts are copied to a dedicated immutable source field.
     * Unknown shares, rate and tax are intentionally stored as null.
     *
     * @param array<int,array<string,mixed>> $entries
     */
    public function recordHistoricalEntitlements(int $tenantId, int $distributionId, int $actorId, array $entries): array
    {
        if ($entries === []) {
            throw ValidationException::withMessages(['entries' => 'At least one historical shareholder entitlement is required.']);
        }

        return DB::transaction(function () use ($tenantId, $distributionId, $actorId, $entries) {
            $d = DividendDistribution::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($distributionId);
            if ($d->dividend_mode !== 'historical_manual'
                || !preg_match('/^\\s*(201[678])/', (string) $d->financial_year)
                || $d->status !== 'draft'
                || (int) $d->created_by !== $actorId
                || $d->approved_at !== null) {
                throw ValidationException::withMessages(['distribution' => 'Historical entitlements can be entered only by the maker on a draft 2016–2018 manual distribution.']);
            }

            $existingGross = (string) $d->items()->sum('gross_amount');
            $batchGross = '0.0000';
            $seen = [];
            $created = [];
            foreach ($entries as $entry) {
                $shareholderId = (int) ($entry['shareholder_id'] ?? 0);
                $gross = $this->money((string) ($entry['gross_amount'] ?? '0'));
                $sourceReference = trim((string) ($entry['source_reference'] ?? ''));
                $evidenceReference = trim((string) ($entry['evidence_reference'] ?? ''));
                if ($shareholderId < 1 || isset($seen[$shareholderId])
                    || $sourceReference === '' || $evidenceReference === ''
                    || bccomp($gross, '0.0000', 4) <= 0) {
                    throw ValidationException::withMessages(['entries' => 'Each entry requires a unique shareholder, positive gross amount, source reference and documentary evidence.']);
                }
                $seen[$shareholderId] = true;
                if (!DB::table('shareholders')->where('tenant_id', $tenantId)->where('id', $shareholderId)->exists()) {
                    throw ValidationException::withMessages(['shareholder_id' => 'Every historical entitlement shareholder must belong to the resolved tenant.']);
                }
                if ($d->items()->where('shareholder_id', $shareholderId)->exists()) {
                    throw ValidationException::withMessages(['shareholder_id' => 'A shareholder can have only one original entitlement item per annual distribution.']);
                }

                $eligibleShares = isset($entry['eligible_share_quantity']) && $entry['eligible_share_quantity'] !== ''
                    ? $this->money((string) $entry['eligible_share_quantity']) : null;
                $rate = isset($entry['dividend_per_share_rate']) && $entry['dividend_per_share_rate'] !== ''
                    ? $this->money((string) $entry['dividend_per_share_rate']) : null;
                $withholding = isset($entry['withholding_amount']) && $entry['withholding_amount'] !== ''
                    ? $this->money((string) $entry['withholding_amount']) : null;
                $net = isset($entry['net_amount']) && $entry['net_amount'] !== ''
                    ? $this->money((string) $entry['net_amount']) : null;
                if (($withholding === null) !== ($net === null)
                    || ($withholding !== null && bccomp(bcadd($withholding, $net, 4), $gross, 4) !== 0)
                    || ($eligibleShares !== null && bccomp($eligibleShares, '0.0000', 4) < 0)
                    || ($rate !== null && bccomp($rate, '0.0000', 4) < 0)) {
                    throw ValidationException::withMessages(['entries' => 'Optional tax values must be supplied together and reconcile to gross; optional shares and rate cannot be negative.']);
                }

                $batchGross = bcadd($batchGross, $gross, 4);
                $created[] = DividendDistributionItem::query()->create([
                    'tenant_id' => $tenantId,
                    'distribution_id' => $d->id,
                    'shareholder_id' => $shareholderId,
                    'eligible_share_quantity' => $eligibleShares,
                    'weighted_share_quantity' => null,
                    'gross_amount' => $gross,
                    'withholding_amount' => $withholding,
                    'net_amount' => $net,
                    'historical_original_gross_amount' => $gross,
                    'historical_dividend_per_share_rate' => $rate,
                    'historical_source_reference' => $sourceReference,
                    'historical_evidence_reference' => $evidenceReference,
                    'historical_entered_by' => $actorId,
                ]);
            }

            if (bccomp(bcadd($existingGross, $batchGross, 4), (string) $d->declared_amount, 4) > 0) {
                throw ValidationException::withMessages(['entries' => 'Historical gross entitlements cannot exceed the approved declared distribution amount.']);
            }

            return $created;
        });
    }

    /**
     * Independently approve a complete manual historical register. This records
     * entitlement approval only; actual historical payments and approved
     * adjustments are recorded separately by HistoricalDividendLifecycleService.
     * It deliberately creates no current payable, reinvestment or GL journal.
     */
    public function approveHistoricalEntitlements(int $tenantId, int $distributionId, int $actorId): DividendDistribution
    {
        return DB::transaction(function () use ($tenantId, $distributionId, $actorId) {
            $d = DividendDistribution::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($distributionId);
            if ($d->dividend_mode !== 'historical_manual' || $d->status !== 'draft'
                || (int) $d->created_by === $actorId
                || $d->profit_certified_by === null || (int) $d->profit_certified_by === $actorId) {
                throw ValidationException::withMessages(['distribution' => 'A different officer must approve the evidenced manual historical register after profit certification.']);
            }
            $items = $d->items()->lockForUpdate()->orderBy('shareholder_id')->get();
            if ($items->isEmpty() || $items->contains(fn ($item) => $item->historical_entered_by === null
                || (int) $item->historical_entered_by === $actorId
                || $item->historical_approved_at !== null)) {
                throw ConflictHttpException('The historical entitlement register is empty, previously approved, or fails maker-checker separation.');
            }
            $grossTotal = '0.0000';
            $eligibleShareTotal = '0.0000';
            $withholdingTotal = '0.0000';
            $netTotal = '0.0000';
            $allSharesKnown = true;
            $allTaxKnown = true;
            $canonical = [];
            foreach ($items as $item) {
                if (bccomp((string) $item->gross_amount, (string) $item->historical_original_gross_amount, 4) !== 0) {
                    throw new ConflictHttpException('An original manual historical gross amount was altered before approval.');
                }
                $grossTotal = bcadd($grossTotal, (string) $item->gross_amount, 4);
                if ($item->eligible_share_quantity === null) {
                    $allSharesKnown = false;
                } else {
                    $eligibleShareTotal = bcadd($eligibleShareTotal, (string) $item->eligible_share_quantity, 4);
                }
                if ($item->withholding_amount === null || $item->net_amount === null) {
                    $allTaxKnown = false;
                } else {
                    $withholdingTotal = bcadd($withholdingTotal, (string) $item->withholding_amount, 4);
                    $netTotal = bcadd($netTotal, (string) $item->net_amount, 4);
                }
                $canonical[] = [
                    (int) $item->shareholder_id, (string) $item->historical_original_gross_amount,
                    $item->eligible_share_quantity, $item->historical_dividend_per_share_rate,
                    $item->withholding_amount, $item->net_amount,
                    $item->historical_source_reference, $item->historical_evidence_reference,
                ];
            }
            if (bccomp($grossTotal, (string) $d->declared_amount, 4) !== 0) {
                throw ValidationException::withMessages(['entries' => 'The approved historical entitlement register must reconcile exactly to the declared gross amount.']);
            }
            foreach ($items as $item) {
                $item->forceFill(['historical_approved_by' => $actorId, 'historical_approved_at' => now()])->save();
            }
            $d->forceFill([
                'status' => 'historical_approved',
                'approved_by' => $actorId,
                'approved_at' => now(),
                'snapshot_row_count' => $items->count(),
                'eligible_share_quantity' => $allSharesKnown ? $eligibleShareTotal : null,
                'gross_total' => $grossTotal,
                'withholding_total' => $allTaxKnown ? $withholdingTotal : null,
                'net_total' => $allTaxKnown ? $netTotal : null,
                'snapshot_sha256' => hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR)),
                'snapshot_at' => now(),
            ])->save();

            return $d->fresh('items');
        });
    }

    public function snapshotAndCalculate(int $tenantId, int $distributionId, int $actorId): DividendDistribution
    {
        return DB::transaction(function () use ($tenantId, $distributionId, $actorId) {
            $d = DividendDistribution::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($distributionId);
            if ($d->status !== 'draft' || (int) $d->created_by !== $actorId) {
                throw new ConflictHttpException('Only the distribution maker may snapshot a draft distribution.');
            }
            if ($d->dividend_mode === 'historical_manual') {
                throw new ConflictHttpException('Manual historical entitlements are entered and approved individually; automatic snapshot calculation is disabled for this mode.');
            }
            if ($d->dividend_mode === 'automatic_per_share'
                && (bccomp((string) $d->dividend_per_share_amount, '0.0000', 4) <= 0
                    || $d->dividend_per_share_approved_at === null
                    || $d->eligibility_date_approved_at === null
                    || (int) $d->dividend_per_share_approved_by === (int) $d->created_by
                    || (int) $d->eligibility_date_approved_by === (int) $d->created_by)) {
                throw ValidationException::withMessages(['dividend_per_share_amount' => 'An independent officer must approve both the per-share rate and eligibility date before calculation.']);
            }
            if ($d->items()->exists()) {
                throw new ConflictHttpException('A distribution snapshot already exists and is immutable.');
            }

            $rows = DB::table('share_holding_entries as e')
                ->whereDate('e.occurred_at', '<=', $d->record_date->toDateString())
                ->whereNotExists(function ($query) use ($d): void {
                    $query->selectRaw('1')
                        ->from('share_holding_entries as newer')
                        ->whereColumn('newer.share_holding_id', 'e.share_holding_id')
                        ->whereDate('newer.occurred_at', '<=', $d->record_date->toDateString())
                        ->where(function ($later) {
                            $later->whereColumn('newer.occurred_at', '>', 'e.occurred_at')
                                ->orWhere(function ($tie) {
                                    $tie->whereColumn('newer.occurred_at', '=', 'e.occurred_at')
                                        ->whereColumn('newer.id', '>', 'e.id');
                                });
                        });
                })
                ->join('share_holdings as h', 'h.id', '=', 'e.share_holding_id')
                ->join('shareholders as s', 's.id', '=', 'h.shareholder_id')
                ->where('s.tenant_id', $tenantId)
                ->when($d->dividend_mode !== 'automatic_per_share', function ($query): void {
                    $query->where('s.is_active', true)->whereNull('s.deleted_at');
                })
                ->where('e.balance_after', '>', 0)
                ->select('s.id as shareholder_id', 'h.share_class_id', 'e.balance_after')
                ->orderBy('s.id')
                ->get();

            if ($rows->isEmpty()) {
                throw ValidationException::withMessages(['record_date' => 'No eligible shareholder ledger balances were found on the selected record date.']);
            }

            $classIds = $rows->pluck('share_class_id')->unique()->map(fn ($id) => (int) $id)->values();
            $classWeights = DB::table('finance_dividend_share_class_weights')
                ->where('tenant_id', $tenantId)->where('distribution_id', $d->id)
                ->whereIn('share_class_id', $classIds)->get()->keyBy('share_class_id');
            if ($d->dividend_mode !== 'automatic_per_share' && $classIds->count() > 1) {
                foreach ($classIds as $classId) {
                    $weight = $classWeights->get($classId);
                    if (!$weight || $weight->status !== 'approved' 
                        || $weight->approved_by === null || (int) $weight->approved_by === (int) $d->created_by) {
                        throw ValidationException::withMessages(['allocation_method' => 'Every share class requires an independently approved, GA-evidenced dividend weight before multi-class allocation.']);
                    }
                }
            }

            $byShareholder = [];
            $classSnapshots = [];
            $totalShares = '0.0000';
            $totalWeightedShares = '0.0000';
            foreach ($rows as $row) {
                $quantity = $this->money((string) $row->balance_after);
                $shareholderId = (int) $row->shareholder_id;
                $classId = (int) $row->share_class_id;
                $weight = $d->dividend_mode === 'automatic_per_share' ? null : $classWeights->get($classId);
                if ($weight && ($weight->status !== 'approved'
                    
                    || $weight->approved_by === null
                    || (int) $weight->approved_by === (int) $d->created_by)) {
                    throw ValidationException::withMessages(['allocation_method' => 'A configured share-class weight must be independently approved before snapshot creation.']);
                }
                $weightBps = $weight ? (int) $weight->weight_bps : 10000;
                $weightedQuantity = bcdiv(bcmul($quantity, (string) $weightBps, 8), '10000', 4);
                $byShareholder[$shareholderId] ??= ['shares' => '0.0000', 'weighted' => '0.0000'];
                $byShareholder[$shareholderId]['shares'] = bcadd($byShareholder[$shareholderId]['shares'], $quantity, 4);
                $byShareholder[$shareholderId]['weighted'] = bcadd($byShareholder[$shareholderId]['weighted'], $weightedQuantity, 4);
                $totalShares = bcadd($totalShares, $quantity, 4);
                $totalWeightedShares = bcadd($totalWeightedShares, $weightedQuantity, 4);
                $snapshotKey = $shareholderId.':'.$classId;
                if (!isset($classSnapshots[$snapshotKey])) {
                    $classSnapshots[$snapshotKey] = [
                        'tenant_id' => $tenantId, 'distribution_id' => $d->id,
                        'shareholder_id' => $shareholderId, 'share_class_id' => $classId,
                        'eligible_share_quantity' => '0.0000', 'weight_bps' => $weightBps,
                        'weighted_share_quantity' => '0.0000',
                        'created_at' => now(), 'updated_at' => now(),
                    ];
                }
                $classSnapshots[$snapshotKey]['eligible_share_quantity'] = bcadd(
                    $classSnapshots[$snapshotKey]['eligible_share_quantity'], $quantity, 4
                );
                $classSnapshots[$snapshotKey]['weighted_share_quantity'] = bcadd(
                    $classSnapshots[$snapshotKey]['weighted_share_quantity'], $weightedQuantity, 4
                );
            }
            if (bccomp($totalShares, '0.0000', 4) <= 0 || bccomp($totalWeightedShares, '0.0000', 4) <= 0) {
                throw ValidationException::withMessages(['record_date' => 'Eligible and weighted share quantities must both be positive.']);
            }

            $shareholderIds = array_keys($byShareholder);
            $grossAllocated = '0.0000';
            $items = [];
            $last = count($shareholderIds) - 1;
            foreach ($shareholderIds as $index => $shareholderId) {
                if ($d->dividend_mode === 'automatic_per_share') {
                    $gross = bcdiv(
                        bcmul((string) $d->dividend_per_share_amount, $byShareholder[$shareholderId]['shares'], 8),
                        '1',
                        4
                    );
                } else {
                    $gross = $index === $last
                        ? bcsub((string) $d->declared_amount, $grossAllocated, 4)
                        : bcdiv(bcmul((string) $d->declared_amount, $byShareholder[$shareholderId]['weighted'], 8), $totalWeightedShares, 4);
                }
                $grossAllocated = bcadd($grossAllocated, $gross, 4);
                $assessment = DB::table('finance_dividend_tax_assessments')
                    ->where('tenant_id', $tenantId)->where('distribution_id', $d->id)
                    ->where('shareholder_id', $shareholderId)
                    ->whereDate('effective_from', '<=', $d->payment_due_on->toDateString())
                    ->first();
                if (!$assessment || (int) $assessment->assessed_by === (int) $d->created_by
                    || ($assessment->evidence_expires_on !== null && $assessment->evidence_expires_on < $d->payment_due_on->toDateString())) {
                    throw ValidationException::withMessages(['tax' => 'Every eligible shareholder requires a valid, independently reviewed tax assessment effective on the scheduled payment date.']);
                }
                $taxRate = (int) $assessment->withholding_rate_bps;
                $withholding = bcdiv(bcmul($gross, (string) $taxRate, 8), '10000', 4);
                $net = bcsub($gross, $withholding, 4);
                $items[] = [
                    'tenant_id' => $tenantId,
                    'distribution_id' => $d->id,
                    'shareholder_id' => $shareholderId,
                    'eligible_share_quantity' => $byShareholder[$shareholderId]['shares'],
                    'weighted_share_quantity' => $byShareholder[$shareholderId]['weighted'],
                    'gross_amount' => $gross,
                    'withholding_amount' => $withholding,
                    'net_amount' => $net,
                    'tax_assessment_id' => $assessment->id,
                    'tax_treatment' => $assessment->treatment,
                    'tax_rate_bps' => $taxRate,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
            if ($d->dividend_mode === 'automatic_per_share'
                && bccomp($grossAllocated, (string) $d->declared_amount, 4) !== 0) {
                throw ValidationException::withMessages(['dividend_per_share_amount' => 'Per-share allocations must reconcile exactly to the approved gross distributable amount at four-decimal precision.']);
            }
            foreach ($items as $item) {
                DividendDistributionItem::query()->create($item);
            }
            foreach ($classSnapshots as $classSnapshot) {
                DB::table('finance_dividend_distribution_share_class_snapshots')->insert($classSnapshot);
            }
            $withholdingTotal = '0.0000';
            $netTotal = '0.0000';
            foreach ($items as $item) {
                $withholdingTotal = bcadd($withholdingTotal, $item['withholding_amount'], 4);
                $netTotal = bcadd($netTotal, $item['net_amount'], 4);
            }
            $canonical = array_map(static fn ($item) => [
                $item['shareholder_id'], $item['eligible_share_quantity'], $item['weighted_share_quantity'],
                $item['gross_amount'], $item['withholding_amount'], $item['net_amount'],
            ], $items);
            $d->forceFill([
                'status' => 'calculated',
                'snapshot_row_count' => count($items),
                'eligible_share_quantity' => $totalShares,
                'gross_total' => $grossAllocated,
                'withholding_total' => $withholdingTotal,
                'net_total' => $netTotal,
                'snapshot_sha256' => hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR)),
                'snapshot_at' => now(),
            ])->save();

            return $d->fresh('items');
        });
    }

    /**
     * Independent distribution approval creates and independently approves
     * each payable atomically. Payment execution remains a separate control.
     */
    public function approve(int $tenantId, int $distributionId, int $actorId): DividendDistribution
    {
        return DB::transaction(function () use ($tenantId, $distributionId, $actorId) {
            $d = DividendDistribution::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($distributionId);
            if ($d->status !== 'calculated' || (int) $d->created_by === $actorId
                || $d->profit_certified_by === null || $d->profit_certified_at === null
                || (int) $d->profit_certified_by === $actorId
                || ($d->dividend_per_share_approved_by !== null && (int) $d->dividend_per_share_approved_by === $actorId)
                || ($d->eligibility_date_approved_by !== null && (int) $d->eligibility_date_approved_by === $actorId)) {
                throw ValidationException::withMessages(['distribution' => 'A calculated distribution must be approved by an officer other than its maker.']);
            }
            $items = $d->items()->lockForUpdate()->orderBy('shareholder_id')->get();
            if ($items->count() !== (int) $d->snapshot_row_count || $items->isEmpty()
                || $items->contains(fn ($item) => $item->tax_assessment_id === null || $item->tax_rate_bps === null)) {
                throw new ConflictHttpException('The immutable distribution snapshot is incomplete.');
            }
            $taxReviewByApprover = DB::table('finance_dividend_tax_assessments')
                ->where('tenant_id', $tenantId)->where('distribution_id', $d->id)
                ->where('assessed_by', $actorId)->exists();
            if ($taxReviewByApprover) {
                throw ValidationException::withMessages(['tax' => 'The distribution approver cannot also be the recipient tax assessor.']);
            }
            $grossTotal = '0.0000';
            $netTotal = '0.0000';
            $withholdingTotal = '0.0000';
            foreach ($items as $item) {
                $grossTotal = bcadd($grossTotal, (string) $item->gross_amount, 4);
                $netTotal = bcadd($netTotal, (string) $item->net_amount, 4);
                $withholdingTotal = bcadd($withholdingTotal, (string) $item->withholding_amount, 4);
                if (bccomp((string) $item->net_amount, '0.0000', 4) > 0) {
                    $payable = $this->payables->createDividendPayable(
                        $tenantId, (int) $d->legal_entity_id, (int) $item->shareholder_id,
                        (string) $d->distribution_reference, $d->declared_on->toDateString(),
                        $d->payment_due_on->toDateString(), (string) $item->net_amount, (int) $d->created_by
                    );
                    $this->payables->approveDividendPayable(
                        $tenantId, (int) $payable->id, $actorId,
                        'GA distribution '.$d->resolution_reference
                    );
                    $item->forceFill(['payable_id' => $payable->id])->save();
                }
            }
            if (bccomp($grossTotal, (string) $d->declared_amount, 4) !== 0
                || bccomp(bcadd($netTotal, $withholdingTotal, 4), $grossTotal, 4) !== 0) {
                throw new ConflictHttpException('Dividend allocation totals do not reconcile to the approved gross distribution.');
            }
            $journal = $this->payables->accrueDividendDistribution(
                $tenantId, (int) $d->legal_entity_id, (int) $d->id,
                (string) $d->distribution_reference, $d->declared_on->toDateString(),
                $grossTotal, $netTotal, $withholdingTotal, $actorId
            );
            foreach ($items as $item) {
                DB::table('finance_dividend_tax_assessments')
                    ->where('tenant_id', $tenantId)->where('distribution_id', $d->id)
                    ->where('shareholder_id', $item->shareholder_id)
                    ->update([
                        'tax_certificate_number' => 'ARNA-DIV-TAX-'.$d->id.'-'.$item->shareholder_id,
                        'certificate_issued_at' => now(),
                        'certificate_status' => 'issued',
                        'updated_at' => now(),
                    ]);
            }
            $d->forceFill([
                'status' => 'approved',
                'approved_by' => $actorId,
                'approved_at' => now(),
                'accrual_journal_reference' => (string) $journal->journal_number,
                'withholding_journal_reference' => bccomp($withholdingTotal, '0.0000', 4) > 0 ? (string) $journal->journal_number : null,
            ])->save();
            return $d->fresh('items');
        });
    }

    /**
     * Apply Commercial Code Article 438(4) through a controlled cancellation.
     * A posted accrual is reversed; any distribution with actual cash payments
     * or penalty offsets is blocked because it requires a separately approved
     * recovery/refund process rather than silently undoing shareholder rights.
     */
    public function cancel(int $tenantId, int $distributionId, int $actorId, string $reason): DividendDistribution
    {
        return DB::transaction(function () use ($tenantId, $distributionId, $actorId, $reason) {
            $d = DividendDistribution::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($distributionId);
            if (!in_array($d->status, ['draft', 'calculated', 'approved'], true)
                || (int) $d->created_by === $actorId
                || ($d->approved_by !== null && (int) $d->approved_by === $actorId)
                || trim($reason) === ''
                || today()->greaterThan($d->payment_due_on)) {
                throw ValidationException::withMessages(['distribution' => 'Cancellation requires a reason, an independent officer and an unexpired Article 438(3) payment period.']);
            }

            $reversal = null;
            if ($d->status === 'approved') {
                // Serialize cancellation with reinvestment posting. Both paths lock
                // the distribution first, then payable rows, then reinvestment rows.
                $payables = DB::table('finance_shareholder_dividend_payables')
                    ->where('tenant_id', $tenantId)->where('legal_entity_id', $d->legal_entity_id)
                    ->where('distribution_reference', $d->distribution_reference)
                    ->orderBy('id')->lockForUpdate()->get([
                        'id', 'cash_paid_amount', 'penalty_offset_amount', 'reinvested_amount',
                    ]);
                $reinvestments = DB::table('finance_dividend_reinvestments')
                    ->where('tenant_id', $tenantId)->where('distribution_id', $d->id)
                    ->orderBy('id')->lockForUpdate()->get([
                        'id', 'status', 'applied_amount', 'buyer_holding_entry_id',
                        'seller_holding_entry_id', 'journal_reference',
                        'seller_settlement_status', 'seller_journal_reference',
                    ]);
                $paid = DB::table('finance_dividend_payment_batch_items as i')
                    ->join('finance_dividend_payment_batches as b', function ($join) {
                        $join->on('b.id', '=', 'i.batch_id')->on('b.tenant_id', '=', 'i.tenant_id');
                    })
                    ->where('b.tenant_id', $tenantId)->where('b.distribution_id', $d->id)
                    ->where('i.status', 'paid')->exists();
                $settledPayableValue = $payables->contains(fn ($payable) =>
                    bccomp((string) $payable->cash_paid_amount, '0.0000', 4) > 0
                    || bccomp((string) $payable->penalty_offset_amount, '0.0000', 4) > 0
                    || bccomp((string) ($payable->reinvested_amount ?? '0.0000'), '0.0000', 4) > 0
                );
                $hasReinvestmentLifecycle = $reinvestments->contains(fn ($row) =>
                    in_array((string) $row->status, ['pending', 'approved', 'posted'], true)
                    || bccomp((string) $row->applied_amount, '0.0000', 4) > 0
                    || $row->buyer_holding_entry_id !== null
                    || $row->seller_holding_entry_id !== null
                    || trim((string) ($row->journal_reference ?? '')) !== ''
                    || trim((string) ($row->seller_journal_reference ?? '')) !== ''
                    || !in_array((string) ($row->seller_settlement_status ?? 'not_applicable'), ['not_applicable', 'cancelled'], true)
                );
                if ($paid || $settledPayableValue || $hasReinvestmentLifecycle) {
                    throw new ConflictHttpException('This distribution has reserved or settled shareholder value, including reinvestment lifecycle activity. Use a controlled reversal/recovery workflow; cancellation cannot erase creditor, subscription, holding or journal effects.');
                }
                if (trim((string) $d->accrual_journal_reference) === '') {
                    throw new ConflictHttpException('The approved distribution has no traceable accrual journal to reverse.');
                }
                $reversal = $this->payables->reverseDividendAccrual(
                    $tenantId, (int) $d->legal_entity_id, (int) $d->id,
                    (string) $d->accrual_journal_reference, today()->toDateString(),
                    trim($reason), $actorId
                );
                DB::table('finance_dividend_tax_assessments')
                    ->where('tenant_id', $tenantId)->where('distribution_id', $d->id)
                    ->update(['certificate_status' => 'revoked', 'updated_at' => now()]);
                DB::table('finance_shareholder_dividend_payables')
                    ->where('tenant_id', $tenantId)->where('legal_entity_id', $d->legal_entity_id)
                    ->where('distribution_reference', $d->distribution_reference)
                    ->whereIn('status', ['draft', 'approved', 'payable'])
                    ->update(['status' => 'void', 'updated_at' => now()]);

                $batchIds = DB::table('finance_dividend_payment_batches')->where('tenant_id', $tenantId)
                    ->where('distribution_id', $d->id)->pluck('id');
                if ($batchIds->isNotEmpty()) {
                    DB::table('finance_dividend_payment_batch_items')->where('tenant_id', $tenantId)
                        ->whereIn('batch_id', $batchIds)->whereIn('status', ['pending', 'failed'])
                        ->update(['status' => 'cancelled', 'updated_at' => now()]);
                    DB::table('finance_dividend_payment_batches')->where('tenant_id', $tenantId)
                        ->whereIn('id', $batchIds)->update(['status' => 'cancelled', 'updated_at' => now()]);
                    foreach ($batchIds as $batchId) {
                        DB::table('finance_dividend_payment_events')->insert([
                            'tenant_id' => $tenantId, 'batch_id' => $batchId, 'actor_id' => $actorId,
                            'action' => 'batch.cancelled', 'payload' => json_encode(['reason' => trim($reason)], JSON_THROW_ON_ERROR),
                            'occurred_at' => now(),
                        ]);
                    }
                }
            }

            $d->forceFill([
                'status' => 'cancelled',
                'cancelled_by' => $actorId,
                'cancelled_at' => now(),
                'cancellation_reason' => trim($reason),
                'reversal_journal_reference' => $reversal?->journal_number,
            ])->save();

            return $d->fresh('items');
        });
    }

    private function money(string $value): string
    {
        $value = trim($value);
        if (!preg_match('/^\d{1,16}(?:\.\d{1,4})?$/', $value)) {
            throw ValidationException::withMessages(['amount' => 'Amounts and quantities must be non-negative decimal strings with at most four decimal places.']);
        }
        return bcadd($value, '0', 4);
    }
}
