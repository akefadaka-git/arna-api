<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Notifications\Services\NotificationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Domains\Finance\Services\DividendPaymentService;
use MaaleArna\Arna\Core\Domains\Finance\Services\DividendWalletSettlementService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;

final class DividendPaymentController extends Controller
{
    public function __construct(
        private readonly TenantContextService $tenantContext,
        private readonly DividendPaymentService $payments,
        private readonly DividendWalletSettlementService $walletSettlements,
        private readonly NotificationService $notifications,
    ) {}

    private function tenantId(): int
    {
        $id = $this->tenantContext->getTenantId();
        abort_if($id === null, 403, 'A resolved tenant context is required.');
        return (int) $id;
    }

    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $query = DB::table('finance_dividend_payment_batches')
            ->where('tenant_id', $tenantId);
        foreach (['legal_entity_id', 'distribution_id', 'status', 'reconciliation_status'] as $field) {
            if ($request->filled($field)) $query->where($field, $request->input($field));
        }
        $rows = $query->orderByDesc('id')->paginate(min(max($request->integer('per_page', 25), 1), 100));
        $ids = collect($rows->items())->pluck('id')->all();
        $items = DB::table('finance_dividend_payment_batch_items')->where('tenant_id', $tenantId)
            ->whereIn('batch_id', $ids)->orderBy('id')->get()->groupBy('batch_id');
        $data = collect($rows->items())->map(function ($batch) use ($items) {
            $batch->items = $items->get($batch->id, collect())->values();
            return $batch;
        });
        return response()->json([
            'success' => true, 'data' => $data,
            'meta' => ['current_page' => $rows->currentPage(), 'per_page' => $rows->perPage(),
                'total' => $rows->total(), 'last_page' => $rows->lastPage()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'legal_entity_id' => ['required', 'integer', 'min:1'],
            'distribution_id' => ['required', 'integer', 'min:1'],
            'batch_reference' => ['required', 'string', 'max:100'],
            'payable_ids' => ['required', 'array', 'min:1', 'max:500'],
            'payable_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ]);
        $batch = $this->payments->createBatch(
            $this->tenantId(), (int) $data['legal_entity_id'], (int) $data['distribution_id'],
            (int) $request->user()->getAuthIdentifier(), $data['batch_reference'], $data['payable_ids']
        );
        return response()->json(['success' => true, 'data' => $batch], 201);
    }

    public function approve(Request $request, int $batchId): JsonResponse
    {
        $batch = $this->payments->approveBatch($this->tenantId(), $batchId, (int) $request->user()->getAuthIdentifier());
        return response()->json(['success' => true, 'data' => $batch]);
    }

    public function cancel(Request $request, int $batchId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $batch = $this->payments->cancelBatch(
            $this->tenantId(), $batchId, (int) $request->user()->getAuthIdentifier(), $data['reason']
        );
        return response()->json(['success' => true, 'data' => $batch]);
    }

    public function confirm(Request $request, int $batchId, int $itemId): JsonResponse
    {
        $data = $request->validate([
            'bank_reference' => ['required', 'string', 'max:200'],
            'evidence_reference' => ['required', 'string', 'max:500'],
            'paid_on' => ['required', 'date'],
        ]);
        $tenantId = $this->tenantId();
        $result = $this->payments->confirmPayment(
            $tenantId, $batchId, $itemId, (int) $request->user()->getAuthIdentifier(),
            $data['bank_reference'], $data['evidence_reference'], $data['paid_on']
        );
        if (($result['status'] ?? null) === 'paid' && !($result['idempotent_replay'] ?? false)) {
            $this->notifyDividendPaymentRecipient($tenantId, $batchId, $itemId);
        }
        return response()->json(['success' => true, 'data' => $result]);
    }

    public function fail(Request $request, int $batchId, int $itemId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $item = $this->payments->failPayment(
            $this->tenantId(), $batchId, $itemId, (int) $request->user()->getAuthIdentifier(), $data['reason']
        );
        return response()->json(['success' => true, 'data' => $item]);
    }

    public function reconcile(Request $request, int $batchId): JsonResponse
    {
        $data = $request->validate([
            'statement_reference' => ['required', 'string', 'max:200'],
            'statement_amount' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
        ]);
        $batch = $this->payments->reconcileBatch(
            $this->tenantId(), $batchId, (int) $request->user()->getAuthIdentifier(),
            $data['statement_reference'], (string) $data['statement_amount']
        );
        return response()->json(['success' => true, 'data' => $batch]);
    }

    public function walletSettlements(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $query = DB::table('finance_dividend_wallet_settlements')->where('tenant_id', $tenantId);
        foreach (['legal_entity_id', 'distribution_id', 'payable_id', 'shareholder_id', 'status'] as $field) {
            if ($request->filled($field)) $query->where($field, $request->input($field));
        }
        $rows = $query->orderByDesc('id')->paginate(min(max($request->integer('per_page', 25), 1), 100));

        return response()->json([
            'success' => true,
            'data' => $rows->items(),
            'meta' => ['current_page' => $rows->currentPage(), 'per_page' => $rows->perPage(),
                'total' => $rows->total(), 'last_page' => $rows->lastPage()],
        ]);
    }

    public function settleToWallet(Request $request, int $payableId): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.0001', 'decimal:0,4'],
            'effective_date' => ['required', 'date'],
            'settlement_reference' => ['required', 'string', 'max:150'],
            'evidence_reference' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['required', 'string', 'max:128'],
        ]);
        $tenantId = $this->tenantId();
        $result = $this->walletSettlements->settle(
            $tenantId, $payableId, (int) $request->user()->getAuthIdentifier(),
            (string) $data['amount'], $data['effective_date'],
            $data['settlement_reference'], $data['evidence_reference'], $data['idempotency_key'],
        );
        if (!($result['idempotent_replay'] ?? false)) {
            $this->notifyDividendWalletRecipient($tenantId, (int) $result['settlement_id']);
        }

