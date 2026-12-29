<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceElectionSourceSnapshot;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceElectionSourceSnapshotHolder;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceElectionVoterRegister;
use RuntimeException;

final class GovernanceElectionHolderEligibilityCaseService
{
    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    /**
     * Create exactly one unadjudicated case for every immutable holder in a
     * reconciled source snapshot. This records workflow work items only; it
     * deliberately does not calculate or infer legal eligibility.
     */
    public function initializeForRegister(int $tenantId, int $electionId, int $registerId, User $actor): array
    {
        $this->authorize($actor, $tenantId, 'governance.election.register.prepare');

        return DB::transaction(function () use ($tenantId, $electionId, $registerId): array {
            $register = GovernanceElectionVoterRegister::query()
                ->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)
                ->lockForUpdate()
                ->findOrFail($registerId);

            if ($register->status !== 'reconciled'
                || $register->electorate_state !== 'blocked_unverified') {
                throw ValidationException::withMessages([
                    'voter_register' => 'Holder eligibility cases require a reconciled technical register that remains blocked-unverified.',
                ]);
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

            if ($snapshot->snapshot_state !== 'captured'
                || $snapshot->electorate_state !== 'blocked_unverified'
                || !$latest
                || $latest->result !== 'matched'
                || !hash_equals((string) $register->source_digest, (string) $snapshot->source_digest)
                || !hash_equals((string) $register->manifest_digest, (string) $snapshot->manifest_digest)
                || !hash_equals((string) $register->source_digest, (string) $latest->observed_source_digest)) {
                throw ValidationException::withMessages([
                    'source_snapshot' => 'The register must reference the latest matched, unchanged technical source snapshot.',
                ]);
            }

            // Intentionally select only immutable identity keys and the holder
            // digest. Activity, identity links, holding quantities, and class
            // attributes are not eligibility evidence in this stage.
            $holders = GovernanceElectionSourceSnapshotHolder::query()
                ->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)
                ->where('snapshot_id', $snapshot->id)
                ->orderBy('shareholder_id')
                ->get(['tenant_id', 'election_id', 'snapshot_id', 'shareholder_id', 'holder_digest']);

            if ($holders->isEmpty() || $holders->count() !== (int) $snapshot->shareholder_count) {
                throw new RuntimeException('The immutable snapshot holder set is incomplete; eligibility cases were not initialized.');
            }

            $now = now('UTC');
            foreach ($holders as $holder) {
                DB::table('governance_election_holder_eligibility_cases')->insertOrIgnore([
                    'tenant_id' => $tenantId,
                    'election_id' => $electionId,
                    'voter_register_id' => $registerId,
                    'source_snapshot_id' => (int) $snapshot->id,
                    'shareholder_id' => (int) $holder->shareholder_id,
                    'holder_digest' => (string) $holder->holder_digest,
                    'source_digest' => (string) $snapshot->source_digest,
                    'manifest_digest' => (string) $snapshot->manifest_digest,
                    'case_state' => 'unadjudicated',
                    'eligibility_state' => 'blocked_unverified',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $cases = DB::table('governance_election_holder_eligibility_cases')
                ->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)
                ->where('voter_register_id', $registerId)
                ->orderBy('shareholder_id')
                ->get();

            if ($cases->count() !== $holders->count()) {
                throw new RuntimeException('The holder eligibility case set does not match the immutable snapshot holder set.');
            }

            foreach ($holders as $holder) {
                $case = $cases->firstWhere('shareholder_id', (int) $holder->shareholder_id);
                if (!$case
                    || $case->case_state !== 'unadjudicated'
                    || $case->eligibility_state !== 'blocked_unverified'
                    || !hash_equals((string) $holder->holder_digest, (string) $case->holder_digest)
                    || !hash_equals((string) $snapshot->source_digest, (string) $case->source_digest)
                    || !hash_equals((string) $snapshot->manifest_digest, (string) $case->manifest_digest)) {
                    throw new RuntimeException('An existing holder eligibility case conflicts with its immutable source evidence.');
                }
            }

            return [
                'cases' => $cases->all(),
                'case_count' => $cases->count(),
                'case_state' => 'unadjudicated',
                'eligibility_state' => 'blocked_unverified',
                'notice' => 'These are holder-level review cases only. No eligibility, voting right, voting weight, or entitlement has been determined.',
            ];
        }, 3);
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
