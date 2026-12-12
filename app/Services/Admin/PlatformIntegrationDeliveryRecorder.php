<?php

declare(strict_types=1);

namespace App\Services\Admin;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Internal write boundary for delivery workers/adapters.
 *
 * Payloads, headers and response bodies are deliberately not accepted. Only
 * digests and sanitized outcome metadata cross this persistence boundary.
 */
final class PlatformIntegrationDeliveryRecorder
{
    public function recordQueued(
        int $integrationId,
        ?int $webhookId,
        string $deliveryKey,
        string $eventType,
        string $payloadSha256,
        int $maxAttempts = 5,
        string $direction = 'outbound',
    ): int {
        if ($deliveryKey === '' || strlen($deliveryKey) > 160 || ! preg_match('/^[A-Za-z0-9._:-]+$/', $deliveryKey)) {
            throw ValidationException::withMessages(['delivery_key' => 'A valid delivery key is required.']);
        }
        if ($eventType === '' || strlen($eventType) > 160 || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/', $eventType)) {
            throw ValidationException::withMessages(['event_type' => 'A valid event type is required.']);
        }
        if (! in_array($direction, ['inbound', 'outbound'], true)) {
            throw ValidationException::withMessages(['direction' => 'Direction must be inbound or outbound.']);
        }
        if (! preg_match('/^[a-f0-9]{64}$/i', $payloadSha256)) {
            throw ValidationException::withMessages(['payload_sha256' => 'A SHA-256 payload digest is required.']);
        }

        if ($maxAttempts < 1 || $maxAttempts > 20) {
            throw ValidationException::withMessages(['max_attempts' => 'Maximum attempts must be between 1 and 20.']);
        }

        return DB::transaction(function () use ($integrationId, $webhookId, $deliveryKey, $eventType, $payloadSha256, $maxAttempts, $direction): int {
            $integration = DB::table('platform_integrations')->whereNull('deleted_at')->lockForUpdate()->find($integrationId);
            if ($integration === null || $integration->lifecycle_state !== 'active') {
                throw ValidationException::withMessages(['integration_id' => 'An active integration is required.']);
            }

            if ($webhookId !== null) {
                $webhook = DB::table('platform_integration_webhooks')
                    ->whereNull('deleted_at')->where('id', $webhookId)->lockForUpdate()->first();
                if ($webhook === null || (int) $webhook->integration_id !== $integrationId || $webhook->lifecycle_state !== 'active') {
                    throw ValidationException::withMessages(['webhook_id' => 'An active webhook belonging to the integration is required.']);
                }
            }

            $existing = DB::table('platform_integration_deliveries')->where('delivery_key', $deliveryKey)->first();
            if ($existing !== null) {
                if ((int) $existing->integration_id !== $integrationId
                    || (int) ($existing->webhook_id ?? 0) !== (int) ($webhookId ?? 0)
                    || $existing->event_type !== $eventType
                    || $existing->direction !== $direction
                    || ! hash_equals($existing->payload_sha256, strtolower($payloadSha256))) {
                    throw ValidationException::withMessages(['delivery_key' => 'The delivery key already exists with different identity or content.']);
                }
                return (int) $existing->id;
            }

            return (int) DB::table('platform_integration_deliveries')->insertGetId([
                'integration_id' => $integrationId,
                'webhook_id' => $webhookId,
                'delivery_key' => $deliveryKey,
                'event_type' => $eventType,
                'direction' => $direction,
                'status' => 'pending',
                'attempt_count' => 0,
                'max_attempts' => $maxAttempts,
                'payload_sha256' => strtolower($payloadSha256),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function recordAttempt(
        int $deliveryId,
        string $outcome,
        ?int $httpStatus = null,
        ?int $latencyMs = null,
        ?string $errorCode = null,
        ?string $evidenceSha256 = null,
        ?int $initiatedBy = null,
    ): int {
        if (! in_array($outcome, ['delivered', 'failed'], true)) {
            throw ValidationException::withMessages(['outcome' => 'Outcome must be delivered or failed.']);
        }
        if ($httpStatus !== null && ($httpStatus < 100 || $httpStatus > 599)) {
            throw ValidationException::withMessages(['http_status' => 'HTTP status must be between 100 and 599.']);
        }
        if ($latencyMs !== null && $latencyMs < 0) {
            throw ValidationException::withMessages(['latency_ms' => 'Latency cannot be negative.']);
        }
        if ($evidenceSha256 !== null && ! preg_match('/^[a-f0-9]{64}$/i', $evidenceSha256)) {
            throw ValidationException::withMessages(['evidence_sha256' => 'Evidence must be a SHA-256 digest.']);
        }

        return DB::transaction(function () use ($deliveryId, $outcome, $httpStatus, $latencyMs, $errorCode, $evidenceSha256, $initiatedBy): int {
            $delivery = DB::table('platform_integration_deliveries')->lockForUpdate()->find($deliveryId);
            if ($delivery === null) {
                throw new RuntimeException('Delivery record not found.');
            }
            if (! in_array($delivery->status, ['pending', 'processing', 'retry_queued', 'failed'], true)) {
                throw ValidationException::withMessages(['status' => 'A delivery in its current state cannot accept another attempt.']);
            }

            $number = (int) $delivery->attempt_count + 1;
            if ($number > (int) $delivery->max_attempts) {
                throw ValidationException::withMessages(['attempt_count' => 'The configured attempt limit has been reached.']);
            }

            $now = now();
            DB::table('platform_integration_delivery_attempts')->insert([
                'delivery_id' => $deliveryId,
                'attempt_number' => $number,
                'outcome' => $outcome,
                'http_status' => $httpStatus,
                'latency_ms' => $latencyMs,
                'error_code' => $errorCode === null ? null : substr(preg_replace('/[^A-Z0-9_.-]/i', '', $errorCode) ?? '', 0, 80),
                'evidence_sha256' => $evidenceSha256 === null ? null : strtolower($evidenceSha256),
                'initiated_by' => $initiatedBy,
                'attempted_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $status = $outcome === 'delivered' ? 'delivered' : ($number >= (int) $delivery->max_attempts ? 'dead_letter' : 'failed');
            DB::table('platform_integration_deliveries')->where('id', $deliveryId)->update([
                'attempt_count' => $number,
                'status' => $status,
                'last_http_status' => $httpStatus,
                'last_error_code' => $outcome === 'failed' ? ($errorCode === null ? null : substr(preg_replace('/[^A-Z0-9_.-]/i', '', $errorCode) ?? '', 0, 80)) : null,
                'next_attempt_at' => null,
                'completed_at' => $outcome === 'delivered' || $status === 'dead_letter' ? $now : null,
                'updated_at' => $now,
            ]);

            return (int) DB::table('platform_integration_delivery_attempts')
                ->where('delivery_id', $deliveryId)->where('attempt_number', $number)->value('id');
        });
    }
}
