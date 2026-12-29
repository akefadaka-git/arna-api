<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class GovernanceElectionFinalCandidateListApprovalService
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly GovernanceElectionCommitteeSecurityService $committeeSecurity,
    ) {
    }

    public function show(int $tenantId, int $electionId, User $actor): array
    {
        $this->authorize($actor, $tenantId);
        $election = DB::table('governance_elections')->where('tenant_id', $tenantId)->where('id', $electionId)->first();
        if (!$election) {
            throw new NotFoundHttpException('Election not found in this tenant.');
        }

        $approval = DB::table('governance_election_final_candidate_list_approvals')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)->orderByDesc('version')->first();

        $candidateRegisterSnapshot = $this->currentCandidateRegisterSnapshot($tenantId, $electionId);

        return [
            'approval' => $approval ? $this->decodeApproval($approval) : null,
            'eligible_candidates' => array_values(array_filter(
                $candidateRegisterSnapshot,
                static fn (array $row): bool => $row['included'] === true
            )),
            'excluded_candidates' => array_values(array_filter(
                $candidateRegisterSnapshot,
                static fn (array $row): bool => $row['included'] === false
            )),
            'latest_version' => $approval ? (int) $approval->version : 0,
        ];
    }

    public function record(
        int $tenantId,
        int $electionId,
        User $actor,
        int $expectedVersion,
        string $decision,
        string $meetingDate,
        string $minutesReference,
        string $resolutionNumber,
        string $authorityReference,
        string $nominationClosureReference,
        string $eligibilityReference,
        string $casesReference,
        array $candidateIds,
        array $attestations,
        string $rationale,
    ): object {
        $this->authorize($actor, $tenantId);
        if (!in_array($decision, ['approved', 'returned', 'deferred'], true)) {
            throw ValidationException::withMessages(['decision' => 'Unsupported Form 04 committee decision.']);
        }
        if (count($candidateIds) !== count(array_unique(array_map('intval', $candidateIds)))) {
            throw ValidationException::withMessages(['candidate_ids' => 'Duplicate candidate identifiers are not permitted.']);
        }
        if (mb_strlen(trim($rationale)) < 10) {
            throw ValidationException::withMessages(['rationale' => 'A reasoned committee decision is required.']);
        }
        foreach ([
            'minutes_reference' => $minutesReference,
            'resolution_number' => $resolutionNumber,
            'authority_reference' => $authorityReference,
            'nomination_closure_reference' => $nominationClosureReference,
            'eligibility_reference' => $eligibilityReference,
            'cases_reference' => $casesReference,
        ] as $field => $value) {
            if (trim($value) === '') {
                throw ValidationException::withMessages([$field => 'A source or meeting reference is required.']);
            }
        }
        foreach (['eligibility_verified', 'cases_resolved', 'recusals_checked', 'authority_verified'] as $key) {
            if ($decision === 'approved' && ($attestations[$key] ?? false) !== true) {
                throw ValidationException::withMessages(['attestations' => 'All four committee attestations must be explicitly confirmed before approval.']);
            }
        }

        return DB::transaction(function () use (
            $tenantId, $electionId, $actor, $expectedVersion, $decision, $meetingDate,
            $minutesReference, $resolutionNumber, $authorityReference, $nominationClosureReference,
            $eligibilityReference, $casesReference, $candidateIds, $attestations, $rationale
        ): object {
            // Serialize against committee conflict/recusal/security mutations, then lock the election aggregate.
            $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first(['id']);
            if (!$tenant) {
                throw new AuthorizationException('The resolved tenant is no longer active.');
            }
            $election = DB::table('governance_elections')->where('tenant_id', $tenantId)
                ->where('id', $electionId)->lockForUpdate()->first();
            if (!$election) {
                throw new NotFoundHttpException('Election not found in this tenant.');
            }
            if ($election->status !== 'authorized' || empty($election->authority_evidence_id)
                || empty($election->authority_verified_by) || empty($election->authority_verified_at)
                || blank($election->rule_set_version) || blank($election->rule_set_digest)
                || !hash_equals((string) $election->authority_reference, trim($authorityReference))) {
                throw new ConflictHttpException('Form 04 requires the currently authorized election and its verified authority reference.');
            }

            $latest = DB::table('governance_election_final_candidate_list_approvals')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->orderByDesc('version')->lockForUpdate()->first();
            $currentVersion = $latest ? (int) $latest->version : 0;
            if ($currentVersion !== $expectedVersion) {
                throw new ConflictHttpException('The Form 04 approval record changed; reload before submitting.');
            }
            if ($latest && $latest->decision === 'approved') {
                throw new ConflictHttpException('An approved Form 04 final candidate list is immutable.');
            }

            $nominationWindow = DB::table('governance_election_nomination_windows')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->lockForUpdate()->first();
            if (!$nominationWindow || $nominationWindow->status !== 'closed' || empty($nominationWindow->closed_at)
                || blank($nominationWindow->closure_reason)
                || !hash_equals((string) $election->rule_set_version, (string) $nominationWindow->rule_set_version)
                || !hash_equals(strtolower((string) $election->rule_set_digest), strtolower((string) $nominationWindow->rule_set_digest))
                || !hash_equals((string) $election->authority_reference, (string) $nominationWindow->authority_reference)) {
                throw new ConflictHttpException('The authoritative nomination window must be closed and match the election rule-set snapshot.');
            }

            $caseWindows = DB::table('governance_election_candidate_case_windows')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->lockForUpdate()->get()->keyBy('case_type');
            foreach (['objection', 'appeal'] as $caseType) {
                $window = $caseWindows->get($caseType);
                if (!$window || $window->status !== 'closed' || empty($window->closed_at) || blank($window->closure_reason)
                    || !hash_equals((string) $election->rule_set_version, (string) $window->rule_set_version)
                    || !hash_equals(strtolower((string) $election->rule_set_digest), strtolower((string) $window->rule_set_digest))
                    || !hash_equals((string) $election->authority_reference, (string) $window->authority_reference)) {
                    throw new ConflictHttpException('Both objection and appeal filing windows must be closed against the current approved rule set.');
                }
            }

            $caseRecords = DB::table('governance_election_candidate_cases')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->orderBy('id')->lockForUpdate()->get(['id', 'status']);
            $unresolvedCases = $caseRecords->contains(
                static fn (object $case): bool => !in_array($case->status, ['upheld', 'dismissed'], true)
            );
            if ($unresolvedCases) {
                throw new ConflictHttpException('Open or unresolved candidate objections and appeals prevent final-list approval.');
            }

            $candidateRegisterSnapshot = $this->currentCandidateRegisterSnapshot($tenantId, $electionId, true);
            $candidateSnapshot = array_values(array_filter(
                $candidateRegisterSnapshot,
                static fn (array $row): bool => $row['included'] === true
            ));
            $excludedSnapshot = array_values(array_filter(
                $candidateRegisterSnapshot,
                static fn (array $row): bool => $row['included'] === false
            ));
            if ($candidateSnapshot === []) {
                throw new ConflictHttpException('No candidates have a current, recorded eligible decision.');
            }
            $eligibleIds = array_map(static fn (array $row): int => (int) $row['candidate_id'], $candidateSnapshot);
            $submittedIds = array_values(array_map('intval', $candidateIds));
            sort($eligibleIds);
            sort($submittedIds);
            if ($eligibleIds !== $submittedIds) {
                throw new ConflictHttpException('The final list must contain every currently eligible candidate and no other candidate. Reload the candidate register.');
            }

            $member = DB::table('governance_election_committee_members')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('user_id', (int) $actor->getAuthIdentifier())->where('status', 'active')
                ->where('member_role', 'committee_member')
                ->where('appointment_evidence_id', (int) $election->authority_evidence_id)->lockForUpdate()->first();
            if (!$member) {
                throw new AuthorizationException('An active, voting committee appointment tied to the verified election authority is required.');
            }

            foreach ($candidateSnapshot as $row) {
                $this->committeeSecurity->assertMayDecide($tenantId, $electionId, (int) $row['person_id'], $actor);
                $isNominator = DB::table('governance_election_nomination_submissions as nomination')
                    ->join('shareholders as shareholder', function ($join) use ($tenantId, $member): void {
                        $join->on('shareholder.id', '=', 'nomination.nominated_by_shareholder_id')
                            ->where('shareholder.tenant_id', '=', $tenantId)
                            ->where('shareholder.person_id', '=', (int) $member->person_id);
                    })->where('nomination.tenant_id', $tenantId)->where('nomination.election_id', $electionId)
                    ->where('nomination.candidate_id', (int) $row['candidate_id'])->exists();
                if ($isNominator) {
                    throw new AuthorizationException('A nominator cannot participate in approval of the final list containing their nominee.');
                }
                $filedCase = DB::table('governance_election_candidate_cases')
                    ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                    ->where('candidate_id', (int) $row['candidate_id'])
                    ->where('filer_person_id', (int) $member->person_id)->exists();
                if ($filedCase) {
                    throw new AuthorizationException('A committee member who filed an objection or appeal in this election cannot approve the final list.');
                }
            }

            $chain = $this->committeeSecurity->verifySecurityEventChain($tenantId, $electionId);
            if (!$chain['valid']) {
                throw new ConflictHttpException('The election committee security event chain failed integrity verification.');
            }

            $snapshotPayload = [
                'election_id' => $electionId,
                'election_version' => (int) $election->version,
                'rule_set_version' => (string) $election->rule_set_version,
                'rule_set_digest' => strtolower((string) $election->rule_set_digest),
                'nomination_window_id' => (int) $nominationWindow->id,
                'nomination_window_version' => (int) $nominationWindow->version,
                'nomination_closed_at' => (string) $nominationWindow->closed_at,
                'case_windows' => $caseWindows->map(static fn (object $window): array => [
                    'id' => (int) $window->id, 'type' => (string) $window->case_type,
                    'version' => (int) $window->version, 'closed_at' => (string) $window->closed_at,
                ])->sortBy('type')->values()->all(),
                'candidates' => $candidateSnapshot,
                'excluded_candidates' => $excludedSnapshot,
            ];
            $snapshotDigest = hash('sha256', json_encode($snapshotPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $version = $currentVersion + 1;
            $now = now('UTC');
            $approvalId = DB::table('governance_election_final_candidate_list_approvals')->insertGetId([
                'tenant_id' => $tenantId,
                'election_id' => $electionId,
                'version' => $version,
                'decision' => $decision,
                'meeting_date' => $meetingDate,
                'minutes_reference' => trim($minutesReference),
                'resolution_number' => trim($resolutionNumber),
                'authority_reference' => trim($authorityReference),
                'nomination_closure_reference' => trim($nominationClosureReference),
                'eligibility_reference' => trim($eligibilityReference),
                'cases_reference' => trim($casesReference),
                'candidate_ids' => json_encode($eligibleIds, JSON_THROW_ON_ERROR),
                'candidate_snapshot' => json_encode($snapshotPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'candidate_snapshot_digest' => $snapshotDigest,
                'attestations' => json_encode($attestations, JSON_THROW_ON_ERROR),
                'rationale' => trim($rationale),
                'recorded_by_user_id' => (int) $actor->getAuthIdentifier(),
                'recorded_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->committeeSecurity->recordFinalCandidateListDecision(
                $tenantId, $electionId, $approvalId, $version, $actor, $decision,
                $snapshotDigest, $eligibleIds, trim($resolutionNumber),
            );

            return $this->decodeApproval(DB::table('governance_election_final_candidate_list_approvals')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('id', $approvalId)->first());
        }, 3);
    }

    private function currentCandidateRegisterSnapshot(int $tenantId, int $electionId, bool $lock = false): array
    {
        $latest = DB::table('governance_election_candidate_decisions')
            ->select('candidate_id', DB::raw('MAX(aggregate_version) as latest_version'))
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)->groupBy('candidate_id');
        $firstNomination = DB::table('governance_election_nomination_submissions')
            ->select('candidate_id', DB::raw('MIN(id) as first_nomination_id'))
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)->groupBy('candidate_id');

        $query = DB::table('governance_election_candidates as candidate')
            ->join('people as person', 'person.id', '=', 'candidate.person_id')
            ->leftJoinSub($latest, 'latest_decision', function ($join): void {
                $join->on('latest_decision.candidate_id', '=', 'candidate.id');
            })
            ->leftJoin('governance_election_candidate_decisions as decision', function ($join): void {
                $join->on('decision.candidate_id', '=', 'candidate.id')
                    ->on('decision.aggregate_version', '=', 'latest_decision.latest_version');
            })
            ->leftJoinSub($firstNomination, 'first_nomination', function ($join): void {
                $join->on('first_nomination.candidate_id', '=', 'candidate.id');
            })
            ->leftJoin('governance_election_nomination_submissions as nomination', function ($join): void {
                $join->on('nomination.id', '=', 'first_nomination.first_nomination_id');
            })
            ->where('candidate.tenant_id', $tenantId)->where('candidate.election_id', $electionId)
            ->orderBy('candidate.id');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get([
            'candidate.id as candidate_id', 'candidate.person_id', 'candidate.version as candidate_version',
            'candidate.status as candidate_status', 'person.public_id as person_public_id',
            'person.first_name_am', 'person.father_name_am', 'person.grandfather_name_am',
            'nomination.application_number',
            'decision.id as eligibility_decision_id', 'decision.outcome as eligibility_outcome',
            'decision.rationale as eligibility_rationale', 'decision.aggregate_version as eligibility_version',
            'decision.decided_at as eligibility_decided_at',
        ])->map(static function (object $row): array {
            $included = $row->candidate_status === 'eligible' && $row->eligibility_outcome === 'eligible';
            return [
                'candidate_id' => (int) $row->candidate_id,
                'person_id' => (int) $row->person_id,
                'candidate_version' => (int) $row->candidate_version,
                'candidate_status' => (string) $row->candidate_status,
                'person_public_id' => $row->person_public_id,
                'first_name_am' => $row->first_name_am,
                'father_name_am' => $row->father_name_am,
                'grandfather_name_am' => $row->grandfather_name_am,
                'application_number' => $row->application_number,
                'eligibility_decision_id' => $row->eligibility_decision_id === null ? null : (int) $row->eligibility_decision_id,
                'eligibility_outcome' => $row->eligibility_outcome,
                'eligibility_rationale' => $row->eligibility_rationale,
                'eligibility_version' => $row->eligibility_version === null ? null : (int) $row->eligibility_version,
                'eligibility_decided_at' => $row->eligibility_decided_at,
                'included' => $included,
                'exclusion_reason' => $included ? null : ($row->eligibility_rationale ?: ($row->eligibility_outcome ?: $row->candidate_status)),
            ];
        })->all();
    }

    private function decodeApproval(object $approval): object
    {
        $approval->candidate_ids = json_decode((string) $approval->candidate_ids, true, 512, JSON_THROW_ON_ERROR);
        $approval->candidate_snapshot = json_decode((string) $approval->candidate_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $approval->attestations = json_decode((string) $approval->attestations, true, 512, JSON_THROW_ON_ERROR);
        return $approval;
    }

    private function authorize(User $actor, int $tenantId): void
    {
        if ($tenantId < 1 || !$this->authorization->hasPermission(
            permissionSlug: 'governance.election.committee.decide',
            user: $actor,
            tenantId: $tenantId,
        )) {
            throw new AuthorizationException('Form 04 committee decision permission is required in this tenant.');
        }
    }
}
