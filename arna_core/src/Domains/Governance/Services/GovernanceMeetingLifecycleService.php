<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class GovernanceMeetingLifecycleService
{
    public function __construct(private readonly GovernanceRecordEventService $recordEvents)
    {
    }

    /**
     * Apply one version-checked lifecycle transition atomically.
     *
     * @return object The updated tenant-scoped meeting row.
     */
    public function transition(
        int $tenantId,
        int $meetingId,
        int $actorId,
        string $action,
        int $expectedVersion,
        ?string $reason = null,
        ?string $idempotencyKey = null,
    ): object {
        return DB::transaction(function () use (
            $tenantId, $meetingId, $actorId, $action, $expectedVersion, $reason, $idempotencyKey,
        ): object {
            $meeting = DB::table('governance_meetings')
                ->where('tenant_id', $tenantId)
                ->where('id', $meetingId)
                ->lockForUpdate()
                ->first();

            if (!$meeting) {
                throw new NotFoundHttpException('Meeting was not found in this tenant.');
            }

            $requestFingerprint = hash('sha256', json_encode([
                'tenant_id' => $tenantId,
                'record_type' => 'meeting',
                'record_id' => $meetingId,
                'actor_id' => $actorId,
                'action' => $action,
                'expected_version' => $expectedVersion,
                'reason' => $reason === null ? null : trim($reason),
            ], JSON_THROW_ON_ERROR));
            $stableKey = trim((string) $idempotencyKey);
            if ($stableKey === '') {
                // Compatibility for older clients: identical versioned
                // operations resolve to the same deterministic request key.
                $stableKey = 'meeting-lifecycle:' . $requestFingerprint;
            }

            $replay = $this->recordEvents->findReplay($tenantId, $stableKey, $requestFingerprint);
            if ($replay !== null) {
                if ($replay->record_type !== 'meeting' || (int) $replay->record_id !== $meetingId) {
                    throw new ConflictHttpException('The idempotency key belongs to a different meeting.');
                }

                return $meeting;
            }

            if ((int) $meeting->version !== $expectedVersion) {
                throw new ConflictHttpException('Meeting has changed. Reload it before applying this transition.');
            }

            $transitions = [
                'start' => ['from' => ['scheduled'], 'to' => 'in_progress'],
                'adjourn' => ['from' => ['in_progress'], 'to' => 'adjourned'],
                'resume' => ['from' => ['adjourned'], 'to' => 'in_progress'],
                'complete' => ['from' => ['in_progress'], 'to' => 'completed'],
                'cancel' => ['from' => ['scheduled', 'in_progress', 'adjourned'], 'to' => 'cancelled'],
            ];

            $transition = $transitions[$action] ?? null;
            if ($transition === null || !in_array($meeting->status, $transition['from'], true)) {
                throw new ConflictHttpException('The requested meeting lifecycle transition is not allowed.');
            }

            if ($action === 'cancel' && trim((string) $reason) === '') {
                throw new ConflictHttpException('A cancellation reason is required.');
            }

            $now = now();
            $changes = [
                'status' => $transition['to'],
                'version' => $expectedVersion + 1,
                'updated_at' => $now,
            ];

            if ($action === 'start') {
                $changes['actual_started_at'] = $now;
            } elseif ($action === 'adjourn') {
                $changes['adjourned_at'] = $now;
            } elseif ($action === 'complete') {
                $changes['actual_ended_at'] = $now;
            } elseif ($action === 'cancel') {
                $changes['cancelled_at'] = $now;
                $changes['cancelled_by'] = $actorId;
                $changes['cancellation_reason'] = trim((string) $reason);
            }

            DB::table('governance_meetings')
                ->where('tenant_id', $tenantId)
                ->where('id', $meetingId)
                ->update($changes);

            DB::table('governance_meeting_activity')->insert([
                'tenant_id' => $tenantId,
                'meeting_id' => $meetingId,
                'actor_id' => $actorId,
                'action' => 'meeting.' . $action,
                'payload' => json_encode([
                    'from_status' => $meeting->status,
                    'to_status' => $transition['to'],
                    'version' => $expectedVersion + 1,
                    'reason' => $action === 'cancel' ? trim((string) $reason) : null,
                ], JSON_THROW_ON_ERROR),
                'occurred_at' => $now,
            ]);

            $this->recordEvents->append(
                tenantId: $tenantId,
                recordType: 'meeting',
                recordId: $meetingId,
                meetingId: $meetingId,
                expectedVersion: $expectedVersion,
                eventType: 'meeting.lifecycle.' . $action,
                actorId: $actorId,
                idempotencyKey: $stableKey,
                requestFingerprint: $requestFingerprint,
                eventData: [
                    'from_status' => $meeting->status,
                    'to_status' => $transition['to'],
                    'record_version' => $expectedVersion + 1,
                    'reason' => $action === 'cancel' ? trim((string) $reason) : null,
                ],
                requestId: request()->header('X-Request-ID') ?? request()->header('X-Correlation-ID'),
            );

            return DB::table('governance_meetings')
                ->where('tenant_id', $tenantId)
                ->where('id', $meetingId)
                ->first();
        }, 3);
    }
}
