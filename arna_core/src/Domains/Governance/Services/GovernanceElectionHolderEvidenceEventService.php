<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceElectionHolderEvidenceItem;
use RuntimeException;

final class GovernanceElectionHolderEvidenceEventService
{
    private const EVENT_TYPES = [
        'received',
        'integrity_checked',
        'source_check_recorded',
        'disputed',
        'superseded',
        'withdrawn',
        'retention_hold_applied',
        'retention_hold_released',
        'retention_reviewed',
        'object_destroyed',
    ];

    /**
     * Append a canonical, hash-chained event. This is an internal domain
     * primitive; externally reachable evidence APIs and permission grants
     * are deliberately outside this schema/event slice.
     */
    public function append(int $tenantId, int $evidenceItemId, int $actorId, string $eventType, array $payload): array
    {
        if ($tenantId < 1 || $evidenceItemId < 1 || $actorId < 1) {
            throw new InvalidArgumentException('Tenant, evidence item, and actor identifiers must be positive.');
        }

        if (!in_array($eventType, self::EVENT_TYPES, true)) {
            throw new InvalidArgumentException('Unsupported holder evidence event type.');
        }

        $payloadJson = $this->canonicalJson($payload);

        return DB::transaction(function () use ($tenantId, $evidenceItemId, $actorId, $eventType, $payloadJson): array {
            $item = GovernanceElectionHolderEvidenceItem::query()
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->findOrFail($evidenceItemId);

            $previous = DB::table('governance_election_holder_evidence_events')
                ->where('tenant_id', $tenantId)
                ->where('evidence_item_id', $evidenceItemId)
                ->orderByDesc('sequence')
                ->lockForUpdate()
                ->first();

            $sequence = $previous ? ((int) $previous->sequence + 1) : 1;
            $priorDigest = $previous?->event_digest;
            $occurredAt = Carbon::now('UTC')->format('Y-m-d H:i:s.u');

            $digestInput = $this->canonicalJson([
                'actor_id' => $actorId,
                'event_type' => $eventType,
                'evidence_item_id' => $evidenceItemId,
                'occurred_at_utc' => str_replace(' ', 'T', $occurredAt) . 'Z',
                'payload_profile' => 'arna-event-jcs-v1',
                'event_schema_version' => '1',
                'payload_profile' => 'arna-event-jcs-v1',
                'payload_json' => $payloadJson,
                'prior_event_digest' => $priorDigest,
                'sequence' => $sequence,
                'tenant_id' => $tenantId,
            ]);
            $eventDigest = hash('sha256', $digestInput);

            $eventId = DB::table('governance_election_holder_evidence_events')->insertGetId([
                'tenant_id' => $tenantId,
                'evidence_item_id' => $evidenceItemId,
                'sequence' => $sequence,
                'event_type' => $eventType,
                'actor_id' => $actorId,
                'occurred_at_utc' => $occurredAt,
                'payload_json' => $payloadJson,
                'prior_event_digest' => $priorDigest,
                'event_digest' => $eventDigest,
                'created_at' => $occurredAt,
                'updated_at' => $occurredAt,
            ]);

            if (!$item->exists) {
                throw new RuntimeException('Evidence item disappeared while appending its event.');
            }

            return [
                'id' => $eventId,
                'tenant_id' => $tenantId,
                'evidence_item_id' => $evidenceItemId,
                'sequence' => $sequence,
                'event_type' => $eventType,
                'prior_event_digest' => $priorDigest,
                'event_digest' => $eventDigest,
            ];
        }, 3);
    }

    private function canonicalJson(array $value): string
    {
        $normalized = $this->sortObjectKeys($value);
        $this->assertNoFloatingPointValues($normalized);

        return json_encode(
            $normalized,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    private function sortObjectKeys(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(
                fn (mixed $item): mixed => is_array($item) ? $this->sortObjectKeys($item) : $item,
                $value,
            );
        }

        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortObjectKeys($item);
            }
        }

        return $value;
    }

    private function assertNoFloatingPointValues(mixed $value): void
    {
        if (is_float($value)) {
            throw new InvalidArgumentException('Canonical evidence event payloads must not contain floating-point values.');
        }

        if (is_int($value) && abs($value) > 9007199254740991) {
            throw new InvalidArgumentException('Canonical evidence event integers must remain within the interoperable JSON safe-integer range.');
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (!is_int($key) && preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', (string) $key) !== 1) {
                    throw new InvalidArgumentException('Canonical evidence event object keys must use the documented ASCII key profile.');
                }
                $this->assertNoFloatingPointValues($item);
            }
        }
    }
}
