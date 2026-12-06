<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Audit\Services\AuditService;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceElection;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class GovernanceElectionElectorateAcceptanceService
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly AuditService $audit,
    ) {
    }

    public function prepare(int $tenantId, int $electionId, int $snapshotId, array $legalEvidence, User $actor): array
    {
        $this->syntheticOnly();
        $this->authorize($actor, $tenantId, 'governance.election.register.accept.prepare');
        $this->validateLegalEvidence($tenantId, $legalEvidence);

        return DB::transaction(function () use ($tenantId, $electionId, $snapshotId, $legalEvidence, $actor): array {
            $election = $this->election($tenantId, $electionId, true);
            if (!$election->isAuthorityVerified() || !in_array($election->status, ['authorized', 'scheduled'], true)) {
                throw ValidationException::withMessages(['election' => 'Independently verified election authority and authorized lifecycle status are required.']);
            }

            $snapshot = DB::table('governance_election_source_snapshots')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('id', $snapshotId)
                ->lockForUpdate()->first();
            if (!$snapshot || $snapshot->snapshot_state !== 'captured' || $snapshot->electorate_state !== 'blocked_unverified') {
                throw ValidationException::withMessages(['snapshot' => 'Only an immutable, captured, not-yet-accepted source snapshot can be submitted.']);
            }

            $reconciliation = DB::table('governance_election_source_snapshot_reconciliations')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('snapshot_id', $snapshotId)
                ->orderByDesc('id')->first();
            if (!$reconciliation || $reconciliation->result !== 'matched'
                || !hash_equals((string) $snapshot->source_digest, (string) $reconciliation->observed_source_digest)
                || (int) $reconciliation->reconciled_by === (int) $snapshot->prepared_by) {
                throw ValidationException::withMessages(['snapshot' => 'A matching source reconciliation by someone other than the snapshot preparer is required.']);
            }

            $id = DB::table('governance_election_electorate_acceptances')->insertGetId([
                'tenant_id' => $tenantId,
                'election_id' => $electionId,
                'snapshot_id' => $snapshotId,
                'snapshot_version' => (int) $snapshot->version,
                'snapshot_source_digest' => (string) $snapshot->source_digest,
                'snapshot_manifest_digest' => (string) $snapshot->manifest_digest,
                'authority_evidence' => json_encode([
                    'authority_evidence_id' => (int) $election->authority_evidence_id,
                    'authority_document_id' => (int) $election->authority_document_id,
                    'authority_digest' => (string) $election->authority_evidence_digest,
                    'rule_set_document_id' => (int) $election->rule_set_document_id,
                    'rule_set_digest' => (string) $election->rule_set_digest,
                ], JSON_THROW_ON_ERROR),
                'legal_evidence' => json_encode($legalEvidence, JSON_THROW_ON_ERROR),
                'state' => 'pending_review',
                'prepared_by' => (int) $actor->getAuthIdentifier(),
                'prepared_at_utc' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->auditOrFail('governance.election.electorate_acceptance.prepared', $tenantId, $actor, $election, [
                'acceptance_id' => $id, 'snapshot_id' => $snapshotId, 'snapshot_digest' => $snapshot->source_digest,
            ]);

            return (array) DB::table('governance_election_electorate_acceptances')->where('id', $id)->first();
        }, 3);
    }

    public function accept(int $tenantId, int $electionId, int $acceptanceId, string $reason, User $actor): array
    {
        $this->syntheticOnly();
        $this->authorize($actor, $tenantId, 'governance.election.register.accept.review');
        if (mb_strlen(trim($reason)) < 20 || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'An independent acceptance reason of 20 to 2000 characters is required.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $acceptanceId, $reason, $actor): array {
            $election = $this->election($tenantId, $electionId, true);
            $acceptance = DB::table('governance_election_electorate_acceptances')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('id', $acceptanceId)
                ->lockForUpdate()->first();
            if (!$acceptance || $acceptance->state !== 'pending_review') {
                throw new ConflictHttpException('The electorate acceptance is missing or is no longer pending review.');
            }
            if ((int) $acceptance->prepared_by === (int) $actor->getAuthIdentifier()) {
                throw ValidationException::withMessages(['reviewer' => 'The preparer cannot independently accept their own electorate submission.']);
            }

            $snapshot = DB::table('governance_election_source_snapshots')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('id', $acceptance->snapshot_id)
                ->lockForUpdate()->first();
            if (!$snapshot || (int) $snapshot->version !== (int) $acceptance->snapshot_version
                || !hash_equals((string) $snapshot->source_digest, (string) $acceptance->snapshot_source_digest)
                || !hash_equals((string) $snapshot->manifest_digest, (string) $acceptance->snapshot_manifest_digest)
                || $snapshot->electorate_state !== 'blocked_unverified') {
                throw ConflictHttpException('The source snapshot changed or is no longer eligible for acceptance.');
            }

            $this->validateLegalEvidence($tenantId, json_decode($acceptance->legal_evidence, true, 512, JSON_THROW_ON_ERROR));
            $reconciliation = DB::table('governance_election_source_snapshot_reconciliations')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('snapshot_id', $snapshot->id)
                ->orderByDesc('id')->first();
            if (!$reconciliation || $reconciliation->result !== 'matched'
                || !hash_equals((string) $snapshot->source_digest, (string) $reconciliation->observed_source_digest)
                || (int) $reconciliation->reconciled_by === (int) $snapshot->prepared_by
                || (int) $reconciliation->reconciled_by === (int) $actor->getAuthIdentifier()) {
                throw ValidationException::withMessages(['snapshot' => 'A current matching reconciliation by an actor independent from both the preparer and legal acceptance reviewer is required.']);
            }

            DB::table('governance_election_electorate_acceptances')->where('id', $acceptanceId)->update([
                'state' => 'accepted', 'accepted_by' => (int) $actor->getAuthIdentifier(),
                'accepted_at_utc' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
                'acceptance_reason' => trim($reason), 'updated_at' => now(),
            ]);
            $this->auditOrFail('governance.election.electorate_acceptance.accepted', $tenantId, $actor, $election, [
                'acceptance_id' => $acceptanceId, 'snapshot_id' => (int) $snapshot->id,
                'snapshot_digest' => $snapshot->source_digest, 'prepared_by' => (int) $acceptance->prepared_by,
            ]);

            return (array) DB::table('governance_election_electorate_acceptances')->where('id', $acceptanceId)->first();
        }, 3);
    }

    /** Issue a one-time synthetic credential. The plaintext is returned once and never stored. */
    public function issueCredential(int $tenantId, int $electionId, int $claimId, User $actor): array
    {
        $this->syntheticOnly();
        $this->authorize($actor, $tenantId, 'governance.election.ballot.credential.issue');

        return DB::transaction(function () use ($tenantId, $electionId, $claimId, $actor): array {
            $election = $this->election($tenantId, $electionId, true);
            $acceptance = DB::table('governance_election_electorate_acceptances')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('state', 'accepted')
                ->orderByDesc('id')->lockForUpdate()->first();
            if (!$acceptance || !$election->isAuthorityVerified()) {
                throw ValidationException::withMessages(['electorate' => 'An independently accepted electorate and verified election authority are required.']);
            }
            $this->assertCurrentAcceptedSnapshot($tenantId, $electionId, $acceptance);
            $claim = DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('id', $claimId)
                ->lockForUpdate()->first();
            if (!$claim || $claim->status !== 'reserved' || (int) $claim->source_snapshot_id !== (int) $acceptance->snapshot_id) {
                throw ValidationException::withMessages(['entitlement' => 'A reserved, unused entitlement from the accepted snapshot is required.']);
            }
            $holderExists = DB::table('governance_election_source_snapshot_holders')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('snapshot_id', $acceptance->snapshot_id)->where('shareholder_id', $claim->shareholder_id)->exists();
            if (!$holderExists) {
                throw ValidationException::withMessages(['entitlement' => 'The entitlement principal is not present in the accepted electorate snapshot.']);
            }
            if (DB::table('governance_election_ballot_credentials')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('entitlement_claim_id', $claimId)->exists()) {
                throw new ConflictHttpException('A credential has already been issued for this entitlement.');
            }

            $secret = bin2hex(random_bytes(32));
            $verifier = hash('sha256', $secret);
            DB::table('governance_election_ballot_credentials')->insert([
                'tenant_id' => $tenantId, 'election_id' => $electionId, 'acceptance_id' => $acceptance->id,
                'entitlement_claim_id' => $claimId, 'credential_verifier' => $verifier, 'status' => 'issued',
                'issued_at_utc' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->auditOrFail('governance.election.ballot_credential.issued', $tenantId, $actor, $election, [
                'claim_id' => $claimId, 'acceptance_id' => (int) $acceptance->id,
            ]);
            return ['credential' => $secret, 'status' => 'issued', 'notice' => 'This synthetic credential is shown once. Store it securely; the API stores only its verifier.'];
        }, 3);
    }

    /** Consume credential and create a ballot without writing any identity/credential reference to the ballot row. */
    public function castSyntheticBallot(int $electionId, string $credential, array $choice): array
    {
        $this->syntheticOnly();
        if (strlen($credential) !== 64 || !ctype_xdigit($credential) || $choice === []) {
            throw ValidationException::withMessages(['ballot' => 'A valid one-time credential and non-empty synthetic choice payload are required.']);
        }

        return DB::transaction(function () use ($electionId, $credential, $choice): array {
            $verifier = hash('sha256', $credential);
            $credentialRow = DB::table('governance_election_ballot_credentials')
                ->where('election_id', $electionId)->where('credential_verifier', $verifier)
                ->where('status', 'issued')->lockForUpdate()->first();
            if (!$credentialRow) {
                throw new ConflictHttpException('The credential is invalid, already consumed, or revoked.');
            }
            $election = $this->election((int) $credentialRow->tenant_id, $electionId, true);
            // Serialize ballot casting against a pending/confirmed box closure.
            $box = DB::table('governance_election_ballot_boxes')
                ->where('tenant_id', (int) $credentialRow->tenant_id)->where('election_id', $electionId)
                ->lockForUpdate()->first();
            if ($box && $box->state !== 'open') {
                throw new ConflictHttpException('The ballot box is not open; no further ballots can be cast.');
            }
            $acceptance = DB::table('governance_election_electorate_acceptances')
                ->where('tenant_id', $credentialRow->tenant_id)->where('election_id', $electionId)
                ->where('id', $credentialRow->acceptance_id)->where('state', 'accepted')->exists();
            if (!$acceptance || !$election->isAuthorityVerified()) {
                throw ValidationException::withMessages(['election' => 'The accepted electorate or election authority is no longer valid.']);
            }
            $this->assertCurrentAcceptedSnapshot((int) $credentialRow->tenant_id, $electionId,
                DB::table('governance_election_electorate_acceptances')->where('id', $credentialRow->acceptance_id)->first());

            $claim = DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $credentialRow->tenant_id)->where('election_id', $electionId)
                ->where('id', $credentialRow->entitlement_claim_id)->where('status', 'reserved')
                ->lockForUpdate()->first();
            if (!$claim) {
                throw new ConflictHttpException('The underlying entitlement is no longer available.');
            }

            $updated = DB::table('governance_election_ballot_credentials')->where('id', $credentialRow->id)
                ->where('status', 'issued')->update([
                    'status' => 'consumed', 'consumed_at_utc' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'), 'updated_at' => now(),
                ]);
            if ($updated !== 1) {
                throw new ConflictHttpException('The credential was consumed concurrently.');
            }
            DB::table('governance_election_entitlement_claims')->where('id', $claim->id)->where('status', 'reserved')
                ->update(['status' => 'consumed', 'consumed_at' => now(), 'updated_at' => now()]);

            $ballotToken = bin2hex(random_bytes(32));
            DB::table('governance_election_anonymous_ballots')->insert([
                'election_id' => $electionId,
                'ballot_token' => hash('sha256', $ballotToken),
                'encrypted_choice' => Crypt::encryptString(json_encode($choice, JSON_THROW_ON_ERROR)),
                'cast_at_utc' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
                'ballot_state' => 'cast', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['accepted' => true, 'receipt' => $ballotToken, 'notice' => 'The receipt is not a voter identifier and cannot be used to retrieve a marked ballot.'];
        }, 3);
    }

    private function assertCurrentAcceptedSnapshot(int $tenantId, int $electionId, object $acceptance): void
    {
        if (($acceptance->state ?? null) !== 'accepted'
            || empty($acceptance->accepted_by)
            || (int) $acceptance->prepared_by === (int) $acceptance->accepted_by) {
            throw ValidationException::withMessages(['electorate' => 'Independent legal electorate acceptance is not valid.']);
        }
        $this->validateLegalEvidence($tenantId, json_decode((string) $acceptance->legal_evidence, true, 512, JSON_THROW_ON_ERROR));

        $snapshot = DB::table('governance_election_source_snapshots')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->orderByDesc('version')->first();
        if (!$snapshot || (int) $snapshot->id !== (int) $acceptance->snapshot_id
            || (int) $snapshot->version !== (int) $acceptance->snapshot_version
            || !hash_equals((string) $snapshot->source_digest, (string) $acceptance->snapshot_source_digest)
            || !hash_equals((string) $snapshot->manifest_digest, (string) $acceptance->snapshot_manifest_digest)) {
            throw ValidationException::withMessages(['electorate' => 'The acceptance does not refer to the current immutable electorate snapshot.']);
        }
        $reconciliation = DB::table('governance_election_source_snapshot_reconciliations')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('snapshot_id', $snapshot->id)
            ->orderByDesc('id')->first();
        if (!$reconciliation || $reconciliation->result !== 'matched'
            || !hash_equals((string) $snapshot->source_digest, (string) $reconciliation->observed_source_digest)
            || (int) $reconciliation->reconciled_by === (int) $snapshot->prepared_by
            || (int) $reconciliation->reconciled_by === (int) $acceptance->accepted_by) {
            throw ValidationException::withMessages(['electorate' => 'The current snapshot no longer has a matching reconciliation by an actor independent from both preparation and acceptance.']);
        }
    }

    private function validateLegalEvidence(int $tenantId, array $evidence): void
    {
        $required = ['adopted_resolution', 'legal_opinion', 'operative_constitution', 'voting_rules'];
        $byType = [];
        foreach ($evidence as $item) {
            if (!is_array($item) || !isset($item['type'], $item['file_id'], $item['sha256'])
                || !in_array($item['type'], $required, true) || !preg_match('/^[a-f0-9]{64}$/i', (string) $item['sha256'])) {
                throw ValidationException::withMessages(['legal_evidence' => 'Each legal evidence item must include a recognized type, published file ID and SHA-256 digest.']);
            }
            if (isset($byType[$item['type']])) {
                throw ValidationException::withMessages(['legal_evidence' => 'Only one current document per required legal evidence type is accepted.']);
            }
            $file = DB::table('files')->where('tenant_id', $tenantId)->where('id', (int) $item['file_id'])
                ->where('status', 'published')->first();
            if (!$file || !$file->path || !$file->disk || !Storage::disk($file->disk)->exists($file->path)) {
                throw ValidationException::withMessages(['legal_evidence' => 'Every cited legal instrument must be a published tenant-owned File Management document.']);
            }
            $actual = hash('sha256', Storage::disk($file->disk)->get($file->path));
            if (!hash_equals(strtolower((string) $item['sha256']), $actual)) {
                throw ValidationException::withMessages(['legal_evidence' => 'A legal evidence document digest does not match its published bytes.']);
            }
            $byType[$item['type']] = ['type' => $item['type'], 'file_id' => (int) $item['file_id'], 'sha256' => $actual];
        }
        if (array_diff($required, array_keys($byType)) !== []) {
            throw ValidationException::withMessages(['legal_evidence' => 'Adopted resolution, legal opinion, operative constitution and voting rules are all required.']);
        }
    }

    private function syntheticOnly(): void
    {
        if (!app()->environment(['local', 'testing'])) {
            throw new AuthorizationException('Synthetic election lifecycle endpoints are disabled outside local and test environments.');
        }
    }

    private function election(int $tenantId, int $electionId, bool $lock = false): GovernanceElection
    {
        $query = GovernanceElection::query()->forTenant($tenantId);
        if ($lock) $query->lockForUpdate();
        return $query->findOrFail($electionId);
    }

    private function authorize(User $actor, int $tenantId, string $permission): void
    {
        if ($tenantId < 1 || !$this->authorization->hasPermission(permissionSlug: $permission, user: $actor, tenantId: $tenantId)) {
            throw new AuthorizationException('The required election lifecycle permission is not granted in this tenant.');
        }
    }

    private function auditOrFail(string $action, int $tenantId, User $actor, GovernanceElection $election, array $metadata): void
    {
        $entry = $this->audit->log(action: $action, data: $metadata, user: $actor, tenantId: $tenantId,
            resourceType: 'governance_election', resourceId: (string) $election->getKey());
        if ($entry === null) throw new RuntimeException('Required electorate audit record could not be persisted; transaction rolled back.');
    }
}
