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
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class GovernanceElectionBallotBoxService
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function show(int $tenantId, int $electionId): array
    {
        $box = DB::table('governance_election_ballot_boxes')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)->first();
        if (!$box) {
            throw new \Illuminate\Database\Eloquent\ModelNotFoundException();
        }
        $events = DB::table('governance_election_custody_events')
            ->where('tenant_id', $tenantId)->where('ballot_box_id', $box->id)->orderBy('sequence')->get();
        return ['box' => (array) $box, 'custody_events' => $events->map(static fn ($event): array => (array) $event)->all()];
    }

    public function open(int $tenantId, int $electionId, int $custodianId, string $seal, User $actor): array
    {
        $this->syntheticOnly();
        $this->authorize($actor, $tenantId, 'governance.election.ballot.box.manage');
        $this->validSeal($seal);
        return DB::transaction(function () use ($tenantId, $electionId, $custodianId, $seal, $actor): array {
            $election = GovernanceElection::query()->forTenant($tenantId)->whereKey($electionId)->lockForUpdate()->firstOrFail();
            if (!$election->isAuthorityVerified() || $election->status !== 'scheduled'
                || !DB::table('governance_election_electorate_acceptances')->where('tenant_id', $tenantId)
                    ->where('election_id', $electionId)->where('state', 'accepted')->exists()) {
                throw ValidationException::withMessages(['election' => 'A scheduled, authority-verified election with independently accepted electorate is required to open the ballot box.']);
            }
            if ((int) $actor->getAuthIdentifier() !== $custodianId) {
                throw ValidationException::withMessages(['custodian_user_id' => 'The opening actor must take initial custody of the sealed box.']);
            }
            if (!DB::table('users')->where('id', $custodianId)->exists()) {
                throw ValidationException::withMessages(['custodian_user_id' => 'The named custodian must be an existing user.']);
            }
            if (DB::table('governance_election_ballot_boxes')->where('tenant_id', $tenantId)->where('election_id', $electionId)->exists()) {
                throw new ConflictHttpException('A ballot box already exists for this election; it cannot be reopened or replaced.');
            }
            $now = Carbon::now('UTC')->format('Y-m-d H:i:s.u');
            $boxId = DB::table('governance_election_ballot_boxes')->insertGetId([
                'tenant_id' => $tenantId, 'election_id' => $electionId, 'state' => 'open', 'version' => 1,
                'current_custodian_user_id' => $custodianId, 'seal_reference' => trim($seal),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $box = DB::table('governance_election_ballot_boxes')->where('id', $boxId)->first();
            $this->appendEvent($box, $actor, 'box_opened', [
                'custodian_user_id' => $custodianId, 'seal_reference' => trim($seal),
            ], null, $custodianId, $seal);
            return (array) DB::table('governance_election_ballot_boxes')->where('id', $boxId)->first();
        }, 3);
    }

    public function transferCustody(int $tenantId, int $electionId, int $fromId, int $toId, string $seal, User $actor): array
    {
        $this->syntheticOnly();
        $this->authorize($actor, $tenantId, 'governance.election.ballot.box.manage');
        $this->validSeal($seal);
        if ($fromId < 1 || $toId < 1 || $fromId === $toId) {
            throw ValidationException::withMessages(['custody' => 'Custody must transfer between two distinct users.']);
        }
        return DB::transaction(function () use ($tenantId, $electionId, $fromId, $toId, $seal, $actor): array {
            $box = $this->box($tenantId, $electionId, true);
            if ($box->state !== 'open' || (int) $box->current_custodian_user_id !== $fromId
                || (int) $actor->getAuthIdentifier() !== $fromId) {
                throw new ConflictHttpException('Custody transfer requires an open box and the recorded current custodian as transferor.');
            }
            if (DB::table('users')->whereIn('id', [$fromId, $toId])->count() !== 2) {
                throw ValidationException::withMessages(['custody' => 'Both custodians must be existing users.']);
            }
            DB::table('governance_election_ballot_boxes')->where('id', $box->id)->update([
                'current_custodian_user_id' => $toId, 'seal_reference' => trim($seal),
                'version' => (int) $box->version + 1, 'updated_at' => now(),
            ]);
            $this->appendEvent($box, $actor, 'custody_transferred', [
                'from_custodian_user_id' => $fromId, 'to_custodian_user_id' => $toId,
                'seal_reference' => trim($seal),
            ], $fromId, $toId, $seal);
            return (array) DB::table('governance_election_ballot_boxes')->where('id', $box->id)->first();
        }, 3);
    }

    public function proposeClosure(int $tenantId, int $electionId, array $counts, string $reason, User $actor): array
    {
        $this->syntheticOnly();
        $this->authorize($actor, $tenantId, 'governance.election.ballot.box.manage');
        $counts = $this->validateCounts($counts);
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'A closure reconciliation reason of 10 to 1000 characters is required.']);
        }
        return DB::transaction(function () use ($tenantId, $electionId, $counts, $reason, $actor): array {
            $box = $this->box($tenantId, $electionId, true);
            if ($box->state !== 'open') {
                throw new ConflictHttpException('Only an open ballot box can enter closure review.');
            }
            if ((int) $box->current_custodian_user_id !== (int) $actor->getAuthIdentifier()) {
                throw ValidationException::withMessages(['custodian' => 'Only the recorded current custodian may propose ballot-box closure.']);
            }
            $actualCast = (int) DB::table('governance_election_anonymous_ballots')
                ->where('election_id', $electionId)->where('ballot_state', 'cast')->count();
            if ($counts['cast'] !== $actualCast) {
                throw ValidationException::withMessages(['counts.cast' => 'The reported cast count must match the anonymous ballot-box record count.']);
            }
            $payload = ['counts' => $counts, 'reason' => trim($reason), 'proposed_by' => (int) $actor->getAuthIdentifier()];
            $digest = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
            DB::table('governance_election_ballot_boxes')->where('id', $box->id)->update([
                'state' => 'closure_pending', 'closure_counts' => json_encode($counts, JSON_THROW_ON_ERROR),
                'closure_digest' => $digest, 'closure_proposed_by' => (int) $actor->getAuthIdentifier(),
                'closure_proposed_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
                'version' => (int) $box->version + 1, 'updated_at' => now(),
            ]);
            $this->appendEvent($box, $actor, 'closure_proposed', $payload, null, null, (string) $box->seal_reference, $counts);
            return (array) DB::table('governance_election_ballot_boxes')->where('id', $box->id)->first();
        }, 3);
    }

    public function confirmClosure(int $tenantId, int $electionId, string $reason, User $actor): array
    {
        $this->syntheticOnly();
        $this->authorize($actor, $tenantId, 'governance.election.ballot.box.close');
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'An independent closure confirmation reason of 10 to 1000 characters is required.']);
        }
        return DB::transaction(function () use ($tenantId, $electionId, $reason, $actor): array {
            $box = $this->box($tenantId, $electionId, true);
            if ($box->state !== 'closure_pending' || empty($box->closure_proposed_by)) {
                throw new ConflictHttpException('The ballot box has no pending closure proposal.');
            }
            if ((int) $box->closure_proposed_by === (int) $actor->getAuthIdentifier()) {
                throw ValidationException::withMessages(['reviewer' => 'The closure proposer cannot confirm their own ballot-box closure.']);
            }
            $counts = json_decode((string) $box->closure_counts, true, 512, JSON_THROW_ON_ERROR);
            $counts = $this->validateCounts($counts);
            $actualCast = (int) DB::table('governance_election_anonymous_ballots')
                ->where('election_id', $electionId)->where('ballot_state', 'cast')->count();
            if ($counts['cast'] !== $actualCast) {
                throw ConflictHttpException('The anonymous ballot count changed after closure was proposed; a new reconciliation is required.');
            }
            $payload = ['counts' => $counts, 'reason' => trim($reason), 'confirmed_by' => (int) $actor->getAuthIdentifier()];
            $digest = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
            DB::table('governance_election_ballot_boxes')->where('id', $box->id)->update([
                'state' => 'closed', 'closed_by' => (int) $actor->getAuthIdentifier(),
                'closed_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
                'closure_digest' => $digest, 'version' => (int) $box->version + 1, 'updated_at' => now(),
            ]);
            $this->appendEvent($box, $actor, 'closure_confirmed', $payload, null, null, (string) $box->seal_reference, $counts);
            return (array) DB::table('governance_election_ballot_boxes')->where('id', $box->id)->first();
        }, 3);
    }

    private function validateCounts(array $counts): array
    {
        $keys = ['issued', 'cast', 'spoiled', 'unused', 'returned'];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $counts) || filter_var($counts[$key], FILTER_VALIDATE_INT) === false || (int) $counts[$key] < 0) {
                throw ValidationException::withMessages(['counts.' . $key => 'Each physical ballot count must be a non-negative integer.']);
            }
            $counts[$key] = (int) $counts[$key];
        }
        if ($counts['issued'] !== $counts['cast'] + $counts['spoiled'] + $counts['unused'] + $counts['returned']) {
            throw ValidationException::withMessages(['counts' => 'Physical ballot accounting must balance: issued = cast + spoiled + unused + returned.']);
        }
        return $counts;
    }

    private function box(int $tenantId, int $electionId, bool $lock = false): object
    {
        $query = DB::table('governance_election_ballot_boxes')->where('tenant_id', $tenantId)->where('election_id', $electionId);
        if ($lock) $query->lockForUpdate();
        $box = $query->first();
        if (!$box) throw new \Illuminate\Database\Eloquent\ModelNotFoundException();
        return $box;
    }

    private function appendEvent(object $box, User $actor, string $type, array $payload, ?int $from, ?int $to, ?string $seal, ?array $counts = null): void
    {
        $last = DB::table('governance_election_custody_events')->where('tenant_id', $box->tenant_id)
            ->where('ballot_box_id', $box->id)->orderByDesc('sequence')->first();
        $sequence = (int) ($last->sequence ?? 0) + 1;
        $previous = $last->event_hash ?? null;
        $occurred = Carbon::now('UTC')->format('Y-m-d H:i:s.u');
        $canonical = json_encode([
            'tenant_id' => (int) $box->tenant_id, 'election_id' => (int) $box->election_id,
            'box_id' => (int) $box->id, 'sequence' => $sequence, 'type' => $type,
            'actor_user_id' => (int) $actor->getAuthIdentifier(), 'from' => $from, 'to' => $to,
            'seal' => $seal, 'counts' => $counts, 'payload' => $payload,
            'previous_hash' => $previous, 'occurred_at' => $occurred,
        ], JSON_THROW_ON_ERROR);
        DB::table('governance_election_custody_events')->insert([
            'tenant_id' => $box->tenant_id, 'election_id' => $box->election_id, 'ballot_box_id' => $box->id,
            'sequence' => $sequence, 'event_type' => $type, 'actor_user_id' => (int) $actor->getAuthIdentifier(),
            'from_custodian_user_id' => $from, 'to_custodian_user_id' => $to, 'seal_reference' => $seal,
            'count_snapshot' => $counts === null ? null : json_encode($counts, JSON_THROW_ON_ERROR),
            'previous_hash' => $previous, 'event_hash' => hash('sha256', $canonical),
            'occurred_at' => $occurred, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function validSeal(string $seal): void
    {
        if (trim($seal) === '' || mb_strlen($seal) > 160) {
            throw ValidationException::withMessages(['seal_reference' => 'A non-empty physical seal reference of at most 160 characters is required.']);
        }
    }

    private function syntheticOnly(): void
    {
        if (!app()->environment(['local', 'testing'])) {
            throw new AuthorizationException('Synthetic election lifecycle endpoints are disabled outside local and test environments.');
        }
    }

    private function authorize(User $actor, int $tenantId, string $permission): void
    {
        if ($tenantId < 1 || !$this->authorization->hasPermission(permissionSlug: $permission, user: $actor, tenantId: $tenantId)) {
            throw new AuthorizationException('The required ballot-box permission is not granted in this tenant.');
        }
    }
}
