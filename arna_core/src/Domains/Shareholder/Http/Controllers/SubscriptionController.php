<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareSubscription;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\SubscriptionService;

final class SubscriptionController
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = (int) arna_tenant_id();
        abort_if($tenantId <= 0, 400, 'A validated tenant context is required.');

        $subscriptions = ShareSubscription::query()
            ->with(['shareholder', 'shareClass'])
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->integer('per_page', 25), 1), 100));

        return response()->json([
            'success' => true,
            'data' => $subscriptions->getCollection()->map(self::present(...))->values(),
            'meta' => [
                'current_page' => $subscriptions->currentPage(),
                'per_page' => $subscriptions->perPage(),
                'total' => $subscriptions->total(),
                'last_page' => $subscriptions->lastPage(),
            ],
        ]);
    }

    public function store(Request $request, SubscriptionService $subscriptions): JsonResponse
    {
        $tenantId = (int) arna_tenant_id();
        abort_if($tenantId <= 0, 400, 'A validated tenant context is required.');
        $data = $request->validate([
            'shareholder_id' => ['required', 'integer', 'min:1'],
            'share_class_id' => ['required', 'integer', 'min:1'],
            'requested_quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);

        $key = $request->header('Idempotency-Key');
        if ($key !== null && (strlen($key) > 128 || trim($key) === '')) {
            abort(422, 'Idempotency-Key must contain 1 to 128 non-whitespace characters.');
        }

        $subscription = $subscriptions->createDraft(
            $tenantId,
            $request->user(),
            (int) $data['shareholder_id'],
            (int) $data['share_class_id'],
            (int) $data['requested_quantity'],
            $key,
        );

        return response()->json(['success' => true, 'data' => self::present($subscription)], 201);
    }

    public function show(int $subscription, SubscriptionService $subscriptions): JsonResponse
    {
        $tenantId = (int) arna_tenant_id();
        abort_if($tenantId <= 0, 400, 'A validated tenant context is required.');

        return response()->json([
            'success' => true,
            'data' => self::present($subscriptions->findForTenant($tenantId, $subscription)),
        ]);
    }

    public function submit(Request $request, int $subscription, SubscriptionService $subscriptions): JsonResponse
    {
        return $this->respond($subscriptions->submit((int) arna_tenant_id(), $subscription, $request->user()));
    }

    public function accept(Request $request, int $subscription, SubscriptionService $subscriptions): JsonResponse
    {
        return $this->respond($subscriptions->accept((int) arna_tenant_id(), $subscription, $request->user()));
    }

    public function reject(Request $request, int $subscription, SubscriptionService $subscriptions): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:500']]);
        return $this->respond($subscriptions->reject((int) arna_tenant_id(), $subscription, $request->user(), $data['reason']));
    }

    public function withdraw(Request $request, int $subscription, SubscriptionService $subscriptions): JsonResponse
    {
        return $this->respond($subscriptions->withdraw((int) arna_tenant_id(), $subscription, $request->user()));
    }

    private function respond(ShareSubscription $subscription): JsonResponse
    {
        return response()->json(['success' => true, 'data' => self::present($subscription)]);
    }

    private static function present(ShareSubscription $subscription): array
    {
        return [
            'id' => $subscription->id,
            'public_id' => $subscription->public_id,
            'tenant_id' => $subscription->tenant_id,
            'shareholder_id' => $subscription->shareholder_id,
            'share_class_id' => $subscription->share_class_id,
            'requested_quantity' => $subscription->requested_quantity,
            'nominal_value' => $subscription->nominal_value,
            'currency' => $subscription->currency,
            'capital_amount' => $subscription->capital_amount,
            'service_fee_rate' => $subscription->service_fee_rate,
            'service_fee_amount' => $subscription->service_fee_amount,
            'registration_fee_amount' => $subscription->registration_fee_amount,
            'total_amount' => $subscription->total_amount,
            'pricing_policy_version' => $subscription->pricing_policy_version,
            'pricing_snapshot' => $subscription->pricing_snapshot,
            'status' => $subscription->status,
            'submitted_at' => $subscription->submitted_at?->toISOString(),
            'submitted_by' => $subscription->submitted_by,
            'reviewed_at' => $subscription->reviewed_at?->toISOString(),
            'withdrawn_at' => $subscription->withdrawn_at?->toISOString(),
            'withdrawn_by' => $subscription->withdrawn_by,
            'reviewed_by' => $subscription->reviewed_by,
            'review_reason' => $subscription->review_reason,
            'events' => $subscription->relationLoaded('events')
                ? $subscription->events->map(static fn ($event): array => [
                    'sequence' => $event->sequence,
                    'event_type' => $event->event_type,
                    'from_status' => $event->from_status,
                    'to_status' => $event->to_status,
                    'actor_user_id' => $event->actor_user_id,
                    'reason' => $event->reason,
                    'metadata' => $event->metadata,
                    'occurred_at' => $event->occurred_at?->toISOString(),
                ])->values()
                : null,
            'created_at' => $subscription->created_at?->toISOString(),
            'updated_at' => $subscription->updated_at?->toISOString(),
        ];
    }
}
