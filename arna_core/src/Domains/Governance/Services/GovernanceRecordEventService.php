<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceRecordEvent;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Writes append-only Governance record events.
 *
 * Callers must hold a row lock on the authoritative parent record and invoke
 * this service inside that parent's database transaction. The unique
 * tenant/record/version key is the final concurrency guard. Existing records
 * may begin event capture at a non-zero version after this infrastructure is
 * introduced; subsequent events must advance from the latest captured version.
 */
final class GovernanceRecordEventService
{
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

        $id = DB::table('governance_record_events')->insertGetId([
            'tenant_id' => $tenantId,
            'record_type' => $recordType,
            'record_id' => $recordId,
            'meeting_id' => $meetingId,
            'record_version' => $expectedVersion + 1,
            'event_type' => trim($eventType),
            'actor_id' => $actorId,
            'event_data' => $eventData === [] ? null : json_encode($eventData, JSON_THROW_ON_ERROR),
            'request_id' => $requestId,
            'occurred_at' => now(),
        ]);

        return GovernanceRecordEvent::query()->findOrFail($id);
    }
}
