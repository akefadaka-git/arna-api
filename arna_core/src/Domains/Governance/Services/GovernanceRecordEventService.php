<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceRecordEvent;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Writes append-only Governance record events with tenant-scoped idempotency.
 *
 * Callers must hold a row lock on the authoritative parent record and invoke
 * this service inside that parent's database transaction. Each request must
 * supply a stable idempotency key and SHA-256 fingerprint of its canonical
 * operation inputs. Database unique keys remain the concurrency guard.
 */
final class GovernanceRecordEventService
{
    public function findReplay(int $tenantId, string $idempotencyKey, string $requestFingerprint): ?GovernanceRecordEvent
    {
        $this->validateIdempotency($tenantId, $idempotencyKey, $requestFingerprint);

        $event = GovernanceRecordEvent::query()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->lockForUpdate()
            ->first();

        if ($event === null) {
            return null;
        }

        if (!hash_equals((string) $event->idempotency_hash, $requestFingerprint)) {
            throw new ConflictHttpException('The idempotency key was already used for a different Governance request.');
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $eventData
     */
    public function append(
        int $tenantId,
        string $recordType,
        int $recordId,
        ?int $meetingId,
        int $expectedVersion,
        string $eventType,
        int $actorId,
        string $idempotencyKey,
        string $requestFingerprint,
        array $eventData = [],
        ?string $requestId = null,
    ): GovernanceRecordEvent {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Governance record events must be appended inside the parent record transaction.');
        }

        if ($tenantId < 1 || $recordId < 1 || $actorId < 1 || $expectedVersion < 0
            || !preg_match('/^[a-z][a-z0-9_]{1,63}$/', $recordType)
            || trim($eventType) === '' || mb_strlen($eventType) > 96
            || ($meetingId !== null && $meetingId < 1)
            || ($requestId !== null && mb_strlen($requestId) > 100)) {
            throw new InvalidArgumentException('Governance record event metadata is invalid.');
        }

        $replay = $this->findReplay($tenantId, $idempotencyKey, $requestFingerprint);
        if ($replay !== null) {
            if ($replay->record_type !== $recordType || (int) $replay->record_id !== $recordId) {
                throw new ConflictHttpException('The idempotency key belongs to a different Governance record.');
            }

            return $replay;
        }

        $latestVersion = DB::table('governance_record_events')
            ->where('tenant_id', $tenantId)
            ->where('record_type', $recordType)
            ->where('record_id', $recordId)
            ->orderByDesc('record_version')
            ->lockForUpdate()
            ->value('record_version');

        if ($latestVersion !== null && (int) $latestVersion !== $expectedVersion) {
            throw new ConflictHttpException('The Governance record event version is stale.');
        }

        DB::table('governance_record_events')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'record_type' => $recordType,
            'record_id' => $recordId,
            'meeting_id' => $meetingId,
            'record_version' => $expectedVersion + 1,
            'event_type' => trim($eventType),
            'actor_id' => $actorId,
            'event_data' => $eventData === [] ? null : json_encode($eventData, JSON_THROW_ON_ERROR),
            'request_id' => $requestId,
            'idempotency_key' => $idempotencyKey,
            'idempotency_hash' => $requestFingerprint,
            'occurred_at' => now(),
        ]);

        $event = GovernanceRecordEvent::query()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($event === null) {
            throw new ConflictHttpException('The Governance record version was concurrently changed.');
        }

        if (!hash_equals((string) $event->idempotency_hash, $requestFingerprint)
            || $event->record_type !== $recordType
            || (int) $event->record_id !== $recordId) {
            throw new ConflictHttpException('The idempotency key was concurrently used for a different Governance request.');
        }

        return $event;
    }

    private function validateIdempotency(int $tenantId, string $idempotencyKey, string $requestFingerprint): void
    {
        if ($tenantId < 1 || trim($idempotencyKey) === '' || mb_strlen($idempotencyKey) > 128
            || !preg_match('/^[a-f0-9]{64}$/', $requestFingerprint)) {
            throw new InvalidArgumentException('Governance record idempotency metadata is invalid.');
        }
    }
}
