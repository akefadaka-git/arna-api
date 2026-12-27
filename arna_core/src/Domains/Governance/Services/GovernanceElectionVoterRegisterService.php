<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceElection;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceElectionSourceSnapshot;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceElectionVoterRegister;
use RuntimeException;

final class GovernanceElectionVoterRegisterService
{
    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    public function list(int $tenantId, int $electionId, User $actor): array
    {
        $this->authorize($actor, $tenantId, 'governance.election.register.view');
        $this->election($tenantId, $electionId);

        return GovernanceElectionVoterRegister::query()
            ->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)
            ->with('events')
            ->orderByDesc('version')
            ->get()
            ->all();
    }

    public function get(int $tenantId, int $electionId, int $registerId, User $actor): array
    {
        $this->authorize($actor, $tenantId, 'governance.election.register.view');
        $register = $this->register($tenantId, $electionId, $registerId);

        $events = $register->events()->orderBy('sequence')->get();

        return [
            'register' => $register,
            'source_snapshot' => GovernanceElectionSourceSnapshot::query()
                ->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)
                ->findOrFail($register->source_snapshot_id),
            'events' => $events,
            'event_chain_valid' => $this->verifyEventChain($events),
            'meta' => [
                'electorate_state' => 'blocked_unverified',
                'notice' => 'This control record is not an approved statutory voter register. Eligibility adjudication and authoritative legal evidence are still required.',
            ],
        ];
    }

    public function prepare(int $tenantId, int $electionId, int $snapshotId, string $reason, User $actor): array
    {
        $this->authorize($actor, $tenantId, 'governance.election.register.prepare');
        $this->assertReason($reason);

        return DB::transaction(function () use ($tenantId, $electionId, $snapshotId, $reason, $actor): array {
            $election = $this->election($tenantId, $electionId, true);
            if (!$election->isAuthorityVerified() || !in_array($election->status, ['authorized', 'scheduled'], true)) {
                throw ValidationException::withMessages(['election' => 'A verified, authorized or scheduled election is required.']);
            }

            $snapshot = GovernanceElectionSourceSnapshot::query()
                ->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)
                ->lockForUpdate()
                ->findOrFail($snapshotId);

            $latestReconciliation = DB::table('governance_election_source_snapshot_reconciliations')
                ->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)
                ->where('snapshot_id', $snapshotId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (!$latestReconciliation
                || $latestReconciliation->result !== 'matched'
                || !hash_equals((string) $snapshot->source_digest, (string) $latestReconciliation->observed_source_digest)) {
                throw ValidationException::withMessages([
                    'source_snapshot' => 'A latest, independently matched source reconciliation is required before voter-register preparation.',
                ]);
            }

            if ($snapshot->snapshot_state !== 'captured' || $snapshot->electorate_state !== 'blocked_unverified') {
                throw ValidationException::withMessages([
                    'source_snapshot' => 'Only an immutable technical source snapshot in the blocked-unverified state can enter this controlled register workflow.',
                ]);
            }

            if (DB::table('governance_election_voter_registers')
                ->where('tenant_id', $tenantId)
                ->where('source_snapshot_id', $snapshotId)
                ->exists()) {
                throw ValidationException::withMessages(['source_snapshot' => 'A voter-register control record already exists for this source snapshot. Create a new source snapshot for a new version.']);
            }

            $version = (int) DB::table('governance_election_voter_registers')
                ->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)
                ->lockForUpdate()
                ->max('version') + 1;
            $now = Carbon::now('UTC');

            $id = DB::table('governance_election_voter_registers')->insertGetId([
                'tenant_id' => $tenantId,
                'election_id' => $electionId,
                'source_snapshot_id' => $snapshotId,
                'version' => $version,
                'status' => 'prepared',
                'electorate_state' => 'blocked_unverified',
                'source_digest' => (string) $snapshot->source_digest,
                'manifest_digest' => (string) $snapshot->manifest_digest,
                'prepared_by' => (int) $actor->getAuthIdentifier(),
                'prepared_at_utc' => $now->format('Y-m-d H:i:s.u'),
                'preparation_reason' => trim($reason),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->appendEvent($tenantId, $electionId, (int) $id, 'prepared', null, 'prepared', $actor, $reason, (string) $snapshot->source_digest);

            return $this->register($tenantId, $electionId, (int) $id)->toArray();
        }, 3);
    }

    public function reconcile(int $tenantId, int $electionId, int $registerId, string $reason, User $actor): array
    {
        $this->authorize($actor, $tenantId, 'governance.election.register.reconcile');
        $this->assertReason($reason);

        return DB::transaction(function () use ($tenantId, $electionId, $registerId, $reason, $actor): array {
            $this->election($tenantId, $electionId, true);
            $register = $this->register($tenantId, $electionId, $registerId, true);
            if ($register->status !== 'prepared') {
                throw ValidationException::withMessages(['status' => 'Only a prepared voter-register control record can be reconciled.']);
            }
            if ((int) $register->prepared_by === (int) $actor->getAuthIdentifier()) {
                throw ValidationException::withMessages(['reconciler' => 'The voter-register preparer cannot reconcile their own register.']);
            }

            $snapshot = GovernanceElectionSourceSnapshot::query()
                ->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)
                ->findOrFail($register->source_snapshot_id);
            $latest = DB::table('governance_election_source_snapshot_reconciliations')
                ->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)
                ->where('snapshot_id', $snapshot->id)
                ->orderByDesc('id')
                ->first();

            if (!$latest || $latest->result !== 'matched'
                || !hash_equals((string) $register->source_digest, (string) $latest->observed_source_digest)
                || !hash_equals((string) $register->source_digest, (string) $snapshot->source_digest)
                || !hash_equals((string) $register->manifest_digest, (string) $snapshot->manifest_digest)) {
                throw ValidationException::withMessages([
                    'source_snapshot' => 'The source snapshot or its latest independent reconciliation no longer matches this register control record.',
                ]);
            }

            $now = Carbon::now('UTC');
            // Persist the immutable transition evidence first. The MySQL guard requires
            // this matching event to exist before accepting the state transition.
            $this->appendEvent($tenantId, $electionId, $registerId, 'reconciled', 'prepared', 'reconciled', $actor, $reason, (string) $snapshot->source_digest);

            $updated = DB::table('governance_election_voter_registers')
                ->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)
                ->where('id', $registerId)
                ->where('status', 'prepared')
                ->update([
                    'status' => 'reconciled',
                    'reconciled_by' => (int) $actor->getAuthIdentifier(),
                    'reconciled_at_utc' => $now->format('Y-m-d H:i:s.u'),
                    'reconciled_source_digest' => (string) $latest->observed_source_digest,
                    'updated_at' => $now,
                ]);
            if ($updated !== 1) {
                throw ValidationException::withMessages(['status' => 'The voter-register lifecycle changed concurrently; reload and retry.']);
            }

            return [
                'register' => $this->register($tenantId, $electionId, $registerId)->toArray(),
                'electorate_state' => 'blocked_unverified',
                'notice' => 'Technical source reconciliation is complete. This does not establish legal ownership, voter eligibility, voting rights, or an approved electorate.',
            ];
        }, 3);
    }

    public function assertApprovalBlocked(int $tenantId, int $electionId, int $registerId, User $actor): never
    {
        $this->authorize($actor, $tenantId, 'governance.election.register.approve');
        $this->register($tenantId, $electionId, $registerId);
        throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(
            'Approval and freeze are intentionally unavailable until holder-level eligibility adjudication, authoritative statutory-register evidence, and an approved versioned voting policy are implemented and verified.'
        );
    }

    private function verifyEventChain($events): bool
    {
        $previousDigest = null;
        $expectedSequence = 1;
        foreach ($events as $event) {
            $payload = [
                'tenant_id' => (int) $event->tenant_id,
                'election_id' => (int) $event->election_id,
                'voter_register_id' => (int) $event->voter_register_id,
                'sequence' => (int) $event->sequence,
                'event_type' => (string) $event->event_type,
                'from_status' => $event->from_status === null ? null : (string) $event->from_status,
                'to_status' => (string) $event->to_status,
                'actor_user_id' => (int) $event->actor_user_id,
                'reason' => (string) $event->reason,
                'source_digest' => (string) $event->source_digest,
                'previous_event_digest' => $event->previous_event_digest === null ? null : (string) $event->previous_event_digest,
                'occurred_at_utc' => $event->occurred_at_utc->format('Y-m-d H:i:s.u'),
            ];
            $digest = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            if ((int) $event->sequence !== $expectedSequence
                || $payload['previous_event_digest'] !== $previousDigest
                || !hash_equals((string) $event->event_digest, $digest)) {
                return false;
            }
            $previousDigest = (string) $event->event_digest;
            $expectedSequence++;
        }
        return $expectedSequence > 1;
    }

    private function appendEvent(int $tenantId, int $electionId, int $registerId, string $type, ?string $from, string $to, User $actor, string $reason, string $sourceDigest): void
    {
        $previous = DB::table('governance_election_voter_register_events')
            ->where('tenant_id', $tenantId)
            ->where('voter_register_id', $registerId)
            ->orderByDesc('sequence')
            ->first();
        $sequence = (int) ($previous->sequence ?? 0) + 1;
        $occurredAt = Carbon::now('UTC')->format('Y-m-d H:i:s.u');
        $payload = [
            'tenant_id' => $tenantId,
            'election_id' => $electionId,
            'voter_register_id' => $registerId,
            'sequence' => $sequence,
            'event_type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'actor_user_id' => (int) $actor->getAuthIdentifier(),
            'reason' => trim($reason),
            'source_digest' => $sourceDigest,
            'previous_event_digest' => $previous->event_digest ?? null,
            'occurred_at_utc' => $occurredAt,
        ];
        $eventDigest = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        DB::table('governance_election_voter_register_events')->insert($payload + ['event_digest' => $eventDigest]);
    }

    private function assertReason(string $reason): void
    {
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'A reason between 10 and 2000 characters is required.']);
        }
    }

    private function register(int $tenantId, int $electionId, int $registerId, bool $lock = false): GovernanceElectionVoterRegister
    {
        $query = GovernanceElectionVoterRegister::query()
            ->where('tenant_id', $tenantId)
            ->where('election_id', $electionId);
        if ($lock) {
            $query->lockForUpdate();
        }
        return $query->findOrFail($registerId);
    }

    private function election(int $tenantId, int $electionId, bool $lock = false): GovernanceElection
    {
        $query = GovernanceElection::query()->forTenant($tenantId);
        if ($lock) {
            $query->lockForUpdate();
        }
        return $query->findOrFail($electionId);
    }

    private function authorize(User $actor, int $tenantId, string $permission): void
    {
        if ($tenantId < 1 || !$this->authorization->hasPermission(
            permissionSlug: $permission,
            user: $actor,
            tenantId: $tenantId,
        )) {
            throw new AuthorizationException('The required voter-register permission is not granted in this tenant.');
        }
    }
}
