<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Domains\Finance\Services\HistoricalDividendLifecycleService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;

final class HistoricalDividendLifecycleController extends Controller
{
    public function __construct(
        private readonly TenantContextService $tenantContext,
        private readonly HistoricalDividendLifecycleService $historicalDividends,
    ) {
    }

    private function tenantId(): int
    {
        $id = $this->tenantContext->getTenantId();
        abort_if($id === null, 403, 'A resolved tenant context is required.');
        return (int) $id;
    }

    public function payments(int $distributionId, int $itemId): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->historicalDividends->listPayments($this->tenantId(), $distributionId, $itemId),
        ]);
    }

    public function summary(int $distributionId, int $itemId): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->historicalDividends->summary($this->tenantId(), $distributionId, $itemId),
        ]);
    }

    public function recordPayment(Request $request, int $distributionId, int $itemId): JsonResponse
    {
        $data = $request->validate([
            'payment_reference' => ['required', 'string', 'min:2', 'max:200'],
            'source_reference' => ['required', 'string', 'min:2', 'max:200'],
            'evidence_reference' => ['required', 'string', 'min:3', 'max:500'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'payment_method' => ['required', 'in:bank_transfer,account_payee_cheque,account_payee_bank_draft,nbe_authorized_payment,cash,other'],
        ]);

        $payment = $this->historicalDividends->recordPayment(
            $this->tenantId(),
            $distributionId,
            $itemId,
            (int) $request->user()->getAuthIdentifier(),
            $data,
        );

        return response()->json(['success' => true, 'data' => $payment], 201);
    }

    public function approvePayment(Request $request, int $paymentId): JsonResponse
    {
        $payment = $this->historicalDividends->approvePayment(
            $this->tenantId(),
            $paymentId,
            (int) $request->user()->getAuthIdentifier(),
        );

        return response()->json(['success' => true, 'data' => $payment]);
    }

    public function rejectPayment(Request $request, int $paymentId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $payment = $this->historicalDividends->rejectPayment(
            $this->tenantId(),
            $paymentId,
            (int) $request->user()->getAuthIdentifier(),
            $data['reason'],
        );

        return response()->json(['success' => true, 'data' => $payment]);
    }

    public function adjustments(int $distributionId, int $itemId): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->historicalDividends->listAdjustments($this->tenantId(), $distributionId, $itemId),
        ]);
    }

    public function recordAdjustment(Request $request, int $distributionId, int $itemId): JsonResponse
    {
        $data = $request->validate([
            'gross_delta' => ['required', 'numeric', 'decimal:0,4'],
            'withholding_delta' => ['sometimes', 'nullable', 'numeric', 'decimal:0,4'],
            'net_delta' => ['sometimes', 'nullable', 'numeric', 'decimal:0,4'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'source_reference' => ['required', 'string', 'min:2', 'max:200'],
            'evidence_reference' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $adjustment = $this->historicalDividends->recordAdjustment(
            $this->tenantId(),
            $distributionId,
            $itemId,
            (int) $request->user()->getAuthIdentifier(),
            $data,
        );

        return response()->json(['success' => true, 'data' => $adjustment], 201);
    }

    public function approveAdjustment(Request $request, int $adjustmentId): JsonResponse
    {
        $adjustment = $this->historicalDividends->approveAdjustment(
            $this->tenantId(),
            $adjustmentId,
            (int) $request->user()->getAuthIdentifier(),
        );

        return response()->json(['success' => true, 'data' => $adjustment]);
    }

    public function rejectAdjustment(Request $request, int $adjustmentId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $adjustment = $this->historicalDividends->rejectAdjustment(
            $this->tenantId(),
            $adjustmentId,
            (int) $request->user()->getAuthIdentifier(),
            $data['reason'],
        );

        return response()->json(['success' => true, 'data' => $adjustment]);
    }
}
