<?php

declare(strict_types=1);

namespace App\Services\Admin;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Tenant-isolated delivery persistence boundary for approved adapters/workers.
 * Payloads, headers and response bodies are never accepted or stored.
 */
final class TenantIntegrationDeliveryRecorder
{
    public function recordQueued(
        int $tenantId,
        int $connectionId,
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

        return DB::transaction(function () use ($tenantId, $connectionId, $webhookId, $deliveryKey, $eventType, $payloadSha256, $maxAttempts, $direction): int {
            $connection = DB::table('tenant_integration_connections as c')
                ->join('platform_integrations as i', 'i.id', '=', 'c.integration_id')
                ->where('c.id', $connectionId)->where('c.tenant_id', $tenantId)
                ->where('c.lifecycle_state', 'active')->whereNull('c.deleted_at')
                ->where('i.lifecycle_state', 'active')->whereNull('i.deleted_at')
                ->select('c.*')->lockForUpdate()->first();
            if ($connection === null) {
                throw ValidationException::withMessages(['connection_id' => 'An active tenant connection with an active platform integration is required.']);
            }
            if ($webhookId !== null) {
                $webhook = DB::table('tenant_integration_webhooks')->where('tenant_id', $tenantId)
                    ->where('connection_id', $connectionId)->whereNull('deleted_at')->lockForUpdate()->find($webhookId);
                if ($webhook === null || $webhook->lifecycle_state !== 'active') {
                    throw ValidationException::withMessages(['webhook_id' => 'An active webhook belonging to this tenant connection is required.']);
                }
            }
            $existing = DB::table('tenant_integration_deliveries')
                ->where('tenant_id', $tenantId)->where('delivery_key', $deliveryKey)->first();
            if ($existing !== null) {
                if ((int) $existing->connection_id !== $connectionId
                    || (int) ($existing->webhook_id ?? 0) !== (int) ($webhookId ?? 0)
                    || $existing->event_type !== $eventType || $existing->direction !== $direction
                    || ! hash_equals($existing->payload_sha256, strtolower($payloadSha256))) {
                    throw ValidationException::withMessages(['delivery_key' => 'The delivery key already exists with different identity or content.']);
                }
                return (int) $existing->id;
            }
            return (int) DB::table('tenant_integration_deliveries')->insertGetId([
                'tenant_id' => $tenantId, 'connection_id' => $connectionId, 'webhook_id' => $webhookId,
                'delivery_key' => $deliveryKey, 'event_type' => $eventType, 'direction' => $direction,
                'status' => 'pending', 'attempt_count' => 0, 'max_attempts' => $maxAttempts,
                'payload_sha256' => strtolower($payloadSha256), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    public function recordAttempt(
        int $tenantId,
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

        return DB::transaction(function () use ($tenantId, $deliveryId, $outcome, $httpStatus, $latencyMs, $errorCode, $evidenceSha256, $initiatedBy): int {
            $delivery = DB::table('tenant_integration_deliveries as d')
                ->join('tenant_integration_connections as c', function ($join) use ($tenantId): void {
                    $join->on('c.id', '=', 'd.connection_id')->where('c.tenant_id', '=', $tenantId)
                        ->where('c.lifecycle_state', '=', 'active')->whereNull('c.deleted_at');
                })
                ->join('platform_integrations as i', function ($join): void {
                    $join->on('i.id', '=', 'c.integration_id')->where('i.lifecycle_state', '=', 'active')->whereNull('i.deleted_at');
                })
                ->where('d.tenant_id', $tenantId)->where('d.id', $deliveryId)
                ->select('d.*')->lockForUpdate()->first();
            if ($delivery === null) {
                throw ValidationException::withMessages(['delivery_id' => 'Delivery attempts are blocked because the tenant connection or parent platform integration is inactive, or the delivery does not exist.']);
            }
            if (! in_array($delivery->status, ['pending', 'processing', 'retry_queued', 'failed'], true)) {
                throw ValidationException::withMessages(['status' => 'A delivery in its current state cannot accept another attempt.']);
            }
            $number = (int) $delivery->attempt_count + 1;
            if ($number > (int) $delivery->max_attempts) {
                throw ValidationException::withMessages(['attempt_count' => 'The configured attempt limit has been reached.']);
            }
            $now = now();
            $safeError = $errorCode === null ? null : substr(preg_replace('/[^A-Z0-9_.-]/i', '', $errorCode) ?? '', 0, 80);
            $attemptId = (int) DB::table('tenant_integration_delivery_attempts')->insertGetId([
                'delivery_id' => $deliveryId, 'attempt_number' => $number, 'outcome' => $outcome,
                'http_status' => $httpStatus, 'latency_ms' => $latencyMs, 'error_code' => $safeError,
                'evidence_sha256' => $evidenceSha256 === null ? null : strtolower($evidenceSha256),
                'initiated_by' => $initiatedBy, 'attempted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $status = $outcome === 'delivered' ? 'delivered' : ($number >= (int) $delivery->max_attempts ? 'dead_letter' : 'failed');
            DB::table('tenant_integration_deliveries')->where('tenant_id', $tenantId)->where('id', $deliveryId)->update([
                'attempt_count' => $number, 'status' => $status, 'last_http_status' => $httpStatus,
                'last_error_code' => $outcome === 'failed' ? $safeError : null,
                'next_attempt_at' => null, 'completed_at' => $outcome === 'delivered' || $status === 'dead_letter' ? $now : null,
                'updated_at' => $now,
            ]);
            return $attemptId;
        });
    }
}
