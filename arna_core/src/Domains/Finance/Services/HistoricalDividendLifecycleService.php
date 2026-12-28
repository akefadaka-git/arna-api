<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class HistoricalDividendLifecycleService
{
    public function summary(int $tenantId, int $distributionId, int $itemId): array
    {
        $item = $this->approvedHistoricalItem($tenantId, $distributionId, $itemId);
        $adjustments = DB::table('finance_historical_dividend_entitlement_adjustments')
            ->where('tenant_id', $tenantId)
            ->where('distribution_item_id', $itemId)
            ->where('status', 'approved')
            ->get();

        $gross = $this->effectiveGross($tenantId, $item);
        $withholding = $item->withholding_amount === null ? null : bcadd((string) $item->withholding_amount, '0', 4);
        $net = $item->net_amount === null ? null : bcadd((string) $item->net_amount, '0', 4);

        foreach ($adjustments as $adjustment) {
            $withholding = $withholding === null || $adjustment->withholding_delta === null
                ? null
                : bcadd($withholding, (string) $adjustment->withholding_delta, 4);
            $net = $net === null || $adjustment->net_delta === null
                ? null
                : bcadd($net, (string) $adjustment->net_delta, 4);
        }

        $approvedPayments = (string) DB::table('finance_historical_dividend_payments')
            ->where('tenant_id', $tenantId)->where('distribution_item_id', $itemId)
            ->where('status', 'approved')->sum('amount');
        $pendingPayments = (string) DB::table('finance_historical_dividend_payments')
            ->where('tenant_id', $tenantId)->where('distribution_item_id', $itemId)
            ->where('status', 'pending')->sum('amount');

        return [
            'source_entitlement' => [
                'gross_amount' => $item->historical_original_gross_amount === null
                    ? null
                    : bcadd((string) $item->historical_original_gross_amount, '0', 4),
                'withholding_amount' => $item->withholding_amount === null ? null : bcadd((string) $item->withholding_amount, '0', 4),
                'net_amount' => $item->net_amount === null ? null : bcadd((string) $item->net_amount, '0', 4),
            ],
            'effective_entitlement' => [
                'gross_amount' => $gross,
                'withholding_amount' => $withholding,
                'net_amount' => $net,
            ],
            'adjustments' => [
                'approved_count' => $adjustments->count(),
                'pending_count' => DB::table('finance_historical_dividend_entitlement_adjustments')
                    ->where('tenant_id', $tenantId)->where('distribution_item_id', $itemId)
                    ->where('status', 'pending')->count(),
            ],
            'payments' => [
                'approved_amount' => $approvedPayments,
                'pending_amount' => $pendingPayments,
                'outstanding_amount' => $net === null
                    ? null
                    : bcsub(bcsub($net, $approvedPayments, 4), $pendingPayments, 4),
                'gross_upper_bound_outstanding' => $net === null && $gross !== null
                    ? bcsub(bcsub($gross, $approvedPayments, 4), $pendingPayments, 4)
                    : null,
                'entitlement_status' => $net !== null
                    ? 'net_bounded'
                    : ($gross !== null ? 'gross_upper_bound_only' : 'unknown'),
            ],
        ];
    }

    public function listPayments(int $tenantId, int $distributionId, int $itemId): array
    {
        $this->approvedHistoricalItem($tenantId, $distributionId, $itemId);

        return DB::table('finance_historical_dividend_payments')
            ->where('tenant_id', $tenantId)
            ->where('distribution_id', $distributionId)
            ->where('distribution_item_id', $itemId)
            ->orderBy('paid_on')
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function listAdjustments(int $tenantId, int $distributionId, int $itemId): array
    {
        $this->approvedHistoricalItem($tenantId, $distributionId, $itemId);

        return DB::table('finance_historical_dividend_entitlement_adjustments')
            ->where('tenant_id', $tenantId)
            ->where('distribution_id', $distributionId)
            ->where('distribution_item_id', $itemId)
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function recordPayment(int $tenantId, int $distributionId, int $itemId, int $actorId, array $data): object
    {
        return DB::transaction(function () use ($tenantId, $distributionId, $itemId, $actorId, $data) {
            [$distribution, $item] = $this->lockApprovedHistoricalItem($tenantId, $distributionId, $itemId);

            $reference = trim((string) ($data['payment_reference'] ?? ''));
            $sourceReference = trim((string) ($data['source_reference'] ?? ''));
            $evidenceReference = trim((string) ($data['evidence_reference'] ?? ''));
            $amount = $this->positiveMoney((string) ($data['amount'] ?? '0'));
            $paymentMethod = trim((string) ($data['payment_method'] ?? ''));
            $paidOn = trim((string) ($data['paid_on'] ?? ''));

            if (!in_array($paymentMethod, [
                'bank_transfer',
                'account_payee_cheque',
                'account_payee_bank_draft',
                'nbe_authorized_payment',
                'cash',
                'other',
            ], true)) {
                throw ValidationException::withMessages(['payment_method' => 'Choose a supported historical payment instrument.']);
            }
            $paidDate = $paidOn === '' ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn);
            $dateErrors = \DateTimeImmutable::getLastErrors();
            if ($paidDate === false
                || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
                || $paidDate->format('Y-m-d') !== $paidOn
                || $paidOn > today()->toDateString()) {
                throw ValidationException::withMessages(['paid_on' => 'The actual historical payment date must be a valid date and cannot be in the future.']);
            }

            if ($reference === '' || $sourceReference === '' || $evidenceReference === '') {
                throw ValidationException::withMessages(['payment' => 'Payment reference, approved/source reference and supporting evidence are mandatory.']);
            }

            $duplicate = DB::table('finance_historical_dividend_payments')
                ->where('tenant_id', $tenantId)
                ->where('distribution_item_id', $itemId)
                ->where('payment_reference', $reference)
                ->exists();
            if ($duplicate) {
                throw new ConflictHttpException('This payment reference has already been recorded for the shareholder entitlement.');
            }

            $effectiveNet = $this->effectiveNet($tenantId, $item);
            $effectiveGross = $this->effectiveGross($tenantId, $item);
            $paymentCeiling = $effectiveNet ?? $effectiveGross;
            if ($paymentCeiling === null) {
                throw ValidationException::withMessages(['amount' => 'Both gross and net entitlement amounts are unknown; a payment cannot be recorded until a source-supported amount is approved.']);
            }
            $reserved = (string) DB::table('finance_historical_dividend_payments')
                ->where('tenant_id', $tenantId)
                ->where('distribution_item_id', $itemId)
                ->whereIn('status', ['pending', 'approved'])
                ->sum('amount');
            $remainingCeiling = bcsub($paymentCeiling, $reserved, 4);
            if (bccomp($remainingCeiling, $amount, 4) < 0) {
                throw ValidationException::withMessages([
                    'amount' => $effectiveNet === null
                        ? 'The payment exceeds the historical gross upper bound while net entitlement is unknown.'
                        : 'The payment exceeds the remaining approved historical net entitlement.',
                ]);
            }
            $outstandingNetAtRecord = $effectiveNet === null ? null : $remainingCeiling;

            $id = DB::table('finance_historical_dividend_payments')->insertGetId([
                'tenant_id' => $tenantId,
                'legal_entity_id' => (int) $distribution->legal_entity_id,
                'distribution_id' => $distributionId,
                'distribution_item_id' => $itemId,
                'shareholder_id' => (int) $item->shareholder_id,
                'payment_reference' => $reference,
                'source_reference' => $sourceReference,
                'evidence_reference' => $evidenceReference,
                'paid_on' => $paidOn,
                'amount' => $amount,
                'entitlement_net_at_record' => $effectiveNet,
                'outstanding_net_at_record' => $outstandingNetAtRecord,
                'currency' => (string) $distribution->currency,
                'payment_method' => $paymentMethod,
                'status' => 'pending',
                'reconciliation_status' => $effectiveNet === null ? 'gross_upper_bound' : 'entitlement_bounded',
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->event($tenantId, 'payment', $id, $actorId, 'payment.recorded', [
                'distribution_id' => $distributionId,
                'distribution_item_id' => $itemId,
                'shareholder_id' => (int) $item->shareholder_id,
                'amount' => $amount,
                'paid_on' => $paidOn,
                'payment_reference' => $reference,
                'entitlement_known' => $effectiveNet !== null,
            ]);

            return DB::table('finance_historical_dividend_payments')->where('tenant_id', $tenantId)->where('id', $id)->first();
        });
    }

    public function approvePayment(int $tenantId, int $paymentId, int $actorId): object
    {
        return DB::transaction(function () use ($tenantId, $paymentId, $actorId) {
            $payment = DB::table('finance_historical_dividend_payments')
                ->where('tenant_id', $tenantId)->where('id', $paymentId)->lockForUpdate()->first();
            if (!$payment || $payment->status !== 'pending' || (int) $payment->created_by === $actorId) {
                throw ValidationException::withMessages(['payment' => 'A different Finance officer must approve a pending historical payment.']);
            }

            [, $item] = $this->lockApprovedHistoricalItem(
                $tenantId,
                (int) $payment->distribution_id,
                (int) $payment->distribution_item_id,
            );
            $effectiveNet = $this->effectiveNet($tenantId, $item);
            $effectiveGross = $this->effectiveGross($tenantId, $item);
            $paymentCeiling = $effectiveNet ?? $effectiveGross;
            if ($paymentCeiling === null) {
                throw new ConflictHttpException('The historical entitlement has no known gross or net payment ceiling.');
            }
            $reserved = (string) DB::table('finance_historical_dividend_payments')
                ->where('tenant_id', $tenantId)
                ->where('distribution_item_id', $payment->distribution_item_id)
                ->whereIn('status', ['pending', 'approved'])
                ->where('id', '!=', $paymentId)
                ->sum('amount');
            if (bccomp(bcadd($reserved, (string) $payment->amount, 4), $paymentCeiling, 4) > 0) {
                throw new ConflictHttpException($effectiveNet === null
                    ? 'The historical entitlement changed; this payment would exceed the approved gross upper bound.'
                    : 'The historical entitlement changed; this payment would exceed the remaining approved net amount.');
            }

            DB::table('finance_historical_dividend_payments')->where('tenant_id', $tenantId)->where('id', $paymentId)
                ->update([
                    'status' => 'approved',
                    'approved_by' => $actorId,
                    'approved_at' => now(),
                    'reviewed_by' => $actorId,
                    'reviewed_at' => now(),
                    'reconciliation_status' => $effectiveNet === null ? 'gross_upper_bound' : 'entitlement_bounded',
                    'updated_at' => now(),
                ]);

            $this->event($tenantId, 'payment', $paymentId, $actorId, 'payment.approved', [
                'amount' => (string) $payment->amount,
                'payment_reference' => (string) $payment->payment_reference,
            ]);

            return DB::table('finance_historical_dividend_payments')->where('tenant_id', $tenantId)->where('id', $paymentId)->first();
        });
    }

    public function rejectPayment(int $tenantId, int $paymentId, int $actorId, string $reason): object
    {
        return DB::transaction(function () use ($tenantId, $paymentId, $actorId, $reason) {
            $payment = DB::table('finance_historical_dividend_payments')
                ->where('tenant_id', $tenantId)->where('id', $paymentId)->lockForUpdate()->first();
            if (!$payment || $payment->status !== 'pending' || (int) $payment->created_by === $actorId || trim($reason) === '') {
                throw ValidationException::withMessages(['payment' => 'A different officer must reject a pending historical payment with a reason.']);
            }

            DB::table('finance_historical_dividend_payments')->where('tenant_id', $tenantId)->where('id', $paymentId)
                ->update(['status' => 'rejected', 'reviewed_by' => $actorId, 'reviewed_at' => now(),
                    'decision_reason' => trim($reason), 'updated_at' => now()]);
            $this->event($tenantId, 'payment', $paymentId, $actorId, 'payment.rejected', ['reason' => trim($reason)]);

            return DB::table('finance_historical_dividend_payments')->where('tenant_id', $tenantId)->where('id', $paymentId)->first();
        });
    }

    public function recordAdjustment(int $tenantId, int $distributionId, int $itemId, int $actorId, array $data): object
    {
        return DB::transaction(function () use ($tenantId, $distributionId, $itemId, $actorId, $data) {
            [, $item] = $this->lockApprovedHistoricalItem($tenantId, $distributionId, $itemId);
            if ($item->gross_amount === null) {
                throw ValidationException::withMessages(['adjustment' => 'A gross adjustment requires a known original gross source amount; unknown source values must remain NULL.']);
            }
            $grossDelta = $this->signedMoney((string) ($data['gross_delta'] ?? '0'));
            if (bccomp($grossDelta, '0.0000', 4) === 0) {
                throw ValidationException::withMessages(['gross_delta' => 'An adjustment must change the original gross entitlement.']);
            }

            $withholdingDelta = isset($data['withholding_delta']) && $data['withholding_delta'] !== ''
                ? $this->signedMoney((string) $data['withholding_delta']) : null;
            $netDelta = isset($data['net_delta']) && $data['net_delta'] !== ''
                ? $this->signedMoney((string) $data['net_delta']) : null;

            if (($item->withholding_amount === null) !== ($withholdingDelta === null)
                || ($item->net_amount === null) !== ($netDelta === null)) {
                throw ValidationException::withMessages(['adjustment' => 'Each tax adjustment must remain NULL when its corresponding original tax amount is unknown; known components may be adjusted independently.']);
            }

            if ($withholdingDelta !== null && $netDelta !== null
                && bccomp(bcadd($withholdingDelta, $netDelta, 4), $grossDelta, 4) !== 0) {
                throw ValidationException::withMessages(['adjustment' => 'When both tax adjustments are known, gross adjustment must equal withholding adjustment plus net adjustment.']);
            }

            $reason = trim((string) ($data['reason'] ?? ''));
            $sourceReference = trim((string) ($data['source_reference'] ?? ''));
            $evidenceReference = trim((string) ($data['evidence_reference'] ?? ''));
            if ($reason === '' || $sourceReference === '' || $evidenceReference === '') {
                throw ValidationException::withMessages(['adjustment' => 'Reason, approved/source reference and supporting evidence are mandatory.']);
            }

            $id = DB::table('finance_historical_dividend_entitlement_adjustments')->insertGetId([
                'tenant_id' => $tenantId,
                'distribution_id' => $distributionId,
                'distribution_item_id' => $itemId,
                'shareholder_id' => (int) $item->shareholder_id,
                'gross_delta' => $grossDelta,
                'withholding_delta' => $withholdingDelta,
                'net_delta' => $netDelta,
                'reason' => $reason,
                'source_reference' => $sourceReference,
                'evidence_reference' => $evidenceReference,
                'status' => 'pending',
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->event($tenantId, 'adjustment', $id, $actorId, 'adjustment.recorded', [
                'distribution_id' => $distributionId,
                'distribution_item_id' => $itemId,
                'shareholder_id' => (int) $item->shareholder_id,
                'gross_delta' => $grossDelta,
                'withholding_delta' => $withholdingDelta,
                'net_delta' => $netDelta,
                'source_reference' => $sourceReference,
            ]);

            return DB::table('finance_historical_dividend_entitlement_adjustments')->where('tenant_id', $tenantId)->where('id', $id)->first();
        });
    }

    public function approveAdjustment(int $tenantId, int $adjustmentId, int $actorId): object
    {
        return DB::transaction(function () use ($tenantId, $adjustmentId, $actorId) {
            $adjustment = DB::table('finance_historical_dividend_entitlement_adjustments')
                ->where('tenant_id', $tenantId)->where('id', $adjustmentId)->lockForUpdate()->first();
            if (!$adjustment || $adjustment->status !== 'pending' || (int) $adjustment->created_by === $actorId) {
                throw ValidationException::withMessages(['adjustment' => 'A different Finance officer must approve a pending historical entitlement adjustment.']);
            }

            [, $item] = $this->lockApprovedHistoricalItem(
                $tenantId,
                (int) $adjustment->distribution_id,
                (int) $adjustment->distribution_item_id,
            );

            $approved = DB::table('finance_historical_dividend_entitlement_adjustments')
                ->where('tenant_id', $tenantId)
                ->where('distribution_item_id', $adjustment->distribution_item_id)
                ->where('status', 'approved')
                ->get();

            if ($item->gross_amount === null) {
                throw new ConflictHttpException('A historical adjustment cannot calculate an after-balance while the original gross source amount is unknown.');
            }
            $beforeGross = bcadd((string) $item->gross_amount, '0', 4);
            $beforeWithholding = $item->withholding_amount === null ? null : bcadd((string) $item->withholding_amount, '0', 4);
            $beforeNet = $item->net_amount === null ? null : bcadd((string) $item->net_amount, '0', 4);

            foreach ($approved as $entry) {
                $beforeGross = bcadd($beforeGross, (string) $entry->gross_delta, 4);
                $beforeWithholding = $beforeWithholding === null || $entry->withholding_delta === null
                    ? null
                    : bcadd($beforeWithholding, (string) $entry->withholding_delta, 4);
                $beforeNet = $beforeNet === null || $entry->net_delta === null
                    ? null
                    : bcadd($beforeNet, (string) $entry->net_delta, 4);
            }

            $afterGross = bcadd($beforeGross, (string) $adjustment->gross_delta, 4);
            $afterWithholding = $beforeWithholding === null || $adjustment->withholding_delta === null
                ? null
                : bcadd($beforeWithholding, (string) $adjustment->withholding_delta, 4);
            $afterNet = $beforeNet === null || $adjustment->net_delta === null
                ? null
                : bcadd($beforeNet, (string) $adjustment->net_delta, 4);

            if (bccomp($afterGross, '0.0000', 4) < 0
                || ($afterWithholding !== null && bccomp($afterWithholding, '0.0000', 4) < 0)
                || ($afterNet !== null && bccomp($afterNet, '0.0000', 4) < 0)
                || ($afterWithholding !== null && $afterNet !== null
                    && bccomp(bcadd($afterWithholding, $afterNet, 4), $afterGross, 4) !== 0)) {
                throw ValidationException::withMessages(['adjustment' => 'The approved adjustment would create a negative or unreconciled entitlement balance.']);
            }

            $payments = (string) DB::table('finance_historical_dividend_payments')
                ->where('tenant_id', $tenantId)
                ->where('distribution_item_id', $adjustment->distribution_item_id)
                ->whereIn('status', ['pending', 'approved'])
                ->sum('amount');
            $paymentCeiling = $afterNet ?? $afterGross;
            if (bccomp($payments, $paymentCeiling, 4) > 0) {
                throw new ConflictHttpException($afterNet === null
                    ? 'The adjustment would reduce the known gross upper bound below already recorded payments while net entitlement is unknown.'
                    : 'The adjustment would reduce the approved net entitlement below already recorded payments.');
            }

            DB::table('finance_historical_dividend_entitlement_adjustments')->where('tenant_id', $tenantId)->where('id', $adjustmentId)
                ->update([
                    'status' => 'approved',
                    'approved_by' => $actorId,
                    'approved_at' => now(),
                    'reviewed_by' => $actorId,
                    'reviewed_at' => now(),
                    'before_gross_amount' => $beforeGross,
                    'after_gross_amount' => $afterGross,
                    'before_withholding_amount' => $beforeWithholding,
                    'after_withholding_amount' => $afterWithholding,
                    'before_net_amount' => $beforeNet,
                    'after_net_amount' => $afterNet,
                    'updated_at' => now(),
                ]);

            $this->event($tenantId, 'adjustment', $adjustmentId, $actorId, 'adjustment.approved', [
                'gross_delta' => (string) $adjustment->gross_delta,
                'withholding_delta' => $adjustment->withholding_delta,
                'net_delta' => $adjustment->net_delta,
            ]);

            return DB::table('finance_historical_dividend_entitlement_adjustments')->where('tenant_id', $tenantId)->where('id', $adjustmentId)->first();
        });
    }

    public function rejectAdjustment(int $tenantId, int $adjustmentId, int $actorId, string $reason): object
    {
        return DB::transaction(function () use ($tenantId, $adjustmentId, $actorId, $reason) {
            $adjustment = DB::table('finance_historical_dividend_entitlement_adjustments')
                ->where('tenant_id', $tenantId)->where('id', $adjustmentId)->lockForUpdate()->first();
            if (!$adjustment || $adjustment->status !== 'pending' || (int) $adjustment->created_by === $actorId || trim($reason) === '') {
                throw ValidationException::withMessages(['adjustment' => 'A different officer must reject a pending historical adjustment with a reason.']);
            }

            DB::table('finance_historical_dividend_entitlement_adjustments')->where('tenant_id', $tenantId)->where('id', $adjustmentId)
                ->update(['status' => 'rejected', 'reviewed_by' => $actorId, 'reviewed_at' => now(),
                    'decision_reason' => trim($reason), 'updated_at' => now()]);
            $this->event($tenantId, 'adjustment', $adjustmentId, $actorId, 'adjustment.rejected', ['reason' => trim($reason)]);

            return DB::table('finance_historical_dividend_entitlement_adjustments')->where('tenant_id', $tenantId)->where('id', $adjustmentId)->first();
        });
    }

    private function approvedHistoricalItem(int $tenantId, int $distributionId, int $itemId): object
    {
        $distribution = DB::table('finance_dividend_distributions')->where('tenant_id', $tenantId)
            ->where('id', $distributionId)
            ->where('is_historical', true)
            ->where('dividend_mode', 'historical_manual')
            ->where('payment_method', 'reinvestment_only')
            ->where('status', 'historical_approved')->first();
        if ($distribution === null) {
            throw (new ModelNotFoundException())->setModel('finance_dividend_distributions', [$distributionId]);
        }
        if (!preg_match('/^\\s*(2016|2017|2018)(?:\\b|$)/', (string) $distribution->financial_year)) {
            throw ValidationException::withMessages(['distribution' => 'Historical payments and adjustments are restricted to approved 2016–2018 E.C. manual distributions.']);
        }

        $item = DB::table('finance_dividend_distribution_items')->where('tenant_id', $tenantId)
            ->where('distribution_id', $distributionId)->where('id', $itemId)
            ->whereNotNull('historical_approved_at')->first();

        if (!$distribution || !$item) {
            throw ValidationException::withMessages(['distribution' => 'Only approved historical manual entitlements can receive payment or adjustment records.']);
        }

        return $item;
    }

    /** @return array{0:object,1:object} */
    private function lockApprovedHistoricalItem(int $tenantId, int $distributionId, int $itemId): array
    {
        $distribution = DB::table('finance_dividend_distributions')->where('tenant_id', $tenantId)
            ->where('id', $distributionId)->lockForUpdate()->first();
        $item = DB::table('finance_dividend_distribution_items')->where('tenant_id', $tenantId)
            ->where('distribution_id', $distributionId)->where('id', $itemId)->lockForUpdate()->first();

        if (!$distribution) {
            throw (new ModelNotFoundException())->setModel('finance_dividend_distributions', [$distributionId]);
        }
        if (!$distribution->is_historical
            || $distribution->dividend_mode !== 'historical_manual'
            || $distribution->payment_method !== 'reinvestment_only'
            || !preg_match('/^\\s*(2016|2017|2018)(?:\\b|$)/', (string) $distribution->financial_year)
            || $distribution->status !== 'historical_approved' || !$item || $item->historical_approved_at === null) {
            throw ValidationException::withMessages(['distribution' => 'Only approved historical manual entitlements can receive payment or adjustment records.']);
        }

        return [$distribution, $item];
    }

    private function effectiveGross(int $tenantId, object $item): ?string
    {
        if ($item->gross_amount === null) {
            return null;
        }
        $gross = bcadd((string) $item->gross_amount, '0', 4);
        $adjustments = DB::table('finance_historical_dividend_entitlement_adjustments')
            ->where('tenant_id', $tenantId)
            ->where('distribution_item_id', $item->id)
            ->where('status', 'approved')
            ->get();

        foreach ($adjustments as $adjustment) {
            $gross = bcadd($gross, (string) $adjustment->gross_delta, 4);
        }

        return $gross;
    }

    private function effectiveNet(int $tenantId, object $item): ?string
    {
        if ($item->net_amount === null) {
            return null;
        }

        $net = bcadd((string) $item->net_amount, '0', 4);
        $adjustments = DB::table('finance_historical_dividend_entitlement_adjustments')
            ->where('tenant_id', $tenantId)
            ->where('distribution_item_id', $item->id)
            ->where('status', 'approved')
            ->get();

        foreach ($adjustments as $adjustment) {
            if ($adjustment->net_delta === null) {
                return null;
            }
            $net = bcadd($net, (string) $adjustment->net_delta, 4);
        }

        return $net;
    }

    private function event(int $tenantId, string $subjectType, int $subjectId, int $actorId, string $action, array $payload): void
    {
        DB::table('finance_historical_dividend_lifecycle_events')->insert([
            'tenant_id' => $tenantId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'actor_id' => $actorId,
            'action' => $action,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
        ]);
    }

    private function positiveMoney(string $value): string
    {
        $money = $this->signedMoney($value);
        if (bccomp($money, '0.0000', 4) <= 0) {
            throw ValidationException::withMessages(['amount' => 'A historical payment amount must be greater than zero.']);
        }
        return $money;
    }

    private function signedMoney(string $value): string
    {
        $value = trim($value);
        if (!preg_match('/^-?\d{1,16}(?:\.\d{1,4})?$/', $value)) {
            throw ValidationException::withMessages(['amount' => 'Amounts must use at most four fractional digits.']);
        }

        $negative = str_starts_with($value, '-');
        $unsigned = $negative ? substr($value, 1) : $value;
        [$whole, $fraction] = array_pad(explode('.', $unsigned, 2), 2, '');
        $normalized = (ltrim($whole, '0') === '' ? '0' : ltrim($whole, '0'))
            . '.' . str_pad($fraction, 4, '0');

        return $negative && bccomp($normalized, '0.0000', 4) !== 0 ? '-'.$normalized : $normalized;
    }
}
