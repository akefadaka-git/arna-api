<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Notifications\Services\NotificationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use Throwable;

final class ShareholderNotificationDeliveryService
{
    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /**
     * Persist before delivery. Replays are idempotent per tenant, recipient
     * and dedupe key; failed deliveries remain visible and retryable.
     */
    public function enqueueAndDeliver(Tenant $tenant, int $shareholderId, User $recipient, array $payload): void
    {
        $dedupeKey = (string) ($payload['dedupe_key'] ?? '');
        $eventKey = (string) ($payload['event_key'] ?? '');
        $audience = (string) ($payload['category'] ?? '');

        if ($dedupeKey === '' || $eventKey === '' || $audience === '') {
            Log::warning('Shareholder notification delivery skipped: incomplete idempotency metadata', [
                'tenant_id' => (int) $tenant->getKey(),
                'shareholder_id' => $shareholderId,
                'recipient_user_id' => (int) $recipient->getKey(),
            ]);
            return;
        }

        DB::table('shareholder_notification_deliveries')->insertOrIgnore([
            'tenant_id' => (int) $tenant->getKey(),
            'shareholder_id' => $shareholderId,
            'recipient_user_id' => (int) $recipient->getKey(),
            'event_key' => $eventKey,
            'audience' => $audience,
            'dedupe_key' => $dedupeKey,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $deliveryId = DB::table('shareholder_notification_deliveries')
            ->where('tenant_id', $tenant->getKey())
            ->where('recipient_user_id', $recipient->getKey())
            ->where('dedupe_key', $dedupeKey)
            ->value('id');

        if ($deliveryId !== null) {
            $this->deliver((int) $deliveryId);
        }
    }

    /**
     * Retry pending/failed deliveries without creating duplicate inbox items.
     * The limit is intentionally bounded for safe scheduler execution.
     */
    public function retryPending(int $limit = 100): int
    {
        $limit = max(1, min(500, $limit));
        $ids = DB::table('shareholder_notification_deliveries')
            ->whereIn('status', ['pending', 'failed'])
            ->where('attempts', '<', 20)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $attempted = 0;
        foreach ($ids as $id) {
            $this->deliver((int) $id);
            $attempted++;
        }

        return $attempted;
    }

    private function deliver(int $deliveryId): void
    {
        try {
            DB::transaction(function () use ($deliveryId): void {
                $delivery = DB::table('shareholder_notification_deliveries')
                    ->where('id', $deliveryId)
                    ->lockForUpdate()
                    ->first();

                if (!$delivery || !in_array($delivery->status, ['pending', 'failed'], true)
                    || (int) $delivery->attempts >= 20) {
                    return;
                }

                $tenant = Tenant::query()->find((int) $delivery->tenant_id);
                $recipient = User::query()->find((int) $delivery->recipient_user_id);
                $activeMembership = $recipient !== null && TenantMembership::query()
                    ->where('tenant_id', (int) $delivery->tenant_id)
                    ->where('user_id', (int) $delivery->recipient_user_id)
                    ->where('status', TenantMembership::STATUS_ACTIVE)
                    ->exists();

                if ($tenant === null || !$tenant->is_active || $recipient === null
                    || !$recipient->is_active || !$activeMembership) {
                    throw new \RuntimeException('Tenant, recipient or active tenant membership is unavailable.');
                }

                $payload = json_decode((string) $delivery->payload, true, 512, JSON_THROW_ON_ERROR);
                $this->notifications->publish($tenant, [$recipient], $payload);

                DB::table('shareholder_notification_deliveries')->where('id', $deliveryId)->update([
                    'status' => 'delivered',
                    'attempts' => (int) $delivery->attempts + 1,
                    'last_error' => null,
                    'last_attempt_at' => now(),
                    'delivered_at' => now(),
                    'updated_at' => now(),
                ]);
            }, 3);
        } catch (Throwable $exception) {
            DB::table('shareholder_notification_deliveries')->where('id', $deliveryId)->update([
                'status' => 'failed',
                'attempts' => DB::raw('attempts + 1'),
                'last_error' => mb_substr($exception->getMessage(), 0, 2000),
                'last_attempt_at' => now(),
                'updated_at' => now(),
            ]);

            Log::warning('Shareholder notification delivery failed and was queued for retry', [
                'delivery_id' => $deliveryId,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
