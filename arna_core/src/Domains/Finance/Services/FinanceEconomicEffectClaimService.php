<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Database-enforced, tenant-scoped ownership claim for one economic effect.
 *
 * This records provenance and collision protection only. It does not authorize
 * accounting treatment, create journals, or activate a posting adapter.
 */
final class FinanceEconomicEffectClaimService
{
    public function claim(
        int $tenantId,
        string $economicEffectKey,
        string $sourceType,
        string $sourceTransactionId,
        string $sourceEventId,
        string $effectKind,
        array $effectPayload,
    ): array {
        if ($tenantId < 1 || trim($economicEffectKey) === '' || mb_strlen($economicEffectKey) > 191
            || trim($sourceType) === '' || mb_strlen($sourceType) > 64
            || trim($sourceTransactionId) === '' || mb_strlen($sourceTransactionId) > 128
            || trim($sourceEventId) === '' || mb_strlen($sourceEventId) > 128
            || trim($effectKind) === '' || mb_strlen($effectKind) > 100) {
            throw new ConflictHttpException('Economic effect claim identity is incomplete or invalid.');
        }

        $canonical = $this->canonicalize($effectPayload);
        $encoded = json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $encoded);

        return DB::transaction(function () use (
            $tenantId, $economicEffectKey, $sourceType, $sourceTransactionId,
            $sourceEventId, $effectKind, $digest
        ): array {
            $now = now();
            $inserted = DB::table('finance_economic_effect_claims')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'economic_effect_key' => $economicEffectKey,
                'owner_source_type' => $sourceType,
                'owner_source_transaction_id' => $sourceTransactionId,
                'owner_source_event_id' => $sourceEventId,
                'effect_kind' => $effectKind,
                'payload_sha256' => $digest,
                'claimed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $claim = DB::table('finance_economic_effect_claims')
                ->where('tenant_id', $tenantId)
                ->where('economic_effect_key', $economicEffectKey)
                ->lockForUpdate()
                ->first();

            if ($claim === null) {
                throw new ConflictHttpException('Economic effect claim could not be persisted.');
            }

            $sameOwner = (string) $claim->owner_source_type === $sourceType
                && (string) $claim->owner_source_transaction_id === $sourceTransactionId
                && (string) $claim->owner_source_event_id === $sourceEventId
                && (string) $claim->effect_kind === $effectKind
                && hash_equals((string) $claim->payload_sha256, $digest);

            if (!$sameOwner) {
                throw new ConflictHttpException('This economic effect is already claimed by a different source identity or immutable payload.');
            }

            return ['claim' => $claim, 'created' => $inserted === 1, 'idempotent_replay' => $inserted === 0];
        });
    }

    private function canonicalize(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(fn ($item) => is_array($item) ? $this->canonicalize($item) : $item, $value);
        }

        ksort($value);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        return $value;
    }
}