        return response()->json(['success' => true, 'data' => $result], 201);
    }

    public function reverseWalletSettlement(Request $request, int $settlementId): JsonResponse
    {
        $data = $request->validate([
            'effective_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $result = $this->walletSettlements->reverse(
            $this->tenantId(), $settlementId,
            (int) $request->user()->getAuthIdentifier(),
            $data['effective_date'], $data['reason'],
        );

        return response()->json(['success' => true, 'data' => $result]);
    }

    private function notifyDividendWalletRecipient(int $tenantId, int $settlementId): void
    {
        $settlement = DB::table('finance_dividend_wallet_settlements')
            ->where('tenant_id', $tenantId)->where('id', $settlementId)->first();
        if (!$settlement) return;
        $userId = DB::table('shareholders')->where('tenant_id', $tenantId)
            ->where('id', (int) $settlement->shareholder_id)->value('user_id');
        if ($userId === null) return;
        $tenant = Tenant::query()->find($tenantId);
        $recipient = User::query()->find((int) $userId);
        if ($tenant === null || $recipient === null) return;

        try {
            $this->notifications->publish($tenant, [$recipient], [
                'event_key' => 'finance.dividend.wallet.credited',
                'category' => 'finance',
                'priority' => 'normal',
                'action_route_name' => 'portal-my-dividends',
                'title' => ['am' => 'የትርፍ ድርሻ ወደ ዋሌት ገብቷል', 'en' => 'Dividend credited to Wallet'],
                'body' => [
                    'am' => 'የተፈቀደው የትርፍ ድርሻ ወደ ዋሌትዎ ገብቷል።',
                    'en' => 'Your approved dividend has been credited to your Wallet.',
                ],
                'resource_ref' => ['shareholder_id' => (int) $settlement->shareholder_id, 'wallet_settlement_id' => $settlementId],
                'dedupe_key' => 'dividend-wallet-credited:'.$tenantId.':'.$settlementId,
            ]);
        } catch (\\Throwable $exception) {
            Log::warning('Dividend Wallet notification could not be published.', [
                'tenant_id' => $tenantId, 'wallet_settlement_id' => $settlementId,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    private function notifyDividendPaymentRecipient(int $tenantId, int $batchId, int $itemId): void
    {
        $shareholderId = DB::table('finance_dividend_payment_batch_items')
            ->where('tenant_id', $tenantId)->where('batch_id', $batchId)->where('id', $itemId)
            ->value('shareholder_id');
        if ($shareholderId === null) return;

        $userId = DB::table('shareholders')->where('tenant_id', $tenantId)
            ->where('id', (int) $shareholderId)->value('user_id');
        if ($userId === null) return;

        $tenant = Tenant::query()->find($tenantId);
        $recipient = User::query()->find((int) $userId);
        if ($tenant === null || $recipient === null) return;

        try {
            $this->notifications->publish($tenant, [$recipient], [
                'event_key' => 'finance.dividend.payment.confirmed',
                'category' => 'finance',
                'priority' => 'normal',
                'action_route_name' => 'portal-my-dividends',
                'title' => ['am' => 'የትርፍ ድርሻ ክፍያ ተረጋግጧል', 'en' => 'Dividend payment confirmed'],
                'body' => [
                    'am' => 'የትርፍ ድርሻ ክፍያዎ ተፈጽሞ በሂሳብ መዝገብ ተመዝግቧል።',
                    'en' => 'Your dividend payment has been confirmed and recorded.',
                ],
                'resource_ref' => ['shareholder_id' => (int) $shareholderId, 'payment_batch_id' => $batchId, 'payment_item_id' => $itemId],
                'dedupe_key' => 'dividend-payment-confirmed:'.$tenantId.':'.$batchId.':'.$itemId,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Dividend payment notification could not be published.', [
                'tenant_id' => $tenantId, 'payment_batch_id' => $batchId,
                'payment_item_id' => $itemId, 'exception' => $exception->getMessage(),
            ]);
        }
    }

}
