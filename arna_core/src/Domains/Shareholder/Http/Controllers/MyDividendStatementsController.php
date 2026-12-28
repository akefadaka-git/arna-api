<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;

final class MyDividendStatementsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = arna_tenant_id();
        abort_if($tenantId === null, 403, 'A resolved tenant context is required.');
        $userId = (int) $request->user()->getAuthIdentifier();

        $linkedShareholders = Shareholder::query()
            ->where('tenant_id', (int) $tenantId)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($userId): void {
                $query->where('user_id', $userId)
                    ->orWhere('representative_user_id', $userId);
            })
            ->get();

        $authorizedIds = $linkedShareholders
            ->filter(static fn (Shareholder $shareholder): bool => Gate::forUser($request->user())->allows('view', $shareholder))
            ->map(static fn (Shareholder $shareholder): int => (int) $shareholder->getKey())
            ->values()
            ->all();

        return $this->respond(
            $request,
            $this->baseQuery((int) $tenantId)->whereIn('s.id', $authorizedIds)
        );
    }

    public function forShareholder(Request $request, int $shareholder): JsonResponse
    {
        $tenantId = arna_tenant_id();
        abort_if($tenantId === null, 403, 'A resolved tenant context is required.');

        $exists = DB::table('shareholders')
            ->where('tenant_id', (int) $tenantId)
            ->where('id', $shareholder)
            ->whereNull('deleted_at')
            ->exists();
        abort_unless($exists, 404, 'The shareholder was not found in the resolved tenant.');

        return $this->respond(
            $request,
            $this->baseQuery((int) $tenantId)->where('s.id', $shareholder)
        );
    }

    private function baseQuery(int $tenantId)
    {
        return DB::table('finance_dividend_distribution_items as i')
            ->join('finance_dividend_distributions as d', function ($join) {
                $join->on('d.id', '=', 'i.distribution_id')
                    ->on('d.tenant_id', '=', 'i.tenant_id');
            })
            ->join('shareholders as s', function ($join) {
                $join->on('s.id', '=', 'i.shareholder_id')
                    ->on('s.tenant_id', '=', 'i.tenant_id');
            })
            ->leftJoin('finance_shareholder_dividend_payables as p', function ($join) {
                $join->on('p.id', '=', 'i.payable_id')
                    ->on('p.tenant_id', '=', 'i.tenant_id');
            })
            ->leftJoin('finance_dividend_tax_assessments as t', function ($join) {
                $join->on('t.id', '=', 'i.tax_assessment_id')
                    ->on('t.tenant_id', '=', 'i.tenant_id')
                    ->on('t.distribution_id', '=', 'i.distribution_id')
                    ->on('t.shareholder_id', '=', 'i.shareholder_id');
            })
            ->where('i.tenant_id', $tenantId)
            ->whereNull('s.deleted_at')
            ->whereIn('d.status', ['approved', 'posted', 'partially_paid', 'paid', 'historical_approved'])
            ->select([
                'i.id', 'i.shareholder_id', 'd.dividend_mode', 'd.is_historical', 'd.payment_method', 'd.financial_year', 'd.distribution_reference',
                'd.resolution_reference', 'd.declared_on', 'd.payment_due_on',
                'd.currency', 'i.eligible_share_quantity', 'i.gross_amount',
                'i.withholding_amount', 'i.net_amount', 'i.historical_source_reference', 'i.historical_evidence_reference', 'i.historical_import_reason', 'i.historical_approved_at', 'p.cash_paid_amount',
                'p.penalty_offset_amount', 'p.wallet_credited_amount', 'p.status as payable_status',
                'i.tax_rate_bps', 'i.tax_treatment', 't.legal_basis as tax_legal_basis',
                't.tax_certificate_number', 't.certificate_issued_at', 't.certificate_status',
            ])
            ->selectRaw("(SELECT COALESCE(SUM(r.applied_amount), 0) FROM finance_dividend_reinvestments r WHERE r.tenant_id = i.tenant_id AND r.distribution_item_id = i.id AND r.status = 'posted') AS reinvested_amount")
            ->selectRaw("(SELECT COALESCE(SUM(r.share_quantity), 0) FROM finance_dividend_reinvestments r WHERE r.tenant_id = i.tenant_id AND r.distribution_item_id = i.id AND r.status = 'posted' AND r.share_quantity IS NOT NULL) AS reinvested_share_quantity")
            ->selectRaw("(SELECT COALESCE(SUM(r.applied_amount), 0) FROM finance_dividend_reinvestments r WHERE r.tenant_id = i.tenant_id AND r.distribution_item_id = i.id AND r.status = 'posted' AND r.settlement_type = 'subscription_balance') AS subscription_balance_applied_amount")
            ->selectRaw("(SELECT COALESCE(SUM(r.unapplied_amount), 0) FROM finance_dividend_reinvestments r WHERE r.tenant_id = i.tenant_id AND r.distribution_item_id = i.id AND r.status = 'posted') AS reinvestment_unapplied_amount")
            ->selectRaw("(SELECT COALESCE(SUM(hp.amount), 0) FROM finance_historical_dividend_payments hp WHERE hp.tenant_id = i.tenant_id AND hp.distribution_item_id = i.id AND hp.status = 'approved') AS historical_paid_amount")
            ->selectRaw("CASE WHEN EXISTS (SELECT 1 FROM finance_historical_dividend_entitlement_adjustments ha WHERE ha.tenant_id = i.tenant_id AND ha.distribution_item_id = i.id AND ha.status = 'approved' AND ha.net_delta IS NULL) THEN NULL ELSE (SELECT COALESCE(SUM(ha.net_delta), 0) FROM finance_historical_dividend_entitlement_adjustments ha WHERE ha.tenant_id = i.tenant_id AND ha.distribution_item_id = i.id AND ha.status = 'approved') END AS historical_adjustment_net_amount")
            ->selectRaw("(SELECT COALESCE(SUM(ha.gross_delta), 0) FROM finance_historical_dividend_entitlement_adjustments ha WHERE ha.tenant_id = i.tenant_id AND ha.distribution_item_id = i.id AND ha.status = 'approved') AS historical_adjustment_gross_amount")
            ->selectRaw("CASE WHEN d.is_historical = 1 AND i.gross_amount IS NOT NULL AND (i.net_amount IS NULL OR EXISTS (SELECT 1 FROM finance_historical_dividend_entitlement_adjustments ha WHERE ha.tenant_id = i.tenant_id AND ha.distribution_item_id = i.id AND ha.status = 'approved' AND ha.net_delta IS NULL)) THEN CASE WHEN i.gross_amount + (SELECT COALESCE(SUM(ha.gross_delta), 0) FROM finance_historical_dividend_entitlement_adjustments ha WHERE ha.tenant_id = i.tenant_id AND ha.distribution_item_id = i.id AND ha.status = 'approved') - (SELECT COALESCE(SUM(hp.amount), 0) FROM finance_historical_dividend_payments hp WHERE hp.tenant_id = i.tenant_id AND hp.distribution_item_id = i.id AND hp.status = 'approved') > 0 THEN i.gross_amount + (SELECT COALESCE(SUM(ha.gross_delta), 0) FROM finance_historical_dividend_entitlement_adjustments ha WHERE ha.tenant_id = i.tenant_id AND ha.distribution_item_id = i.id AND ha.status = 'approved') - (SELECT COALESCE(SUM(hp.amount), 0) FROM finance_historical_dividend_payments hp WHERE hp.tenant_id = i.tenant_id AND hp.distribution_item_id = i.id AND hp.status = 'approved') ELSE 0 END ELSE NULL END AS historical_gross_upper_bound_outstanding")
            ->selectRaw("CASE WHEN d.is_historical = 1 THEN CASE WHEN i.net_amount IS NULL OR EXISTS (SELECT 1 FROM finance_historical_dividend_entitlement_adjustments ha WHERE ha.tenant_id = i.tenant_id AND ha.distribution_item_id = i.id AND ha.status = 'approved' AND ha.net_delta IS NULL) THEN NULL WHEN i.net_amount + (SELECT COALESCE(SUM(ha.net_delta), 0) FROM finance_historical_dividend_entitlement_adjustments ha WHERE ha.tenant_id = i.tenant_id AND ha.distribution_item_id = i.id AND ha.status = 'approved') - (SELECT COALESCE(SUM(hp.amount), 0) FROM finance_historical_dividend_payments hp WHERE hp.tenant_id = i.tenant_id AND hp.distribution_item_id = i.id AND hp.status = 'approved') > 0 THEN i.net_amount + (SELECT COALESCE(SUM(ha.net_delta), 0) FROM finance_historical_dividend_entitlement_adjustments ha WHERE ha.tenant_id = i.tenant_id AND ha.distribution_item_id = i.id AND ha.status = 'approved') - (SELECT COALESCE(SUM(hp.amount), 0) FROM finance_historical_dividend_payments hp WHERE hp.tenant_id = i.tenant_id AND hp.distribution_item_id = i.id AND hp.status = 'approved') ELSE 0 END ELSE COALESCE(p.net_payable_amount - p.cash_paid_amount - p.penalty_offset_amount - p.reinvested_amount - p.wallet_credited_amount, 0) END AS remaining_payable_amount")
            ->orderByDesc('d.declared_on');
    }

    private function respond(Request $request, $query): JsonResponse
    {
        $paginator = $query->paginate(min(max($request->integer('per_page', 25), 1), 100));

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

}
