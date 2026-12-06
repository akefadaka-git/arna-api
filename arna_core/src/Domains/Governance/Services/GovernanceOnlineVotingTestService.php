<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Synthetic integration-test prototype only. Encryption at rest and receipt
 * hashing do not establish ballot unlinkability, coercion resistance, or a
 * certified secret-ballot protocol. Never enable this service for production.
 */
final class GovernanceOnlineVotingTestService
{
    public function assertTestBoundary(): void
    {
        if (!app()->environment('testing')
            || !filter_var(getenv('ARNA_ONLINE_VOTING_TEST_ENABLED') ?: false, FILTER_VALIDATE_BOOLEAN)) {
            throw new ServiceUnavailableHttpException(null, 'Online voting is available only in the isolated automated test environment.');
        }
    }

    /**
     * Enforce the persisted election lifecycle and UTC voting window for every
     * operation that can create or accept a ballot credential.
     */
    private function assertElectionVotingWindow(object $election): void
    {
        if (!in_array($election->status, ['authorized', 'scheduled', 'open'], true)) {
            throw new ConflictHttpException('Election is not authorized to accept online test ballots.');
        }

        $now = now()->utc();
        if (!empty($election->scheduled_start_at)) {
            $startsAt = \\Illuminate\\Support\\Carbon::parse($election->scheduled_start_at, 'UTC');
            if ($now->lt($startsAt)) {
                throw new ConflictHttpException('Election voting window has not opened.');
            }
        }
        if (!empty($election->scheduled_end_at)) {
            $endsAt = \\Illuminate\\Support\\Carbon::parse($election->scheduled_end_at, 'UTC');
            if ($now->gte($endsAt)) {
                throw new ConflictHttpException('Election voting window has closed.');
            }
        }
    }

    public function issueCredential(int $tenantId, int $electionId, int $shareholderId): array
    {
        $this->assertTestBoundary();

        return DB::transaction(function () use ($tenantId, $electionId, $shareholderId): array {
            $election = DB::table('governance_elections')->where('tenant_id', $tenantId)
                ->where('id', $electionId)->lockForUpdate()->first();
            if (!$election) {
                throw new NotFoundHttpException('Election was not found in this tenant.');
            }
            if (!in_array($election->status, ['authorized', 'scheduled', 'open'], true)) {
                throw new ConflictHttpException('Election is not in a castable test state.');
            }
            $claim = DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('shareholder_id', $shareholderId)->where('status', 'reserved')
                ->whereIn('channel', ['personal', 'proxy'])->lockForUpdate()->first();
            if (!$claim) {
                throw new ConflictHttpException('A reserved personal or proxy entitlement is required.');
            }
            if (DB::table('governance_online_vote_credentials')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('shareholder_id', $shareholderId)->exists()) {
                throw new ConflictHttpException('A voting credential has already been issued for this shareholder.');
            }

            $secret = Str::random(64);
            $expiresAt = now()->addMinutes(15);
            DB::table('governance_online_vote_credentials')->insert([
                'tenant_id' => $tenantId, 'election_id' => $electionId,
                'shareholder_id' => $shareholderId, 'credential_hash' => hash('sha256', $secret),
                'status' => 'issued', 'issued_at' => now(), 'expires_at' => $expiresAt,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('governance_online_vote_events')->insert([
                'tenant_id' => $tenantId, 'election_id' => $electionId,
                'event_type' => 'credential.issued',
                'evidence_digest' => hash('sha256', 'credential.issued|' . $tenantId . '|' . $electionId . '|' . Str::uuid()),
                'occurred_at' => now(),
            ]);
            return ['credential' => $secret, 'expires' => $expiresAt->toISOString(), 'warning' => 'Test-only credential; display once.'];
        });
    }

    public function cast(int $tenantId, int $electionId, string $credential, string $idempotencyKey, array $selections): array
    {
        $this->assertTestBoundary();
        if (strlen($idempotencyKey) < 16 || strlen($idempotencyKey) > 128) {
            throw new ConflictHttpException('A 16–128 character idempotency key is required.');
        }

        return DB::transaction(function () use ($tenantId, $electionId, $credential, $idempotencyKey, $selections): array {
            $election = DB::table('governance_elections')->where('tenant_id', $tenantId)
                ->where('id', $electionId)->lockForUpdate()->first();
            if (!$election) {
                throw new NotFoundHttpException('Election was not found in this tenant.');
            }
            $this->assertElectionVotingWindow($election);
            $credentialHash = hash('sha256', $credential);
            $row = DB::table('governance_online_vote_credentials')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('credential_hash', $credentialHash)
                ->lockForUpdate()->first();
            if (!$row || $row->status !== 'issued' || now()->greaterThanOrEqualTo($row->expires_at)) {
                throw new ConflictHttpException('Credential is invalid, already consumed, or outside this tenant/election.');
            }

            $idemHash = hash('sha256', $idempotencyKey);
            if (DB::table('governance_online_ballots')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('idempotency_hash', $idemHash)->exists()) {
                throw new ConflictHttpException('This submission has already been processed.');
            }
            $receipt = Str::random(64);
            $ballotId = DB::table('governance_online_ballots')->insertGetId([
                'tenant_id' => $tenantId, 'election_id' => $electionId,
                'encrypted_selections' => Crypt::encryptString(json_encode($selections, JSON_THROW_ON_ERROR)),
                'receipt_hash' => hash('sha256', $receipt), 'idempotency_hash' => $idemHash,
                'cast_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('governance_online_vote_credentials')->where('id', $row->id)->update([
                'status' => 'consumed', 'consumed_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('governance_election_entitlement_claims')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('shareholder_id', $row->shareholder_id)
                ->where('status', 'reserved')->update([
                    'status' => 'consumed', 'consumed_at' => now(), 'updated_at' => now(),
                ]);
            DB::table('governance_online_vote_events')->insert([
                'tenant_id' => $tenantId, 'election_id' => $electionId,
                'event_type' => 'ballot.cast', 'evidence_digest' => hash('sha256', $receipt),
                'occurred_at' => now(),
            ]);
            return ['ballot_id' => $ballotId, 'receipt' => $receipt, 'cast_at' => now()->toISOString()];
        });
    }

    public function verifyReceipt(int $tenantId, int $electionId, string $receipt): array
    {
        $this->assertTestBoundary();
        $ballot = DB::table('governance_online_ballots')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('receipt_hash', hash('sha256', $receipt))->first();
        if (!$ballot) {
            throw new NotFoundHttpException('Receipt was not found in this tenant and election.');
        }
        return ['valid' => true, 'cast_at' => $ballot->cast_at];
    }
}
