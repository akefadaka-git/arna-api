<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareClass;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareSubscription;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareSubscriptionEvent;

final class SubscriptionService
{
    private const POLICY_VERSION = 'D10-SUBSCRIPTION-PRICING-1.0';
    private const SERVICE_FEE_RATE = '0.0500';
    private const FOUNDER_REGISTRATION_FEE = '100.0000';

    public function createDraft(
        int $tenantId,
        User $actor,
        int $shareholderId,
        int $shareClassId,
        int $quantity,
        ?string $idempotencyKey = null,
    ): ShareSubscription {
        if ($quantity < 1) {
            throw ValidationException::withMessages(['requested_quantity' => 'At least one whole share is required.']);
        }

        $requestHash = null;

        try {
            return DB::transaction(function () use (
                $tenantId,
                $actor,
                $shareholderId,
                $shareClassId,
                $quantity,
                $idempotencyKey,
                &$requestHash,
            ): ShareSubscription {
                $shareholder = Shareholder::query()
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->whereKey($shareholderId)
                    ->lockForUpdate()
                    ->first();

                if ($shareholder === null) {
                    throw ValidationException::withMessages(['shareholder_id' => 'The active shareholder was not found in this tenant.']);
                }

                $shareClass = ShareClass::query()
                    ->where('is_active', true)
                    ->whereKey($shareClassId)
                    ->first();

                if ($shareClass === null || bccomp((string) $shareClass->par_value, '0', 4) <= 0) {
                    throw ValidationException::withMessages(['share_class_id' => 'An active share class with a positive nominal value is required.']);
                }

                $capital = bcmul((string) $quantity, (string) $shareClass->par_value, 4);
                $serviceFee = bcmul($capital, self::SERVICE_FEE_RATE, 4);
                $registrationFee = $shareClass->code === (string) config('shareholder.share_classes.founder_code', 'FOUNDERS')
                    ? self::FOUNDER_REGISTRATION_FEE
                    : '0.0000';
                $total = bcadd(bcadd($capital, $serviceFee, 4), $registrationFee, 4);
                $snapshot = [
                    'policy_version' => self::POLICY_VERSION,
                    'share_class_code' => $shareClass->code,
                    'requested_quantity' => $quantity,
                    'nominal_value' => (string) $shareClass->par_value,
                    'currency' => (string) $shareClass->currency,
                    'capital_amount' => $capital,
                    'service_fee_rate' => self::SERVICE_FEE_RATE,
                    'service_fee_amount' => $serviceFee,
                    'registration_fee_amount' => $registrationFee,
                    'total_amount' => $total,
                    'registration_fee_rule' => 'FOUNDERS=ETB100; other classes=0',
                ];
                $requestHash = hash('sha256', json_encode([
                    'tenant_id' => $tenantId,
                    'shareholder_id' => $shareholderId,
                    'share_class_id' => $shareClassId,
                    'requested_quantity' => $quantity,
                    'pricing_snapshot' => $snapshot,
                ], JSON_THROW_ON_ERROR));

                if ($idempotencyKey !== null) {
                    $existing = ShareSubscription::query()
                        ->where('tenant_id', $tenantId)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing !== null) {
                        return $this->resolveIdempotentReplay($existing, $requestHash);
                    }
                }

                $subscription = ShareSubscription::create([
                    'tenant_id' => $tenantId,
                    'shareholder_id' => $shareholderId,
                    'share_class_id' => $shareClassId,
                    'public_id' => (string) Str::uuid(),
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'requested_quantity' => $quantity,
                    'nominal_value' => (string) $shareClass->par_value,
                    'currency' => (string) $shareClass->currency,
                    'capital_amount' => $capital,
                    'service_fee_rate' => self::SERVICE_FEE_RATE,
                    'service_fee_amount' => $serviceFee,
                    'registration_fee_amount' => $registrationFee,
                    'total_amount' => $total,
                    'pricing_policy_version' => self::POLICY_VERSION,
                    'pricing_snapshot' => $snapshot,
                    'status' => 'draft',
                    'created_by' => (int) $actor->getKey(),
                ]);

                $this->recordEvent($subscription, 'created', null, 'draft', $actor, null, [
                    'pricing_policy_version' => self::POLICY_VERSION,
                    'request_hash' => $requestHash,
                ]);

                return $subscription->refresh();
            }, 3);
        } catch (QueryException $exception) {
            // A concurrent request may win the tenant/idempotency unique key
            // after our initial lookup. Only recover that specific constraint;
            // unrelated FK, NOT NULL, or other unique violations must surface.
            if (
                $idempotencyKey === null
                || $requestHash === null
                || !$this->isIdempotencyKeyViolation($exception)
            ) {
                throw $exception;
            }

            $existing = ShareSubscription::query()
                ->where('tenant_id', $tenantId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            return $this->resolveIdempotentReplay($existing, $requestHash);
        }
    }

