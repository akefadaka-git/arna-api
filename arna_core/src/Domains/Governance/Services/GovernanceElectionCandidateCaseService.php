<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\FileManagement\Models\File;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Persisted candidate objections and appeals.
 *
 * Filing authority is resolved from canonical Person/account linkage and
 * active tenant access. Filing deadlines are configured from an authority-
 * backed election rule-set; no statutory period is inferred here.
 */
final class GovernanceElectionCandidateCaseService
{
    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    public function configureWindow(
        int $tenantId,
        int $electionId,
        string $caseType,
        User $actor,
        string $opensAt,
        string $closesAt,
        string $ruleSetVersion,
        string $ruleSetDigest,
        string $authorityReference,
    ): object {
        $this->authorize($actor, $tenantId, 'governance.election.manage');
        $this->assertCaseType($caseType);
        if (!preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})$/i', trim($opensAt))
            || !preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})$/i', trim($closesAt))
            || trim($ruleSetVersion) === ''
            || !preg_match('/^[a-f0-9]{64}$/i', $ruleSetDigest)
            || trim($authorityReference) === '') {
            throw ValidationException::withMessages(['window' => 'Explicit UTC-offset timestamps, a versioned SHA-256 rule digest and an authority reference are required.']);
        }
        $opens = (new \DateTimeImmutable($opensAt))->setTimezone(new \DateTimeZone('UTC'));
        $closes = (new \DateTimeImmutable($closesAt))->setTimezone(new \DateTimeZone('UTC'));
        if ($opens >= $closes) {
            throw ValidationException::withMessages(['closes_at' => 'The closing deadline must follow the opening time.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $caseType, $actor, $opens, $closes, $ruleSetVersion, $ruleSetDigest, $authorityReference): object {
            $election = DB::table('governance_elections')->where('tenant_id', $tenantId)->where('id', $electionId)->lockForUpdate()->first();
            if (!$election) {
                throw new NotFoundHttpException('Election not found in this tenant.');
            }
            if (!in_array($election->status, ['authorized', 'scheduled'], true)
                || empty($election->authority_evidence_id) || empty($election->authority_verified_by) || empty($election->authority_verified_at)
                || !hash_equals((string) $election->rule_set_version, $ruleSetVersion)
                || !hash_equals(strtolower((string) $election->rule_set_digest), strtolower($ruleSetDigest))
                || !hash_equals((string) $election->authority_reference, trim($authorityReference))) {
                throw new ConflictHttpException('The configured case window must match the election authority and approved rule-set snapshot.');
            }
            $existing = DB::table('governance_election_candidate_case_windows')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('case_type', $caseType)
                ->lockForUpdate()->first();
            if ($existing && $existing->status !== 'draft') {
                throw new ConflictHttpException('An opened or closed case filing window is immutable.');
            }
            $values = [
                'case_type' => $caseType,
                'status' => 'draft', 'opens_at' => $opens->format('Y-m-d H:i:s'),
                'closes_at' => $closes->format('Y-m-d H:i:s'),
                'rule_set_version' => $ruleSetVersion, 'rule_set_digest' => strtolower($ruleSetDigest),
                'authority_reference' => trim($authorityReference), 'created_by' => (int) $actor->getAuthIdentifier(),
                'version' => $existing ? ((int) $existing->version + 1) : 1,
                'updated_at' => now('UTC'),
            ];
            if ($existing) {
                DB::table('governance_election_candidate_case_windows')->where('id', $existing->id)->update($values);
                $id = (int) $existing->id;
            } else {
                $id = (int) DB::table('governance_election_candidate_case_windows')->insertGetId($values + [
                    'tenant_id' => $tenantId, 'election_id' => $electionId,
                    'created_at' => now('UTC'),
                ]);
            }
            $this->appendWindowEvent($tenantId, $electionId, $id, 'configured', $actor, [
                'case_type' => $caseType, 'opens_at' => $opens->format(DATE_ATOM),
                'closes_at' => $closes->format(DATE_ATOM), 'rule_set_version' => $ruleSetVersion,
                'rule_set_digest' => strtolower($ruleSetDigest), 'authority_reference' => trim($authorityReference),
            ]);
            return DB::table('governance_election_candidate_case_windows')->where('id', $id)->first();
        }, 3);
    }

    public function transitionWindow(int $tenantId, int $electionId, string $caseType, User $actor, int $expectedVersion, string $action, ?string $reason = null): object
    {
        $this->authorize($actor, $tenantId, 'governance.election.manage');
        $this->assertCaseType($caseType);
        if (!in_array($action, ['open', 'close'], true)) {
            throw ValidationException::withMessages(['action' => 'Unsupported case-window transition.']);
        }
        if ($action === 'close' && (mb_strlen(trim((string) $reason)) < 5 || mb_strlen((string) $reason) > 2000)) {
            throw ValidationException::withMessages(['reason' => 'A closure reason between 5 and 2000 characters is required.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $caseType, $actor, $expectedVersion, $action, $reason): object {
            $window = DB::table('governance_election_candidate_case_windows')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('case_type', $caseType)
                ->lockForUpdate()->first();
            if (!$window) {
                throw new NotFoundHttpException('Candidate case filing window not found.');
            }
            if ((int) $window->version !== $expectedVersion || $window->status !== ($action === 'open' ? 'draft' : 'open')) {
                throw new ConflictHttpException('The case filing window changed or is not in the expected state.');
            }
            $now = now('UTC');
            if ($action === 'open' && ($now->lt($window->opens_at) || $now->gte($window->closes_at))) {
                throw new ConflictHttpException('The configured filing period is not currently active.');
            }
            if ($action === 'open') {
                $election = DB::table('governance_elections')->where('tenant_id', $tenantId)
                    ->where('id', $electionId)->lockForUpdate()->first();
                if (!$election || !in_array($election->status, ['authorized', 'scheduled'], true)
                    || empty($election->authority_evidence_id) || empty($election->authority_verified_by) || empty($election->authority_verified_at)
                    || !hash_equals((string) $election->rule_set_version, (string) $window->rule_set_version)
                    || !hash_equals(strtolower((string) $election->rule_set_digest), strtolower((string) $window->rule_set_digest))
                    || !hash_equals((string) $election->authority_reference, (string) $window->authority_reference)) {
                    throw new ConflictHttpException('Election authority or approved rule-set evidence changed after case-window configuration.');
                }
            }
            $values = [
                'status' => $action === 'open' ? 'open' : 'closed',
                'version' => $expectedVersion + 1,
                'updated_at' => $now,
            ];
            if ($action === 'open') {
                $values['opened_by'] = (int) $actor->getAuthIdentifier();
                $values['opened_at'] = $now;
            } else {
                $values['closed_by'] = (int) $actor->getAuthIdentifier();
                $values['closed_at'] = $now;
                $values['closure_reason'] = trim((string) $reason);
            }
            DB::table('governance_election_candidate_case_windows')->where('id', $window->id)->update($values);
            $this->appendWindowEvent($tenantId, $electionId, (int) $window->id, $action === 'open' ? 'opened' : 'closed', $actor, $values);
            return DB::table('governance_election_candidate_case_windows')->where('id', $window->id)->first();
        }, 3);
    }

    public function listMine(int $tenantId, User $actor): array
    {
        $personId = $this->resolvePerson($tenantId, $actor);
        return DB::table('governance_election_candidate_cases as c')
            ->join('governance_elections as e', function ($join) use ($tenantId): void {
                $join->on('e.id', '=', 'c.election_id')->where('e.tenant_id', '=', $tenantId);
            })
            ->where('c.tenant_id', $tenantId)->where('c.filer_person_id', $personId)
            ->orderByDesc('c.filed_at')->get(['c.*', 'e.code as election_code', 'e.title_en as election_title_en', 'e.title_am as election_title_am'])
            ->all();
    }

    public function listWindows(int $tenantId, int $electionId, User $actor): array
    {
        $this->authorize($actor, $tenantId, 'governance.election.view');
        $this->assertElection($tenantId, $electionId);
        return DB::table('governance_election_candidate_case_windows')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->orderBy('case_type')->get()->all();
    }

    public function listWindowsForActor(int $tenantId, int $electionId, User $actor): array
    {
        $personId = $this->resolvePerson($tenantId, $actor);
        $hasCandidate = DB::table('governance_election_candidates')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('person_id', $personId)->exists();
        $hasShareholder = DB::table('shareholders')->where('tenant_id', $tenantId)
            ->where('shareholder_type', 'individual')->where('person_id', $personId)
            ->where('user_id', (int) $actor->getAuthIdentifier())->where('is_active', true)
            ->whereNull('deleted_at')->exists();
        if (!$hasCandidate && !$hasShareholder) {
            throw new AuthorizationException('Only a candidate or active individual shareholder may inspect candidate case filing periods.');
        }
        $this->assertElection($tenantId, $electionId);
        return DB::table('governance_election_candidate_case_windows')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->where('status', 'open')->where('opens_at', '<=', now('UTC'))->where('closes_at', '>', now('UTC'))
            ->orderBy('case_type')->get()->all();
    }

    public function listForElection(int $tenantId, int $electionId, User $actor): array
    {
        $this->authorize($actor, $tenantId, 'governance.election.committee.decide');
        $this->assertElection($tenantId, $electionId);
        $cases = DB::table('governance_election_candidate_cases as c')
            ->join('governance_election_candidates as candidate', function ($join): void {
                $join->on('candidate.id', '=', 'c.candidate_id')
                    ->on('candidate.tenant_id', '=', 'c.tenant_id')
                    ->on('candidate.election_id', '=', 'c.election_id');
            })
            ->where('c.tenant_id', $tenantId)->where('c.election_id', $electionId)
            ->orderByDesc('c.filed_at')->get(['c.*', 'candidate.person_id as candidate_person_id', 'candidate.status as candidate_status']);
        return $cases->map(function (object $case) use ($tenantId, $electionId): object {
            $case->evidence = DB::table('governance_election_candidate_case_evidence')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('case_id', $case->id)
                ->orderBy('id')->get()->all();
            $case->decisions = DB::table('governance_election_candidate_case_decisions')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('case_id', $case->id)
                ->orderBy('aggregate_version')->get()->all();
            return $case;
        })->all();
    }

    public function fileCase(int $tenantId, int $electionId, int $candidateId, string $caseType, User $actor, string $idempotencyKey, string $grounds, array $evidenceFileIds): object
    {
        $this->assertCaseType($caseType);
        if (trim($idempotencyKey) === '' || mb_strlen($idempotencyKey) > 100
            || mb_strlen(trim($grounds)) < 20 || mb_strlen($grounds) > 10000
            || count($evidenceFileIds) < 1 || count($evidenceFileIds) > 10) {
            throw ValidationException::withMessages(['case' => 'A unique idempotency key, reasoned grounds (20–10000 characters), and 1–10 evidence files are required.']);
        }
        $personId = $this->resolvePerson($tenantId, $actor);
        $actorId = (int) $actor->getAuthIdentifier();
        $payloadDigest = hash('sha256', json_encode([
            'tenant_id' => $tenantId, 'election_id' => $electionId, 'candidate_id' => $candidateId,
            'case_type' => $caseType, 'person_id' => $personId, 'grounds' => trim($grounds),
            'evidence_file_ids' => array_values(array_unique(array_map('intval', $evidenceFileIds))),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($tenantId, $electionId, $candidateId, $caseType, $actor, $actorId, $personId, $idempotencyKey, $grounds, $evidenceFileIds, $payloadDigest): object {
            $currentPersonId = $this->resolvePerson($tenantId, $actor);
            if ($currentPersonId !== $personId) {
                throw new AuthorizationException('The authenticated Person-to-user tenant identity changed during case filing.');
            }
            $existing = DB::table('governance_election_candidate_cases')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('case_type', $caseType)->where('filed_by_user_id', $actorId)
                ->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                if (!hash_equals($existing->payload_digest, $payloadDigest)) {
                    throw new ConflictHttpException('The idempotency key was already used for a different candidate case payload.');
                }
                return $existing;
            }
            $candidate = DB::table('governance_election_candidates')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('id', $candidateId)
                ->lockForUpdate()->first();
            if (!$candidate) {
                throw new NotFoundHttpException('Candidate not found in this tenant and election.');
            }
            $candidateIdentityActive = DB::table('people as p')
                ->join('person_tenant_accesses as a', function ($join) use ($tenantId): void {
                    $join->on('a.person_id', '=', 'p.id')->where('a.tenant_id', '=', $tenantId)->where('a.status', '=', 'active');
                })->where('p.id', (int) $candidate->person_id)->where('p.status', 'active')->whereNull('p.deleted_at')->exists();
            if (!$candidateIdentityActive) {
                throw new ConflictHttpException('The candidate no longer has active canonical Person access in this tenant.');
            }
            $window = DB::table('governance_election_candidate_case_windows')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('case_type', $caseType)
                ->where('status', 'open')->lockForUpdate()->first();
            if (!$window || now('UTC')->lt($window->opens_at) || now('UTC')->gte($window->closes_at)) {
                throw new ConflictHttpException('The authority-backed filing deadline is not open.');
            }
            $election = DB::table('governance_elections')->where('tenant_id', $tenantId)->where('id', $electionId)->first();
            if (!$election || !in_array($election->status, ['authorized', 'scheduled'], true)
                || !hash_equals((string) $election->rule_set_version, (string) $window->rule_set_version)
                || !hash_equals(strtolower((string) $election->rule_set_digest), strtolower((string) $window->rule_set_digest))
                || !hash_equals((string) $election->authority_reference, (string) $window->authority_reference)) {
                throw new ConflictHttpException('Election authority or rule-set evidence no longer matches this filing window.');
            }

            if ($caseType === 'objection') {
                $isShareholder = DB::table('shareholders')->where('tenant_id', $tenantId)
                    ->where('shareholder_type', 'individual')->where('person_id', $personId)
                    ->where('user_id', $actorId)->where('is_active', true)->whereNull('deleted_at')->count() === 1;
                if (!$isShareholder || (int) $candidate->person_id === $personId) {
                    throw new AuthorizationException('An objection requires one active individual-shareholder identity and cannot be filed against the filer.');
                }
            } else {
                $hasAdverseDecision = DB::table('governance_election_candidate_decisions')
                    ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                    ->where('candidate_id', $candidateId)->where('outcome', 'ineligible')->exists();
                if ((int) $candidate->person_id !== $personId || $candidate->status !== 'ineligible' || !$hasAdverseDecision) {
                    throw new AuthorizationException('An appeal may be filed only by the candidate against their own persisted ineligible decision.');
                }
            }

            $id = (int) DB::table('governance_election_candidate_cases')->insertGetId([
                'tenant_id' => $tenantId, 'election_id' => $electionId, 'candidate_id' => $candidateId,
                'filer_person_id' => $personId, 'filed_by_user_id' => $actorId, 'case_type' => $caseType,
                'status' => 'submitted', 'idempotency_key' => $idempotencyKey, 'payload_digest' => $payloadDigest,
                'rule_set_version' => $window->rule_set_version, 'rule_set_digest' => $window->rule_set_digest,
                'authority_reference' => $window->authority_reference, 'grounds' => trim($grounds),
                'filed_at' => now('UTC'), 'version' => 1, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            foreach (array_values(array_unique(array_map('intval', $evidenceFileIds))) as $fileId) {
                $file = File::query()->where('tenant_id', $tenantId)->whereKey($fileId)
                    ->where('status', 'published')->whereNull('deleted_at')->first();
                if (!$file || ((int) $file->user_id !== $actorId && !$file->is_public)) {
                    throw ValidationException::withMessages(['evidence_file_ids' => 'Every evidence file must be published, active, tenant-owned and uploaded by the filer or explicitly public.']);
                }
                $metadataDigest = hash('sha256', json_encode([
                    'file_id' => $fileId, 'tenant_id' => $tenantId, 'name' => $file->original_name,
                    'size' => $file->size, 'mime_type' => $file->mime_type, 'version' => $file->version,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                DB::table('governance_election_candidate_case_evidence')->insert([
                    'tenant_id' => $tenantId, 'election_id' => $electionId, 'case_id' => $id,
                    'file_id' => $fileId, 'evidence_type' => 'supporting', 'metadata_digest' => $metadataDigest,
                    'attached_by_user_id' => $actorId, 'attached_at' => now('UTC'),
                    'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
            }
            $this->appendCaseEvent($tenantId, $electionId, $id, 'filed', $actor, [
                'case_type' => $caseType, 'candidate_id' => $candidateId, 'filer_person_id' => $personId,
                'rule_set_version' => $window->rule_set_version, 'rule_set_digest' => $window->rule_set_digest,
                'authority_reference' => $window->authority_reference, 'evidence_file_count' => count($evidenceFileIds),
                'payload_digest' => $payloadDigest,
            ]);
            return DB::table('governance_election_candidate_cases')->where('id', $id)->first();
        }, 3);
    }

    public function reviewCase(int $tenantId, int $electionId, int $caseId, User $actor, int $expectedVersion): object
    {
        return DB::transaction(function () use ($tenantId, $electionId, $caseId, $actor, $expectedVersion): object {
            $this->assertReviewer($tenantId, $electionId, $actor, $caseId);
            $case = DB::table('governance_election_candidate_cases')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $caseId)->lockForUpdate()->first();
            if (!$case) throw new NotFoundHttpException('Candidate case not found.');
            if ((int) $case->version !== $expectedVersion || $case->status !== 'submitted') {
                throw new ConflictHttpException('Candidate case has changed or is not awaiting review.');
            }
            DB::table('governance_election_candidate_cases')->where('id', $caseId)->update([
                'status' => 'under_review', 'version' => $expectedVersion + 1, 'updated_at' => now('UTC'),
            ]);
            $this->appendCaseEvent($tenantId, $electionId, $caseId, 'review_started', $actor, ['version' => $expectedVersion + 1]);
            return DB::table('governance_election_candidate_cases')->where('id', $caseId)->first();
        }, 3);
    }

    public function decideCase(int $tenantId, int $electionId, int $caseId, User $actor, int $expectedVersion, string $outcome, string $rationale, array $evidenceIds): object
    {
        if (!in_array($outcome, ['upheld', 'dismissed'], true) || mb_strlen(trim($rationale)) < 10 || mb_strlen($rationale) > 2000 || count($evidenceIds) < 1) {
            throw ValidationException::withMessages(['decision' => 'A supported outcome, reasoned rationale and at least one case evidence reference are required.']);
        }
        return DB::transaction(function () use ($tenantId, $electionId, $caseId, $actor, $expectedVersion, $outcome, $rationale, $evidenceIds): object {
            $this->assertReviewer($tenantId, $electionId, $actor, $caseId);
            $case = DB::table('governance_election_candidate_cases')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $caseId)->lockForUpdate()->first();
            if (!$case) throw new NotFoundHttpException('Candidate case not found.');
            if ((int) $case->version !== $expectedVersion || $case->status !== 'under_review') {
                throw new ConflictHttpException('Candidate case has changed or is not under review.');
            }
            $evidence = DB::table('governance_election_candidate_case_evidence')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('case_id', $caseId)
                ->whereIn('id', array_map('intval', $evidenceIds))->get();
            if ($evidence->count() !== count(array_unique(array_map('intval', $evidenceIds)))) {
                throw ValidationException::withMessages(['evidence_ids' => 'Decision references must belong to this case and tenant.']);
            }
            $version = $expectedVersion + 1;
            DB::table('governance_election_candidate_case_decisions')->insert([
                'tenant_id' => $tenantId, 'election_id' => $electionId, 'case_id' => $caseId,
                'outcome' => $outcome, 'rationale' => trim($rationale),
                'evidence_references' => json_encode(array_values($evidenceIds), JSON_THROW_ON_ERROR),
                'decided_by_user_id' => (int) $actor->getAuthIdentifier(),
                'aggregate_version' => $version, 'decided_at' => now('UTC'),
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            DB::table('governance_election_candidate_cases')->where('id', $caseId)->update([
                'status' => $outcome, 'version' => $version, 'updated_at' => now('UTC'),
            ]);
            $this->appendCaseEvent($tenantId, $electionId, $caseId, 'decided', $actor, [
                'outcome' => $outcome, 'rationale' => trim($rationale), 'evidence_ids' => array_values($evidenceIds),
                'aggregate_version' => $version,
            ]);
            return DB::table('governance_election_candidate_cases')->where('id', $caseId)->first();
        }, 3);
    }

    private function assertReviewer(int $tenantId, int $electionId, User $actor, int $caseId): void
    {
        $this->authorize($actor, $tenantId, 'governance.election.committee.decide');
        $case = DB::table('governance_election_candidate_cases')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('id', $caseId)->first();
        if (!$case) throw new NotFoundHttpException('Candidate case not found.');
        $member = DB::table('governance_election_committee_members')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('user_id', (int) $actor->getAuthIdentifier())
            ->where('status', 'active')->lockForUpdate()->first();
        if (!$member) {
            throw new AuthorizationException('An active election committee appointment is required.');
        }
        $candidatePersonId = (int) DB::table('governance_election_candidates')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('id', $case->candidate_id)->value('person_id');
        $activePersonAccess = DB::table('person_tenant_accesses')
            ->where('tenant_id', $tenantId)->where('person_id', (int) $member->person_id)
            ->where('status', 'active')->exists();
        if (!$activePersonAccess) {
            throw new AuthorizationException('The appointed committee Person no longer has active access to this tenant.');
        }
        $election = DB::table('governance_elections')->where('tenant_id', $tenantId)
            ->where('id', $electionId)->first();
        if (!$election || !in_array($election->status, ['authorized', 'scheduled'], true)
            || empty($election->authority_evidence_id) || empty($election->authority_verified_by) || empty($election->authority_verified_at)
            || !hash_equals((string) $election->rule_set_version, (string) $case->rule_set_version)
            || !hash_equals(strtolower((string) $election->rule_set_digest), strtolower((string) $case->rule_set_digest))
            || !hash_equals((string) $election->authority_reference, (string) $case->authority_reference)) {
            throw new AuthorizationException('The case authority or approved rule-set snapshot is no longer current.');
        }
        $scope = (string) ($member->recusal_scope ?? 'all');
        $recusedForCase = $member->recused_at !== null
            && ($scope === 'all' || $scope === 'candidate:' . $candidatePersonId);
        $isNominator = DB::table('governance_election_nomination_submissions as n')
            ->join('shareholders as s', function ($join) use ($tenantId, $member): void {
                $join->on('s.id', '=', 'n.nominated_by_shareholder_id')
                    ->where('s.tenant_id', '=', $tenantId)
                    ->where('s.person_id', '=', (int) $member->person_id);
            })->where('n.tenant_id', $tenantId)->where('n.election_id', $electionId)
            ->where('n.candidate_id', $case->candidate_id)->exists();
        if ($recusedForCase || (int) $member->person_id === (int) $case->filer_person_id
            || (int) $member->person_id === $candidatePersonId || $isNominator) {
            throw new AuthorizationException('A candidate, filer, nominator or recused committee member cannot review this case.');
        }
    }

    private function resolvePerson(int $tenantId, User $actor): int
    {
        $rows = DB::table('people as p')->join('person_tenant_accesses as a', function ($join) use ($tenantId): void {
            $join->on('a.person_id', '=', 'p.id')->where('a.tenant_id', '=', $tenantId)->where('a.status', '=', 'active');
        })->where('p.user_id', (int) $actor->getAuthIdentifier())->where('p.status', 'active')
            ->whereNull('p.deleted_at')->limit(2)->get(['p.id']);
        if ($rows->count() !== 1) throw new AuthorizationException('The account must resolve to exactly one active canonical Person in this tenant.');
        return (int) $rows->first()->id;
    }

    private function assertElection(int $tenantId, int $electionId): void
    {
        if (!DB::table('governance_elections')->where('tenant_id', $tenantId)->where('id', $electionId)->exists()) {
            throw new NotFoundHttpException('Election not found in this tenant.');
        }
    }

    private function assertCaseType(string $caseType): void
    {
        if (!in_array($caseType, ['objection', 'appeal'], true)) throw ValidationException::withMessages(['case_type' => 'Case type must be objection or appeal.']);
    }

    private function authorize(User $actor, int $tenantId, string $permission): void
    {
        if (!$this->authorization->hasPermission(permissionSlug: $permission, user: $actor, tenantId: $tenantId)) {
            throw new AuthorizationException('The required election permission is not granted in this tenant.');
        }
    }

    private function appendWindowEvent(int $tenantId, int $electionId, int $windowId, string $eventType, User $actor, array $payload): void
    {
        $this->appendAuditRow('governance_election_candidate_case_window_events', 'window_id', $tenantId, $electionId, $windowId, $eventType, $actor, $payload);
    }

    private function appendCaseEvent(int $tenantId, int $electionId, int $caseId, string $eventType, User $actor, array $payload): void
    {
        $this->appendAuditRow('governance_election_candidate_case_events', 'case_id', $tenantId, $electionId, $caseId, $eventType, $actor, $payload);
    }

    private function appendAuditRow(string $table, string $foreignKey, int $tenantId, int $electionId, int $aggregateId, string $eventType, User $actor, array $payload): void
    {
        $sequence = (int) DB::table($table)->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->where($foreignKey, $aggregateId)->max('sequence') + 1;
        DB::table($table)->insert([
            'tenant_id' => $tenantId, 'election_id' => $electionId, $foreignKey => $aggregateId,
            'sequence' => $sequence, 'event_type' => $eventType, 'actor_user_id' => (int) $actor->getAuthIdentifier(),
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'occurred_at' => now('UTC'), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
        ]);
    }
}