    private function isIdempotencyKeyViolation(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'share_subscriptions_idempotency_unique')
            || str_contains($message, 'share_subscriptions.tenant_id, share_subscriptions.idempotency_key')
            || str_contains($message, 'share_subscriptions.tenant_id,share_subscriptions.idempotency_key');
    }

    private function resolveIdempotentReplay(ShareSubscription $existing, string $requestHash): ShareSubscription
    {
        if (!hash_equals((string) $existing->request_hash, $requestHash)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This idempotency key was already used for a different subscription request.',
            ]);
        }

        return $existing;
    }

    public function findForTenant(int $tenantId, int $subscriptionId): ShareSubscription
    {
        return ShareSubscription::query()
            ->with(['shareholder', 'shareClass', 'events.actor'])
            ->where('tenant_id', $tenantId)
            ->whereKey($subscriptionId)
            ->firstOrFail();
    }

    public function submit(int $tenantId, int $subscriptionId, User $actor): ShareSubscription
    {
        return $this->transition($tenantId, $subscriptionId, ['draft'], function (ShareSubscription $subscription) use ($actor): void {
            $subscription->status = 'submitted';
            $subscription->submitted_at = now();
            $subscription->submitted_by = $actor->getKey();
        }, $actor, 'submitted');
    }

    public function accept(int $tenantId, int $subscriptionId, User $actor): ShareSubscription
    {
        return $this->transition($tenantId, $subscriptionId, ['submitted'], function (ShareSubscription $subscription) use ($actor): void {
            $subscription->status = 'accepted';
            $subscription->reviewed_by = $actor->getKey();
            $subscription->reviewed_at = now();
            $subscription->review_reason = null;
        }, $actor, 'accepted');
    }

    public function reject(int $tenantId, int $subscriptionId, User $actor, string $reason): ShareSubscription
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required to reject a subscription.']);
        }

        $reason = trim($reason);

        return $this->transition($tenantId, $subscriptionId, ['submitted'], function (ShareSubscription $subscription) use ($actor, $reason): void {
            $subscription->status = 'rejected';
            $subscription->reviewed_by = $actor->getKey();
            $subscription->reviewed_at = now();
            $subscription->review_reason = $reason;
        }, $actor, 'rejected', $reason);
    }

    public function withdraw(int $tenantId, int $subscriptionId, User $actor): ShareSubscription
    {
        return $this->transition($tenantId, $subscriptionId, ['draft', 'submitted'], function (ShareSubscription $subscription) use ($actor): void {
            if ((int) $subscription->created_by !== (int) $actor->getKey()) {
                throw ValidationException::withMessages(['subscription' => 'Only the creating user may withdraw this subscription.']);
            }

            $subscription->status = 'withdrawn';
            $subscription->withdrawn_by = $actor->getKey();
            $subscription->withdrawn_at = now();
        }, $actor, 'withdrawn');
    }

    private function transition(
        int $tenantId,
        int $subscriptionId,
        array $allowedStates,
        callable $change,
        User $actor,
        string $eventType,
        ?string $reason = null,
    ): ShareSubscription {
        return DB::transaction(function () use ($tenantId, $subscriptionId, $allowedStates, $change, $actor, $eventType, $reason): ShareSubscription {
            $subscription = ShareSubscription::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($subscriptionId)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($subscription->status, $allowedStates, true)) {
                throw ValidationException::withMessages(['status' => 'The requested transition is not valid from the current subscription state.']);
            }

            $fromStatus = $subscription->status;
            $change($subscription);
            $subscription->save();

            $this->recordEvent($subscription, $eventType, $fromStatus, $subscription->status, $actor, $reason);

            return $subscription->refresh();
        }, 3);
    }

    private function recordEvent(
        ShareSubscription $subscription,
        string $eventType,
        ?string $fromStatus,
        string $toStatus,
        User $actor,
        ?string $reason,
        array $metadata = [],
    ): void {
        $sequence = (int) ShareSubscriptionEvent::query()
            ->where('share_subscription_id', $subscription->getKey())
            ->max('sequence') + 1;

        ShareSubscriptionEvent::create([
            'tenant_id' => $subscription->tenant_id,
            'share_subscription_id' => $subscription->getKey(),
            'sequence' => $sequence,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_user_id' => (int) $actor->getKey(),
            'reason' => $reason,
            'metadata' => $metadata === [] ? null : $metadata,
            'occurred_at' => now(),
        ]);
    }
}
