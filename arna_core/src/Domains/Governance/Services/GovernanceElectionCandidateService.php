<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Audit\Services\AuditService;
use RuntimeException;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceElection;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceElectionCandidate;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceElectionNominationWindow;
use MaaleArna\Arna\Core\Domains\FileManagement\Services\FileService;
use MaaleArna\Arna\Core\Exceptions\FileException;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCommitteeSecurityContract;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class GovernanceElectionCandidateService
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly GovernanceElectionCommitteeSecurityContract $committeeSecurity,
        private readonly FileService $files,
        private readonly AuditService $audit,
    ) {
    }

    public function configureNominationWindow(
        int $tenantId,
        int $electionId,
        User $actor,
        string $opensAt,
        string $closesAt,
        string $ruleSetVersion,
        string $ruleSetDigest,
        string $authorityReference,
    ): GovernanceElectionNominationWindow {
        $this->authorize($actor, $tenantId, 'governance.election.manage');
        if (!preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})$/i', trim($opensAt))
            || !preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})$/i', trim($closesAt))
            || trim($ruleSetVersion) === '' || !preg_match('/^[a-f0-9]{64}$/i', $ruleSetDigest)
            || trim($authorityReference) === '') {
            throw ValidationException::withMessages(['nomination_window' => 'Opening and closing timestamps must include an explicit UTC offset; a versioned SHA-256 rule-set digest and authoritative source reference are also required.']);
        }
        $opensInput = new \DateTimeImmutable($opensAt);
        $closesInput = new \DateTimeImmutable($closesAt);

        return DB::transaction(function () use ($tenantId, $electionId, $actor, $opensInput, $closesInput, $ruleSetVersion, $ruleSetDigest, $authorityReference): GovernanceElectionNominationWindow {
            $election = GovernanceElection::query()->forTenant($tenantId)->whereKey($electionId)->lockForUpdate()->first();
            if (!$election) {
                throw new NotFoundHttpException('Election not found in this tenant.');
            }
            if (!in_array($election->status, ['authorized', 'scheduled'], true)
                || blank($election->rule_set_version) || blank($election->rule_set_digest)
                || !hash_equals((string) $election->rule_set_version, $ruleSetVersion)
                || !hash_equals(strtolower((string) $election->rule_set_digest), strtolower($ruleSetDigest))
                || blank($election->authority_reference)
                || !hash_equals((string) $election->authority_reference, trim($authorityReference))) {
                throw new ConflictHttpException('The election must be authorized with the same authoritative, versioned rule set before nomination intake can be configured.');
            }

            $timezone = new \DateTimeZone('UTC');
            $opens = $opensInput->setTimezone($timezone);
            $closes = $closesInput->setTimezone($timezone);
            if ($opens >= $closes) {
                throw ValidationException::withMessages(['nomination_window' => 'The opening time must precede the closing time.']);
            }
            $window = GovernanceElectionNominationWindow::query()
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->lockForUpdate()->first();
            if ($window && $window->status !== 'draft') {
                throw new ConflictHttpException('An opened or closed nomination window is immutable.');
            }
            $values = [
                'status' => 'draft',
                'opens_at' => $opens->format('Y-m-d H:i:s'),
                'closes_at' => $closes->format('Y-m-d H:i:s'),
                'rule_set_version' => $ruleSetVersion,
                'rule_set_digest' => strtolower($ruleSetDigest),
                'authority_reference' => trim($authorityReference),
                'created_by' => (int) $actor->getAuthIdentifier(),
                'version' => $window ? ((int) $window->version + 1) : 1,
            ];
            if ($window) {
                $window->fill($values);
                $window->save();
            } else {
                $window = GovernanceElectionNominationWindow::query()->create($values + [
                    'tenant_id' => $tenantId,
                    'election_id' => $electionId,
                ]);
            }
            $window->refresh();
            $this->appendWindowEvent($tenantId, $electionId, (int) $window->id, 'configured', $actor, [
                'opens_at' => $window->opens_at?->toIso8601String(),
                'closes_at' => $window->closes_at?->toIso8601String(),
                'rule_set_version' => $window->rule_set_version,
                'rule_set_digest' => $window->rule_set_digest,
                'authority_reference' => $window->authority_reference,
            ]);
            return $window;
        });
    }

    public function openNominationWindow(int $tenantId, int $electionId, User $actor, int $expectedVersion): GovernanceElectionNominationWindow
    {
        $this->authorize($actor, $tenantId, 'governance.election.manage');
        return DB::transaction(function () use ($tenantId, $electionId, $actor, $expectedVersion): GovernanceElectionNominationWindow {
            // Keep the same election -> nomination-window lock order used by
            // configureNominationWindow() and submitNomination() to prevent
            // a boundary-time deadlock while intake is being activated.
            $election = GovernanceElection::query()->forTenant($tenantId)->whereKey($electionId)->lockForUpdate()->first();
            if (!$election) {
                throw new NotFoundHttpException('Election not found in this tenant.');
            }
            $window = GovernanceElectionNominationWindow::query()->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->lockForUpdate()->first();
            if (!$window) {
                throw new NotFoundHttpException('Nomination window is not configured.');
            }
            if ((int) $window->version !== $expectedVersion || $window->status !== 'draft') {
                throw new ConflictHttpException('Nomination window changed or is not in draft state.');
            }
            $now = now('UTC');
            if (!$this->isWithinWindow($window)) {
                throw new ConflictHttpException('The configured opening time has not arrived or the closing time has passed.');
            }
            if (!$election || !in_array($election->status, ['authorized', 'scheduled'], true)
                || !hash_equals((string) $election->rule_set_version, (string) $window->rule_set_version)
                || !hash_equals(strtolower((string) $election->rule_set_digest), strtolower((string) $window->rule_set_digest))) {
                throw new ConflictHttpException('Election authority or rule-set evidence no longer matches the configured nomination window.');
            }
            $window->status = 'open';
            $window->opened_by = (int) $actor->getAuthIdentifier();
            $window->opened_at = $now;
            $window->version = $expectedVersion + 1;
            $window->save();
            $window->refresh();
            $this->appendWindowEvent($tenantId, $electionId, (int) $window->id, 'opened', $actor, [
                'opened_at' => $window->opened_at?->toIso8601String(),
                'aggregate_version' => (int) $window->version,
            ]);
            return $window;
        });
    }

    public function closeNominationWindow(int $tenantId, int $electionId, User $actor, int $expectedVersion, string $reason): GovernanceElectionNominationWindow
    {
        $this->authorize($actor, $tenantId, 'governance.election.manage');
        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'A meaningful closure reason is required.']);
        }
        return DB::transaction(function () use ($tenantId, $electionId, $actor, $expectedVersion, $reason): GovernanceElectionNominationWindow {
            $window = GovernanceElectionNominationWindow::query()->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->lockForUpdate()->first();
            if (!$window) {
                throw new NotFoundHttpException('Nomination window not found.');
            }
            if ($window->status !== 'open' || (int) $window->version !== $expectedVersion) {
                throw new ConflictHttpException('Nomination window is not open or its version is stale.');
            }
            $window->status = 'closed';
            $window->closed_by = (int) $actor->getAuthIdentifier();
            $window->closed_at = now('UTC');
            $window->closure_reason = trim($reason);
            $window->version = $expectedVersion + 1;
            $window->save();
            $window->refresh();
            $this->appendWindowEvent($tenantId, $electionId, (int) $window->id, 'closed', $actor, [
                'closed_at' => $window->closed_at?->toIso8601String(),
                'reason' => trim($reason),
                'aggregate_version' => (int) $window->version,
            ]);
            return $window;
        });
    }

    public function getNominationWindow(int $tenantId, int $electionId, User $actor): ?GovernanceElectionNominationWindow
    {
        $this->authorize($actor, $tenantId, 'governance.election.view');
        GovernanceElection::query()->forTenant($tenantId)->whereKey($electionId)->firstOrFail();

        return GovernanceElectionNominationWindow::query()
            ->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)
            ->first();
    }

    public function submitNomination(
        int $tenantId,
        int $electionId,
        User $actor,
        int $candidatePersonId,
        string $idempotencyKey,
        ?string $statement = null,
        ?int $nominatorShareholderId = null,
        array $form = [],
    ): object {
        if (trim($idempotencyKey) === '' || mb_strlen($idempotencyKey) > 100) {
            throw ValidationException::withMessages(['idempotency_key' => 'A non-empty idempotency key of at most 100 characters is required.']);
        }
        if ($statement !== null && mb_strlen($statement) > 10000) {
            throw ValidationException::withMessages(['statement' => 'The nomination statement exceeds 10,000 characters.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $actor, $candidatePersonId, $idempotencyKey, $statement, $nominatorShareholderId, $form): object {
            $election = GovernanceElection::query()->forTenant($tenantId)->whereKey($electionId)->lockForUpdate()->first();
            if (!$election) {
                throw new NotFoundHttpException('Election not found in this tenant.');
            }
            $window = GovernanceElectionNominationWindow::query()->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->lockForUpdate()->first();
            if (!$window || $window->status !== 'open' || !$this->isWithinWindow($window)
                || !in_array($election->status, ['authorized', 'scheduled'], true)) {
                throw new ConflictHttpException('The authoritative nomination window is not open.');
            }
            if (!hash_equals(strtolower((string) $election->rule_set_digest), strtolower((string) $window->rule_set_digest))
                || !hash_equals((string) $election->rule_set_version, (string) $window->rule_set_version)) {
                throw new ConflictHttpException('Nomination rule-set evidence has changed; intake is blocked.');
            }

            $nominator = $nominatorShareholderId !== null
                ? $this->resolveSelectedNominator($tenantId, $electionId, $actor, $nominatorShareholderId)
                : $this->resolveNominator($tenantId, $actor);
            $person = DB::table('people')->where('id', $candidatePersonId)->where('status', 'active')
                ->whereNull('deleted_at')->lockForUpdate()->first();
            if (!$person || !DB::table('person_tenant_accesses')->where('person_id', $candidatePersonId)
                ->where('tenant_id', $tenantId)->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['candidate_person_id' => 'Candidate must be an active canonical Person with active access to this tenant.']);
            }

            $candidateShareholders = DB::table('shareholders')->where('tenant_id', $tenantId)
                ->where('person_id', $candidatePersonId)->where('is_active', true)->whereNull('deleted_at')
                ->limit(2)->get(['id', 'shareholder_type', 'person_id']);
            if ($candidateShareholders->count() > 1) {
                throw ValidationException::withMessages(['candidate_person_id' => 'Candidate Person has ambiguous active shareholder links; intake fails closed.']);
            }
            if ($candidateShareholders->count() === 1 && $candidateShareholders->first()->shareholder_type !== 'individual') {
                throw ValidationException::withMessages(['candidate_person_id' => 'A legal entity cannot be registered as a natural-person candidate.']);
            }

            $selfNomination = $nominator->shareholder_type === 'individual'
                && (int) ($nominator->person_id ?? 0) === $candidatePersonId
                && (int) ($nominator->user_id ?? 0) === (int) $actor->getAuthIdentifier()
                && (int) ($person->user_id ?? 0) === (int) $actor->getAuthIdentifier();

            $key = hash('sha256', trim($idempotencyKey));
            $submissionChannel = 'electronic';
            $sourceReference = 'NOMINATION-RECEIPT-' . $key;
            $payloadDigest = hash('sha256', json_encode([
                'tenant_id' => $tenantId,
                'election_id' => $electionId,
                'candidate_person_id' => $candidatePersonId,
                'nominator_shareholder_id' => (int) $nominator->id,
                'submitted_by_user_id' => (int) $actor->getAuthIdentifier(),
                'self_nomination' => $selfNomination,
                'submission_channel' => $submissionChannel,
                'source_reference' => $sourceReference,
                'statement' => $statement,
                'form' => $form,
                'rule_set_version' => (string) $window->rule_set_version,
                'rule_set_digest' => (string) $window->rule_set_digest,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            $existing = DB::table('governance_election_nomination_submissions')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('idempotency_key', $key)->first();
            if ($existing) {
                if (!hash_equals((string) $existing->payload_digest, $payloadDigest)) {
                    throw new ConflictHttpException('Idempotency key was already used for a different nomination payload.');
                }
                $existingCommitteeStatus = (string) ($existing->committee_status ?? 'pending_receipt');
                $hasCommitteeReceiptEvent = DB::table('governance_election_nomination_events')
                    ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                    ->where('nomination_submission_id', (int) $existing->id)
                    ->where('event_type', 'committee_status.updated')->exists();
                $legacyAutoReceipt = $existingCommitteeStatus === 'received' && !$hasCommitteeReceiptEvent;
                return (object) [
                    'id' => (int) $existing->id,
                    'candidate_id' => (int) $existing->candidate_id,
                    'nominated_by_shareholder_id' => (int) $existing->nominated_by_shareholder_id,
                    'status' => $existing->status,
                    'self_nomination' => (bool) $existing->self_nomination,
                    'submission_channel' => $existing->submission_channel,
                    'source_reference' => $existing->source_reference,
                    'submitted_at' => $existing->submitted_at,
                    'application_number' => $existing->application_number ?? null,
                    'committee_status' => $legacyAutoReceipt ? 'pending_receipt' : $existingCommitteeStatus,
                    'committee_received_at' => $legacyAutoReceipt ? null : ($existing->committee_received_at ?? null),
                    'committee_received_by_name' => $legacyAutoReceipt ? null : ($existing->committee_received_by_name ?? null),
                ];
            }

            $candidate = GovernanceElectionCandidate::query()->firstOrCreate(
                ['tenant_id' => $tenantId, 'election_id' => $electionId, 'person_id' => $candidatePersonId],
                ['status' => 'intake_pending', 'consent_status' => 'pending', 'version' => 1],
            );
            $candidateWasCreated = $candidate->wasRecentlyCreated;
            $candidate = GovernanceElectionCandidate::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();

            $duplicate = DB::table('governance_election_nomination_submissions')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('candidate_id', $candidate->id)
                ->where('nominated_by_shareholder_id', $nominator->id)->exists();
            if ($duplicate) {
                throw new ConflictHttpException('This shareholder has already submitted a nomination for this candidate. Use the correction or withdrawal process.');
            }

            if ($form !== []) {
                $candidate->candidate_phone = trim((string) ($form['candidate_phone'] ?? '')) ?: null;
                $candidate->candidate_address = trim((string) ($form['candidate_address'] ?? '')) ?: null;
                $candidate->education_level = trim((string) ($form['education_level'] ?? '')) ?: null;
                $candidate->work_experience = trim((string) ($form['work_experience'] ?? '')) ?: null;
                $candidate->candidate_signature = trim((string) ($form['candidate_signature'] ?? ''));
                $candidate->candidate_signed_date = $form['candidate_signed_date'] ?? now('Africa/Addis_Ababa')->toDateString();
                $candidate->candidate_confirmed_at = now('UTC');
                if (!$candidateWasCreated) {
                    $candidate->version = (int) $candidate->version + 1;
                }
                $candidate->save();
            }

            $submissionId = DB::table('governance_election_nomination_submissions')->insertGetId([
                'tenant_id' => $tenantId,
                'election_id' => $electionId,
                'candidate_id' => $candidate->id,
                'nominated_by_shareholder_id' => $nominator->id,
                'submitted_by_user_id' => $actor->getAuthIdentifier(),
                'self_nomination' => $selfNomination,
                'status' => 'submitted',
                'idempotency_key' => $key,
                'payload_digest' => $payloadDigest,
                'rule_set_version' => $window->rule_set_version,
                'rule_set_digest' => $window->rule_set_digest,
                'submission_channel' => $submissionChannel,
                'source_reference' => $sourceReference,
                'statement' => $statement,
                'nominator_phone' => trim((string) ($form['nominator_phone'] ?? '')) ?: null,
                'nominator_signature' => isset($form['nominator_signature']) ? trim((string) $form['nominator_signature']) : null,
                'nominator_signed_date' => $form['nominator_signed_date'] ?? null,
                'nominator_signed_at' => isset($form['nominator_signed_date']) ? now('UTC') : null,
                'committee_status' => 'pending_receipt',
                'committee_received_at' => null,
                'committee_received_by_user_id' => null,
                'committee_received_by_name' => null,
                'submitted_at' => now('UTC'),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $applicationNumber = sprintf('ARNA-EL-%d-%06d', $electionId, $submissionId);
            DB::table('governance_election_nomination_submissions')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('id', $submissionId)
                ->update(['application_number' => $applicationNumber, 'updated_at' => now('UTC')]);

            $this->appendNominationEvent($tenantId, $electionId, (int) $candidate->id, $submissionId, 'submitted', $actor, [
                'payload_digest' => $payloadDigest,
                'application_number' => $applicationNumber,
                'committee_status' => 'pending_receipt',
                'rule_set_version' => $window->rule_set_version,
                'rule_set_digest' => $window->rule_set_digest,
                'idempotency_key' => $key,
            ]);
            $this->appendCandidateEvent($tenantId, $electionId, (int) $candidate->id, 'nomination.submitted', $actor, [
                'nomination_submission_id' => $submissionId,
                'nominated_by_shareholder_id' => (int) $nominator->id,
                'self_nomination' => $selfNomination,
                'submission_channel' => $submissionChannel,
                'source_reference' => $sourceReference,
            ]);
            return (object) [
                'id' => $submissionId,
                'candidate_id' => (int) $candidate->id,
                'nominated_by_shareholder_id' => (int) $nominator->id,
                'status' => 'submitted',
                'self_nomination' => $selfNomination,
                'submission_channel' => $submissionChannel,
                'source_reference' => $sourceReference,
                'submitted_at' => now('UTC')->toDateTimeString(),
                'application_number' => $applicationNumber,
                'committee_status' => 'pending_receipt',
                'committee_received_at' => null,
                'committee_received_by_name' => null,
            ];
        });
    }

    public function searchNominationCandidates(int $tenantId, int $electionId, User $actor, string $search): array
    {
        GovernanceElection::query()->forTenant($tenantId)->whereKey($electionId)->firstOrFail();
        if (!$this->canUseNominationForm($tenantId, $electionId, $actor)) {
            throw new AuthorizationException('An active shareholder identity or election nomination authority is required.');
        }
        $search = trim($search);
        if (mb_strlen($search) < 2 || mb_strlen($search) > 100) {
            throw ValidationException::withMessages(['q' => 'Enter at least two characters to search.']);
        }
        $like = '%' . addcslashes($search, '%_\\\\') . '%';
        return DB::table('people as person')
            ->join('person_tenant_accesses as access', function ($join) use ($tenantId): void {
                $join->on('access.person_id', '=', 'person.id')
                    ->where('access.tenant_id', '=', $tenantId)->where('access.status', '=', 'active');
            })
            ->leftJoin('users as account', 'account.id', '=', 'person.user_id')
            ->where('person.status', 'active')->whereNull('person.deleted_at')
            ->where(function ($query) use ($like): void {
                foreach (['first_name_am', 'father_name_am', 'grandfather_name_am', 'first_name_en', 'father_name_en', 'grandfather_name_en', 'public_id'] as $column) {
                    $query->orWhere('person.' . $column, 'like', $like);
                }
            })
            ->select([
                'person.id', 'person.public_id', 'person.first_name_am', 'person.father_name_am', 'person.grandfather_name_am',
                'person.first_name_en', 'person.father_name_en', 'person.grandfather_name_en',
                'account.phone', 'account.address',
            ])
            ->orderBy('person.first_name_am')->limit(12)->get()->all();
    }

    public function searchNominationShareholders(int $tenantId, int $electionId, User $actor, string $search): array
    {
        GovernanceElection::query()->forTenant($tenantId)->whereKey($electionId)->firstOrFail();
        if (!$this->canSelectNominator($tenantId, $electionId, $actor)) {
            throw new AuthorizationException('Only an authorised election administrator or active committee member may select a nominator.');
        }
        $search = trim($search);
        if (mb_strlen($search) < 2 || mb_strlen($search) > 100) {
            throw ValidationException::withMessages(['q' => 'Enter at least two characters to search.']);
        }
        $like = '%' . addcslashes($search, '%_\\\\') . '%';
        return DB::table('shareholders as shareholder')
            ->join('people as person', 'person.id', '=', 'shareholder.person_id')
            ->join('person_tenant_accesses as access', function ($join) use ($tenantId): void {
                $join->on('access.person_id', '=', 'person.id')
                    ->where('access.tenant_id', '=', $tenantId)->where('access.status', '=', 'active');
            })
            ->leftJoin('users as account', 'account.id', '=', 'person.user_id')
            ->where('shareholder.tenant_id', $tenantId)->where('shareholder.shareholder_type', 'individual')
            ->where('shareholder.is_active', true)->whereNull('shareholder.deleted_at')
            ->where('person.status', 'active')->whereNull('person.deleted_at')
            ->where(function ($query) use ($like): void {
                foreach (['first_name_am', 'father_name_am', 'grandfather_name_am', 'first_name_en', 'father_name_en', 'grandfather_name_en'] as $column) {
                    $query->orWhere('person.' . $column, 'like', $like);
                }
            })
            ->select([
                'shareholder.id as shareholder_id', 'person.id as person_id', 'person.public_id',
                'person.first_name_am', 'person.father_name_am', 'person.grandfather_name_am',
                'person.first_name_en', 'person.father_name_en', 'person.grandfather_name_en',
                'account.phone', 'account.address',
            ])
            ->orderBy('person.first_name_am')->limit(12)->get()->all();
    }

    public function nominationFormContext(int $tenantId, int $electionId, User $actor): array
    {
        GovernanceElection::query()->forTenant($tenantId)->whereKey($electionId)->firstOrFail();
        $canSelect = $this->canSelectNominator($tenantId, $electionId, $actor);
        $nominator = DB::table('shareholders as shareholder')
            ->join('people as person', function ($join): void {
                $join->on('person.id', '=', 'shareholder.person_id')->on('person.user_id', '=', 'shareholder.user_id');
            })
            ->join('person_tenant_accesses as access', function ($join) use ($tenantId): void {
                $join->on('access.person_id', '=', 'person.id')
                    ->where('access.tenant_id', '=', $tenantId)->where('access.status', '=', 'active');
            })
            ->leftJoin('users as account', 'account.id', '=', 'person.user_id')
            ->where('shareholder.tenant_id', $tenantId)->where('shareholder.shareholder_type', 'individual')
            ->where('shareholder.is_active', true)->whereNull('shareholder.deleted_at')
            ->where('shareholder.user_id', (int) $actor->getAuthIdentifier())
            ->where('person.status', 'active')->whereNull('person.deleted_at')
            ->select([
                'shareholder.id as shareholder_id', 'person.id as person_id',
                'person.first_name_am', 'person.father_name_am', 'person.grandfather_name_am',
                'person.first_name_en', 'person.father_name_en', 'person.grandfather_name_en',
                'account.phone', 'account.address',
            ])->first();
        if (!$canSelect && $nominator === null) {
            throw new AuthorizationException('Your account must be linked to an active individual shareholder in this tenant.');
        }
        return ['can_select_nominator' => $canSelect, 'nominator' => $nominator];
    }

    public function updateNominationCommitteeStatus(
        int $tenantId,
        int $electionId,
        int $submissionId,
        User $actor,
        string $status,
        ?string $remarks,
        string $committeeHeadName,
        string $committeeSignature,
        ?string $committeeSignedDate = null,
    ): object {
        if (!$this->canSelectNominator($tenantId, $electionId, $actor)) {
            throw new AuthorizationException('Election committee authority is required to update the committee receipt.');
        }
        if (!in_array($status, ['received', 'evidence_required', 'not_accepted', 'ineligible', 'approved_for_election'], true)) {
            throw ValidationException::withMessages(['committee_status' => 'Unsupported committee status.']);
        }
        return DB::transaction(function () use ($tenantId, $electionId, $submissionId, $actor, $status, $remarks, $committeeHeadName, $committeeSignature, $committeeSignedDate): object {
            $submission = DB::table('governance_election_nomination_submissions')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->where('id', $submissionId)
                ->lockForUpdate()->first();
            if (!$submission) {
                throw new NotFoundHttpException('Nomination application not found.');
            }
            $currentStatus = (string) ($submission->committee_status ?? 'pending_receipt');
            $hasCommitteeReceiptEvent = DB::table('governance_election_nomination_events')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('nomination_submission_id', $submissionId)
                ->where('event_type', 'committee_status.updated')->exists();
            $legacyAutoReceipt = $currentStatus === 'received' && !$hasCommitteeReceiptEvent;
            if ($legacyAutoReceipt) {
                $currentStatus = 'pending_receipt';
            }
            if ($currentStatus === 'not_accepted') {
                throw new ConflictHttpException('A not-accepted application is closed; use the objections and appeals process rather than overwriting its receipt record.');
            }
            if ($currentStatus === 'pending_receipt' && !in_array($status, ['received', 'evidence_required', 'not_accepted'], true)) {
                throw new ConflictHttpException('Form 02 receipt must be recorded before eligibility status can be applied.');
            }
            if ($currentStatus === 'evidence_required' && !in_array($status, ['received', 'not_accepted'], true)) {
                throw new ConflictHttpException('An application awaiting evidence may only be marked received after evidence is supplied or not accepted.');
            }
            if ($currentStatus === 'evidence_required' && $status === 'received'
                && !DB::table('governance_election_candidate_evidence')
                    ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                    ->where('candidate_id', (int) $submission->candidate_id)
                    ->whereIn('evidence_type', ['qualification', 'other'])->exists()) {
                throw new ConflictHttpException('Attach the requested qualification or supporting evidence before confirming receipt.');
            }
            if ($currentStatus === 'received' && in_array($status, ['received', 'evidence_required', 'not_accepted'], true)) {
                throw new ConflictHttpException('The application receipt has already been recorded.');
            }
            if ($status === 'ineligible' || $status === 'approved_for_election') {
                $candidateStatus = DB::table('governance_election_candidates')
                    ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                    ->where('id', (int) $submission->candidate_id)->value('status');
                $requiredCandidateStatus = $status === 'ineligible' ? 'ineligible' : 'eligible';
                if ($candidateStatus !== $requiredCandidateStatus) {
                    throw new ConflictHttpException('The committee status must agree with the separately recorded, evidence-backed eligibility decision.');
                }
            }
            DB::table('governance_election_nomination_submissions')->where('id', $submissionId)->update([
                'committee_status' => $status,
                'committee_received_at' => $legacyAutoReceipt ? now('UTC') : ($submission->committee_received_at ?? now('UTC')),
                'committee_received_by_user_id' => $legacyAutoReceipt ? (int) $actor->getAuthIdentifier() : ($submission->committee_received_by_user_id ?? (int) $actor->getAuthIdentifier()),
                'committee_received_by_name' => $legacyAutoReceipt ? (string) ($actor->full_name ?? $actor->name ?? '') : ($submission->committee_received_by_name ?? (string) ($actor->full_name ?? $actor->name ?? '')),
                'committee_remarks' => $remarks !== null ? trim($remarks) : null,
                'committee_head_name' => trim($committeeHeadName),
                'committee_signature' => trim($committeeSignature),
                'committee_signed_date' => $committeeSignedDate,
                'committee_signed_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->appendNominationEvent($tenantId, $electionId, (int) $submission->candidate_id, $submissionId, 'committee_status.updated', $actor, [
                'from_status' => $currentStatus,
                'to_status' => $status,
                'remarks' => $remarks,
            ]);
            return DB::table('governance_election_nomination_submissions')->where('id', $submissionId)->first();
        });
    }

    public function recordConsent(
        int $tenantId,
        int $electionId,
        int $candidateId,
        User $actor,
        string $method,
        array $evidenceFileIds = [],
    ): GovernanceElectionCandidate {
        return DB::transaction(function () use ($tenantId, $electionId, $candidateId, $actor, $method, $evidenceFileIds): GovernanceElectionCandidate {
            $candidate = GovernanceElectionCandidate::query()->forElection($tenantId, $electionId)
                ->whereKey($candidateId)->lockForUpdate()->first();
            if (!$candidate) {
                throw new NotFoundHttpException('Candidate not found in this tenant and election.');
            }
            if ($candidate->consent_status !== 'pending') {
                throw new ConflictHttpException('Candidate consent has already been recorded and cannot be overwritten.');
            }
            if (!$this->hasActiveNomination($tenantId, $electionId, $candidateId)) {
                throw new ConflictHttpException('Candidate consent cannot be recorded before an active nomination exists.');
            }
            $person = $this->assertCandidatePersonTenantAccess($tenantId, (int) $candidate->person_id);

            if ($method === 'direct') {
                if ((int) ($person->user_id ?? 0) !== (int) $actor->getAuthIdentifier()) {
                    throw new AuthorizationException('Direct consent must be submitted by the candidate Person’s directly linked account.');
                }
            } elseif ($method === 'documented') {
                $this->authorize($actor, $tenantId, 'governance.election.candidate.evidence.attach');
                if ($evidenceFileIds === []) {
                    throw ValidationException::withMessages(['evidence_file_ids' => 'Documented consent requires at least one published evidence file.']);
                }
                foreach ($evidenceFileIds as $fileId) {
                    $this->attachEvidenceRecord($tenantId, $electionId, $candidate, $actor, (int) $fileId, 'consent');
                }
            } else {
                throw ValidationException::withMessages(['method' => 'Consent method must be direct or documented.']);
            }

            $candidate->consent_status = 'accepted';
            $candidate->consent_method = $method;
            $candidate->consented_at = now('UTC');
            $candidate->consented_by = (int) $actor->getAuthIdentifier();
            $candidate->status = 'eligibility_pending';
            $candidate->version = (int) $candidate->version + 1;
            $candidate->save();
            $this->appendCandidateEvent($tenantId, $electionId, $candidateId, 'candidate.consent.accepted', $actor, [
                'method' => $method,
                'evidence_file_ids' => array_values(array_map('intval', $evidenceFileIds)),
                'aggregate_version' => (int) $candidate->version,
            ]);
            return $candidate->refresh();
        });
    }

    public function recordDeclarations(
        int $tenantId,
        int $electionId,
        int $candidateId,
        User $actor,
        array $declarations,
        string $method,
        array $evidenceFileIds = [],
    ): GovernanceElectionCandidate {
        if ($declarations === [] || count($declarations) > 50) {
            throw ValidationException::withMessages(['declarations' => 'Between 1 and 50 declaration fields are required.']);
        }
        $encodedDeclarations = json_encode($declarations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($encodedDeclarations) > 20000) {
            throw ValidationException::withMessages(['declarations' => 'The declaration payload exceeds 20,000 bytes.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $candidateId, $actor, $declarations, $encodedDeclarations, $method, $evidenceFileIds): GovernanceElectionCandidate {
            $candidate = GovernanceElectionCandidate::query()->forElection($tenantId, $electionId)
                ->whereKey($candidateId)->lockForUpdate()->first();
            if (!$candidate) {
                throw new NotFoundHttpException('Candidate not found in this tenant and election.');
            }
            if (!$this->hasActiveNomination($tenantId, $electionId, $candidateId)) {
                throw new ConflictHttpException('Candidate declarations require at least one active nomination.');
            }
            if (in_array($candidate->status, ['eligible', 'ineligible'], true)) {
                throw new ConflictHttpException('Final eligibility freezes candidate declarations; use the independent objections and appeals process.');
            }
            $person = $this->assertCandidatePersonTenantAccess($tenantId, (int) $candidate->person_id);

            if ($method === 'direct') {
                if ((int) ($person->user_id ?? 0) !== (int) $actor->getAuthIdentifier()) {
                    throw new AuthorizationException('Direct declarations must be submitted by the candidate Person’s directly linked account.');
                }
                if ($evidenceFileIds !== []) {
                    throw ValidationException::withMessages(['evidence_file_ids' => 'Direct declarations do not accept proxy evidence files.']);
                }
            } elseif ($method === 'documented') {
                $this->authorize($actor, $tenantId, 'governance.election.candidate.evidence.attach');
                if ($evidenceFileIds === []) {
                    throw ValidationException::withMessages(['evidence_file_ids' => 'Documented declarations require at least one published evidence file.']);
                }
                foreach ($evidenceFileIds as $fileId) {
                    $this->attachEvidenceRecord($tenantId, $electionId, $candidate, $actor, (int) $fileId, 'declaration');
                }
            } else {
                throw ValidationException::withMessages(['method' => 'Declaration method must be direct or documented.']);
            }

            $digest = hash('sha256', $encodedDeclarations);
            $sequence = (int) DB::table('governance_election_candidate_declaration_events')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('candidate_id', $candidateId)->max('sequence') + 1;
            DB::table('governance_election_candidate_declaration_events')->insert([
                'tenant_id' => $tenantId,
                'election_id' => $electionId,
                'candidate_id' => $candidateId,
                'sequence' => $sequence,
                'submission_method' => $method,
                'declaration_digest' => $digest,
                'declarations' => $encodedDeclarations,
                'evidence_references' => $evidenceFileIds === [] ? null : json_encode(array_values(array_map('intval', $evidenceFileIds)), JSON_THROW_ON_ERROR),
                'actor_user_id' => $actor->getAuthIdentifier(),
                'occurred_at' => now('UTC'),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            $candidate->declarations = $declarations;
            $candidate->version = (int) $candidate->version + 1;
            $candidate->save();
            $this->appendCandidateEvent($tenantId, $electionId, $candidateId, 'candidate.declarations.submitted', $actor, [
                'declaration_sequence' => $sequence,
                'declaration_digest' => $digest,
                'submission_method' => $method,
                'evidence_file_ids' => array_values(array_map('intval', $evidenceFileIds)),
                'aggregate_version' => (int) $candidate->version,
            ]);
            return $candidate->refresh();
        });
    }

    public function attachEvidence(
        int $tenantId,
        int $electionId,
        int $candidateId,
        User $actor,
        int $fileId,
        string $evidenceType,
    ): object {
        $this->authorize($actor, $tenantId, 'governance.election.candidate.evidence.attach');
        if (!in_array($evidenceType, ['identity', 'qualification', 'declaration', 'consent', 'other'], true)) {
            throw ValidationException::withMessages(['evidence_type' => 'Unsupported candidate evidence type.']);
        }
        return DB::transaction(function () use ($tenantId, $electionId, $candidateId, $actor, $fileId, $evidenceType): object {
            $candidate = GovernanceElectionCandidate::query()->forElection($tenantId, $electionId)
                ->whereKey($candidateId)->lockForUpdate()->first();
            if (!$candidate) {
                throw new NotFoundHttpException('Candidate not found.');
            }
            return $this->attachEvidenceRecord($tenantId, $electionId, $candidate, $actor, $fileId, $evidenceType);
        });
    }

    public function reviewEvidence(
        int $tenantId,
        int $electionId,
        int $candidateId,
        int $evidenceId,
        User $actor,
        string $decision,
        string $reason,
    ): object {
        $this->authorize($actor, $tenantId, 'governance.election.candidate.evidence.review');
        if (!in_array($decision, ['accepted', 'rejected'], true)
            || mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'Choose accepted or rejected and provide a reason of at least 10 characters.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $candidateId, $evidenceId, $actor, $decision, $reason): object {
            $candidate = GovernanceElectionCandidate::query()->forElection($tenantId, $electionId)
                ->whereKey($candidateId)->lockForUpdate()->first();
            if (!$candidate) {
                throw new NotFoundHttpException('Candidate not found in this tenant and election.');
            }
            $evidence = DB::table('governance_election_candidate_evidence')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('candidate_id', $candidateId)->where('id', $evidenceId)
                ->lockForUpdate()->first();
            if (!$evidence) {
                throw new NotFoundHttpException('Candidate evidence not found in this tenant and election.');
            }
            if ($evidence->review_status !== 'pending_review') {
                throw new ConflictHttpException('Candidate evidence review is immutable after its first decision.');
            }

            $this->assertEvidenceReviewerIndependent($tenantId, $electionId, $candidate, $evidence, $actor);
            [, , $actualDigest] = $this->privateEvidenceFile($tenantId, (int) $evidence->file_id, $actor);
            if (!is_string($evidence->content_sha256) || !hash_equals(strtolower($evidence->content_sha256), $actualDigest)) {
                throw ValidationException::withMessages(['evidence_id' => 'Stored evidence bytes no longer match the digest recorded at attachment.']);
            }

            DB::table('governance_election_candidate_evidence')->where('id', $evidenceId)->update([
                'review_status' => $decision,
                'reviewed_by' => (int) $actor->getAuthIdentifier(),
                'reviewed_at' => now('UTC'),
                'review_reason' => trim($reason),
                'updated_at' => now('UTC'),
            ]);
            $reasonDigest = hash('sha256', trim($reason));
            $beforeDigest = hash('sha256', json_encode([
                'review_status' => 'pending_review',
                'content_sha256' => $actualDigest,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $afterDigest = hash('sha256', json_encode([
                'review_status' => $decision,
                'content_sha256' => $actualDigest,
                'reviewed_by' => (int) $actor->getAuthIdentifier(),
                'reason_sha256' => $reasonDigest,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $correlationKey = $this->auditCorrelationKey(
                $tenantId, $electionId, 'candidate_evidence', $evidenceId, 'candidate.evidence.reviewed',
            );
            $eventPayload = [
                'candidate_id' => $candidateId,
                'evidence_id' => $evidenceId,
                'review_status' => $decision,
                'content_sha256' => $actualDigest,
                'reason_sha256' => $reasonDigest,
                'before_sha256' => $beforeDigest,
                'after_sha256' => $afterDigest,
                'correlation_key' => $correlationKey,
            ];
            $this->appendCandidateEvent($tenantId, $electionId, $candidateId, 'candidate.evidence.reviewed', $actor, $eventPayload);
            $this->committeeSecurity->recordCandidateSecurityEvent(
                $tenantId, $electionId, $candidateId, (int) $candidate->person_id,
                'candidate.evidence.reviewed', $eventPayload, $actor, 'candidate-evidence:' . $evidenceId,
            );
            return DB::table('governance_election_candidate_evidence')->where('id', $evidenceId)->first();
        }, 3);
    }

    public function decideEligibility(
        int $tenantId,
        int $electionId,
        int $candidateId,
        User $actor,
        int $expectedVersion,
        string $outcome,
        string $rationale,
        array $evidenceIds,
    ): GovernanceElectionCandidate {
        if (!in_array($outcome, ['eligible', 'ineligible', 'deferred_unresolved'], true)) {
            throw ValidationException::withMessages(['outcome' => 'Decision must be eligible, ineligible or deferred_unresolved.']);
        }
        if (mb_strlen(trim($rationale)) < 5 || $evidenceIds === []) {
            throw ValidationException::withMessages(['rationale' => 'A meaningful rationale and at least one candidate evidence reference are required.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $candidateId, $actor, $expectedVersion, $outcome, $rationale, $evidenceIds): GovernanceElectionCandidate {
            $candidate = GovernanceElectionCandidate::query()->forElection($tenantId, $electionId)
                ->whereKey($candidateId)->lockForUpdate()->first();
            if (!$candidate) {
                throw new NotFoundHttpException('Candidate not found.');
            }
            if ((int) $candidate->version !== $expectedVersion) {
                throw new ConflictHttpException('Candidate was changed by another request; reload and retry.');
            }
            $this->assertCandidatePersonTenantAccess($tenantId, (int) $candidate->person_id);
            if ($candidate->consent_status !== 'accepted' || !$this->hasActiveNomination($tenantId, $electionId, $candidateId)) {
                throw new ConflictHttpException('Eligibility cannot be decided until candidate consent and an active nomination are recorded.');
            }
            if (!in_array($candidate->status, ['eligibility_pending', 'deferred_unresolved'], true)) {
                throw new ConflictHttpException('A final eligibility decision cannot be overwritten in this module; use the independent objections and appeals process.');
            }
            $election = GovernanceElection::query()->forTenant($tenantId)->whereKey($electionId)->firstOrFail();
            $window = GovernanceElectionNominationWindow::query()->where('tenant_id', $tenantId)->where('election_id', $electionId)->firstOrFail();
            if (!hash_equals((string) $election->rule_set_version, (string) $window->rule_set_version)
                || !hash_equals(strtolower((string) $election->rule_set_digest), strtolower((string) $window->rule_set_digest))) {
                throw new ConflictHttpException('The authoritative rule set changed; eligibility decision is blocked.');
            }

            $ruleSetSnapshot = data_get($election->authority_snapshot, 'rule_set');
            $legalApproval = is_array($ruleSetSnapshot) ? ($ruleSetSnapshot['legal_approval'] ?? null) : null;
            if ($outcome !== 'deferred_unresolved') {
                $datePattern = '/^\\d{4}-\\d{2}-\\d{2}$/';
                if (!is_array($legalApproval)
                    || ($legalApproval['approval_status'] ?? null) !== 'authenticated'
                    || trim((string) ($legalApproval['approving_authority'] ?? '')) === ''
                    || !is_string($legalApproval['approved_at'] ?? null)
                    || !preg_match($datePattern, $legalApproval['approved_at'])
                    || !is_string($legalApproval['effective_from'] ?? null)
                    || !preg_match($datePattern, $legalApproval['effective_from'])
                    || (($legalApproval['approval_reference'] ?? null) !== null
                        && trim((string) $legalApproval['approval_reference']) === '')
                    || (($legalApproval['approved_by'] ?? null) !== null
                        && (int) $legalApproval['approved_by'] < 1)
                    || (($legalApproval['effective_until'] ?? null) !== null
                        && (!is_string($legalApproval['effective_until'])
                            || !preg_match($datePattern, $legalApproval['effective_until'])))
                    || !preg_match('/^[a-f0-9]{64}$/i', (string) ($ruleSetSnapshot['sha256'] ?? ''))
                    || !hash_equals(strtolower((string) ($ruleSetSnapshot['sha256'] ?? '')), strtolower((string) $election->rule_set_digest))
                    || !hash_equals((string) ($ruleSetSnapshot['version'] ?? ''), (string) $election->rule_set_version)) {
                    throw new ConflictHttpException('An authenticated GA legal approval snapshot matching the versioned rule set is required; record deferred_unresolved until it is available.');
                }

                try {
                    $approvalTimezone = new \DateTimeZone('Africa/Addis_Ababa');
                    $approvedAt = new \DateTimeImmutable($legalApproval['approved_at'], $approvalTimezone);
                    $effectiveFrom = new \DateTimeImmutable($legalApproval['effective_from'], $approvalTimezone);
                    $effectiveUntil = isset($legalApproval['effective_until'])
                        ? new \DateTimeImmutable($legalApproval['effective_until'], $approvalTimezone)
                        : null;
                } catch (\Throwable) {
                    throw new ConflictHttpException('The approved legal rule set must include valid calendar dates.');
                }
                $decisionDate = now('Africa/Addis_Ababa')->startOfDay();
                if ($approvedAt > $decisionDate || $effectiveFrom > $decisionDate
                    || ($effectiveUntil !== null && ($effectiveUntil < $decisionDate || $effectiveUntil < $effectiveFrom))) {
                    throw new ConflictHttpException('The legal rule set is not authenticated and effective at the decision date.');
                }
                $ruleSetSnapshot['legal_approval'] = $legalApproval;
            }

            $requestedEvidenceIds = array_values(array_unique(array_map('intval', $evidenceIds)));
            $evidenceRows = DB::table('governance_election_candidate_evidence')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('candidate_id', $candidateId)
                ->whereIn('id', $requestedEvidenceIds)->orderBy('id')->get();
            if (count($requestedEvidenceIds) !== count($evidenceRows)) {
                throw ValidationException::withMessages(['evidence_ids' => 'Every decision evidence reference must belong to this candidate and election.']);
            }
            $evidence = $evidenceRows->pluck('id')->map(fn ($id) => (int) $id)->all();

            $submittedByActor = DB::table('governance_election_nomination_submissions as submissions')
                ->where('submissions.tenant_id', $tenantId)
                ->where('submissions.election_id', $electionId)
                ->where('submissions.candidate_id', $candidateId)
                ->where('submissions.submitted_by_user_id', $actor->getAuthIdentifier())
                ->where('submissions.status', 'submitted')
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')->from('governance_election_nomination_events as events')
                        ->whereColumn('events.nomination_submission_id', 'submissions.id')
                        ->where('events.event_type', 'withdrawn');
                })->exists();
            if ($submittedByActor) {
                throw new AuthorizationException('A nomination submitter must not participate in the eligibility decision for that candidate.');
            }

            $this->committeeSecurity->assertMayDecide($tenantId, $electionId, (int) $candidate->person_id, $actor);

            foreach ($evidenceRows as $evidenceRow) {
                if ($evidenceRow->review_status !== 'accepted' || $evidenceRow->reviewed_by === null
                    || (int) $evidenceRow->reviewed_by === (int) $actor->getAuthIdentifier()) {
                    throw ValidationException::withMessages(['evidence_ids' => 'Eligibility decisions require independently accepted evidence reviewed by another actor.']);
                }
                [, , $actualDigest] = $this->privateEvidenceFile($tenantId, (int) $evidenceRow->file_id, $actor);
                if (!is_string($evidenceRow->content_sha256)
                    || !hash_equals(strtolower($evidenceRow->content_sha256), $actualDigest)) {
                    throw ValidationException::withMessages(['evidence_ids' => 'Candidate evidence changed after review; eligibility decision is blocked.']);
                }
            }

            $nextVersion = $expectedVersion + 1;
            DB::table('governance_election_candidate_decisions')->insert([
                'tenant_id' => $tenantId,
                'election_id' => $electionId,
                'candidate_id' => $candidateId,
                'outcome' => $outcome,
                'rule_set_version' => $window->rule_set_version,
                'rule_set_digest' => $window->rule_set_digest,
                'rule_set_approval_snapshot' => $outcome === 'deferred_unresolved'
                    ? null
                    : json_encode($ruleSetSnapshot['legal_approval'], JSON_THROW_ON_ERROR),
                'rationale' => trim($rationale),
                'evidence_references' => json_encode($evidence, JSON_THROW_ON_ERROR),
                'decided_by' => $actor->getAuthIdentifier(),
                'aggregate_version' => $nextVersion,
                'decided_at' => now('UTC'),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $previousStatus = (string) $candidate->status;
            $previousVersion = (int) $candidate->version;
            $evidenceDigests = $evidenceRows->pluck('content_sha256')->map(fn ($digest) => strtolower((string) $digest))->all();
            $rationaleDigest = hash('sha256', trim($rationale));
            $beforeDigest = hash('sha256', json_encode([
                'status' => $previousStatus,
                'version' => $previousVersion,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $afterDigest = hash('sha256', json_encode([
                'status' => $outcome,
                'version' => $nextVersion,
                'rule_set_digest' => (string) $window->rule_set_digest,
                'evidence_sha256s' => $evidenceDigests,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $correlationKey = $this->auditCorrelationKey(
                $tenantId, $electionId, 'candidate', $candidateId, 'candidate.eligibility.decided',
            );
            $candidate->status = $outcome;
            $candidate->version = $nextVersion;
            $candidate->save();
            $eventPayload = [
                'outcome' => $outcome,
                'rule_set_version' => $window->rule_set_version,
                'rule_set_digest' => $window->rule_set_digest,
                'decision_version' => $nextVersion,
                'evidence_sha256s' => $evidenceDigests,
                'rationale_sha256' => $rationaleDigest,
                'before_sha256' => $beforeDigest,
                'after_sha256' => $afterDigest,
                'correlation_key' => $correlationKey,
            ];
            $this->appendCandidateEvent($tenantId, $electionId, $candidateId, 'candidate.eligibility.decided', $actor, $eventPayload);
            $this->committeeSecurity->recordCandidateSecurityEvent(
                $tenantId, $electionId, $candidateId, (int) $candidate->person_id,
                'candidate.eligibility.decided', $eventPayload, $actor, 'candidate-eligibility:' . $candidateId . ':' . $nextVersion,
            );
            return $candidate->refresh();
        });
    }

    public function withdrawNomination(int $tenantId, int $electionId, int $submissionId, User $actor, string $reason): object
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'A meaningful withdrawal reason is required.']);
        }
        return DB::transaction(function () use ($tenantId, $electionId, $submissionId, $actor, $reason): object {
            $submission = DB::table('governance_election_nomination_submissions')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $submissionId)->lockForUpdate()->first();
            if (!$submission) {
                throw new NotFoundHttpException('Nomination not found.');
            }
            $nominator = $this->resolveNominator($tenantId, $actor);
            if ((int) $nominator->id !== (int) $submission->nominated_by_shareholder_id) {
                throw new AuthorizationException('Only the submitting shareholder or its current authorized representative may withdraw this nomination.');
            }
            $withdrawn = DB::table('governance_election_nomination_events')->where('nomination_submission_id', $submissionId)
                ->whereIn('event_type', ['withdrawn'])->exists();
            if ($withdrawn) {
                throw new ConflictHttpException('Nomination has already been withdrawn.');
            }
            $candidate = GovernanceElectionCandidate::query()->forElection($tenantId, $electionId)
                ->whereKey($submission->candidate_id)->lockForUpdate()->firstOrFail();
            if (in_array($candidate->status, ['eligible', 'ineligible'], true)) {
                throw new ConflictHttpException('A final eligibility decision cannot be changed by a nominator withdrawal; use the independent objections and appeals process.');
            }
            $this->appendNominationEvent($tenantId, $electionId, (int) $submission->candidate_id, $submissionId, 'withdrawn', $actor, ['reason' => trim($reason)]);
            if (!$this->hasActiveNomination($tenantId, $electionId, (int) $candidate->id)) {
                // A nominator withdraws only their submission, not the candidate.
                // Keep the candidate intake aggregate available for other nominators.
                // Withdrawing the last nomination does not erase consent.
                // Preserve the aggregate's eligibility-ready state so a later
                // valid nomination can resume review without inconsistent status.
                $candidate->status = $candidate->consent_status === 'accepted'
                    ? 'eligibility_pending'
                    : 'intake_pending';
                $candidate->version = (int) $candidate->version + 1;
                $candidate->save();
            }
            $this->appendCandidateEvent($tenantId, $electionId, (int) $submission->candidate_id, 'nomination.withdrawn', $actor, [
                'nomination_submission_id' => $submissionId,
                'candidate_status' => $candidate->status,
                'reason' => trim($reason),
            ]);
            return (object) [
                'id' => (int) $submission->id,
                'candidate_id' => (int) $submission->candidate_id,
                'status' => 'withdrawn',
            ];
        });
    }

    public function correctNomination(int $tenantId, int $electionId, int $submissionId, User $actor, string $statement, string $reason): object
    {
        if (trim($statement) === '' || mb_strlen($statement) > 10000 || mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['correction' => 'A non-empty corrected statement (maximum 10,000 characters) and meaningful reason are required.']);
        }
        return DB::transaction(function () use ($tenantId, $electionId, $submissionId, $actor, $statement, $reason): object {
            $submission = DB::table('governance_election_nomination_submissions')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $submissionId)->lockForUpdate()->first();
            if (!$submission) {
                throw new NotFoundHttpException('Nomination not found.');
            }
            $nominator = $this->resolveNominator($tenantId, $actor);
            if ((int) $nominator->id !== (int) $submission->nominated_by_shareholder_id) {
                throw new AuthorizationException('Only the submitting shareholder may correct this nomination.');
            }
            $candidate = GovernanceElectionCandidate::query()->forElection($tenantId, $electionId)
                ->whereKey($submission->candidate_id)->lockForUpdate()->firstOrFail();
            if (in_array($candidate->status, ['eligible', 'ineligible'], true)) {
                throw new ConflictHttpException('A final eligibility decision freezes nomination corrections; use the independent objections and appeals process.');
            }
            $withdrawn = DB::table('governance_election_nomination_events')->where('nomination_submission_id', $submissionId)
                ->where('event_type', 'withdrawn')->exists();
            $window = GovernanceElectionNominationWindow::query()->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->first();
            if ($withdrawn || !$window || $window->status !== 'open' || !$this->isWithinWindow($window)) {
                throw new ConflictHttpException('A withdrawn nomination or a nomination outside the open correction window cannot be corrected.');
            }
            $this->appendNominationEvent($tenantId, $electionId, (int) $submission->candidate_id, $submissionId, 'corrected', $actor, [
                'statement' => $statement,
                'reason' => trim($reason),
                'supersedes_payload_digest' => (string) $submission->payload_digest,
            ]);
            $this->appendCandidateEvent($tenantId, $electionId, (int) $submission->candidate_id, 'nomination.corrected', $actor, [
                'nomination_submission_id' => $submissionId,
                'reason' => trim($reason),
            ]);
            return (object) [
                'id' => (int) $submission->id,
                'candidate_id' => (int) $submission->candidate_id,
                'status' => 'corrected',
            ];
        });
    }

    /**
     * Return only the authenticated shareholder's own candidacy and elections
     * with an authoritative, currently open nomination window. No election
     * permission is required: identity and tenant access are resolved here.
     */
    public function listMyCandidacies(int $tenantId, User $actor): array
    {
        $personRows = DB::table('people as person')
            ->join('person_tenant_accesses as access', function ($join) use ($tenantId): void {
                $join->on('access.person_id', '=', 'person.id')
                    ->where('access.tenant_id', '=', $tenantId)
                    ->where('access.status', '=', 'active');
            })
            ->where('person.user_id', (int) $actor->getAuthIdentifier())
            ->where('person.status', 'active')
            ->whereNull('person.deleted_at')
            ->select('person.id')
            ->limit(2)
            ->get();

        if ($personRows->count() !== 1) {
            return [];
        }

        $personId = (int) $personRows->first()->id;
        $canSelfNominate = DB::table('shareholders')
            ->where('tenant_id', $tenantId)
            ->where('shareholder_type', 'individual')
            ->where('person_id', $personId)
            ->where('user_id', (int) $actor->getAuthIdentifier())
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->count() === 1;

        $now = now('UTC');
        $openWindows = GovernanceElectionNominationWindow::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'open')
            ->where('opens_at', '<=', $now)
            ->where('closes_at', '>', $now)
            ->whereHas('election', static function ($query): void {
                $query->whereIn('status', ['authorized', 'scheduled'])
                    ->whereColumn('governance_elections.rule_set_version', 'governance_election_nomination_windows.rule_set_version')
                    ->whereColumn('governance_elections.rule_set_digest', 'governance_election_nomination_windows.rule_set_digest');
            })
            ->get()
            ->keyBy('election_id');

        $candidateRows = GovernanceElectionCandidate::query()
            ->where('tenant_id', $tenantId)
            ->where('person_id', $personId)
            ->with([
                'election:id,code,title_am,title_en,election_scope,election_type,status',
                'nominations:id,candidate_id,status,self_nomination,statement,submitted_at',
                'evidence:id,candidate_id,evidence_type,attached_at,review_status,reviewed_at',
                'decisions:id,candidate_id,outcome,rationale,decided_at',
            ])
            ->orderBy('election_id')
            ->get()
            ->keyBy('election_id');

        $electionIds = $openWindows->keys()->merge($candidateRows->keys())->unique()->values();
        if ($electionIds->isEmpty()) {
            return [];
        }

        $elections = GovernanceElection::query()
            ->forTenant($tenantId)
            ->whereIn('id', $electionIds)
            ->get(['id', 'code', 'title_am', 'title_en', 'election_scope', 'election_type', 'status'])
            ->keyBy('id');

        $result = [];
        foreach ($electionIds as $electionId) {
            $election = $elections->get($electionId);
            if (!$election) {
                continue;
            }
            $candidate = $candidateRows->get($electionId);
            $window = $openWindows->get($electionId);
            $result[] = [
                'person_id' => $personId,
                'election' => $election,
                'nomination_window' => $window,
                'candidacy' => $candidate,
                'can_self_nominate' => $canSelfNominate && $window !== null && $candidate === null,
            ];
        }

        return $result;
    }

    public function listCandidates(int $tenantId, int $electionId, User $actor): array
    {
        $this->authorize($actor, $tenantId, 'governance.election.view');
        GovernanceElection::query()->forTenant($tenantId)->whereKey($electionId)->firstOrFail();
        $canRecordReceipt = $this->canSelectNominator($tenantId, $electionId, $actor);
        $candidates = GovernanceElectionCandidate::query()->forElection($tenantId, $electionId)
            ->select(['id', 'tenant_id', 'election_id', 'person_id', 'candidate_phone', 'candidate_address', 'education_level', 'work_experience', 'candidate_signature', 'candidate_signed_date', 'candidate_confirmed_at', 'status', 'consent_status', 'declarations', 'version', 'created_at'])
            ->with([
                'person:id,public_id,first_name_am,father_name_am,grandfather_name_am,first_name_en,father_name_en,grandfather_name_en',
                'nominations:id,candidate_id,nominated_by_shareholder_id,status,self_nomination,submission_channel,source_reference,statement,submitted_at,application_number,nominator_phone,nominator_signature,nominator_signed_date,nominator_signed_at,committee_status,committee_received_at,committee_received_by_user_id,committee_received_by_name,committee_remarks,committee_head_name,committee_signature,committee_signed_date,committee_signed_at',
                'nominations.nominator' => static fn ($query) => $query->where('tenant_id', $tenantId)
                    ->select(['id', 'tenant_id', 'person_id'])
                    ->with('person:id,first_name_am,father_name_am,grandfather_name_am,first_name_en,father_name_en,grandfather_name_en'),
                'nominations.events:id,nomination_submission_id,sequence,event_type,payload,occurred_at',
                'evidence:id,candidate_id,evidence_type,attached_at,review_status,reviewed_at',
                'decisions:id,candidate_id,outcome,rationale,rule_set_version,decided_at',
            ])
            ->orderBy('id')->get();

        foreach ($candidates as $candidate) {
            $candidate->setAttribute('can_record_receipt', $canRecordReceipt);
            foreach ($candidate->nominations as $nomination) {
                $hasReceiptEvent = $nomination->events->contains(
                    static fn ($event): bool => $event->event_type === 'committee_status.updated',
                );
                if ($nomination->committee_status === 'received' && !$hasReceiptEvent) {
                    $nomination->setAttribute('committee_status', 'pending_receipt');
                    $nomination->setAttribute('committee_received_at', null);
                    $nomination->setAttribute('committee_received_by_user_id', null);
                    $nomination->setAttribute('committee_received_by_name', null);
                    $nomination->setAttribute('committee_head_name', null);
                    $nomination->setAttribute('committee_signature', null);
                    $nomination->setAttribute('committee_signed_date', null);
                    $nomination->setAttribute('committee_signed_at', null);
                }
            }
        }

        return $candidates->all();
    }

    private function canUseNominationForm(int $tenantId, int $electionId, User $actor): bool
    {
        if ($this->canSelectNominator($tenantId, $electionId, $actor)) {
            return true;
        }
        return DB::table('shareholders as shareholder')
            ->join('people as person', function ($join): void {
                $join->on('person.id', '=', 'shareholder.person_id')->on('person.user_id', '=', 'shareholder.user_id');
            })
            ->join('person_tenant_accesses as access', function ($join) use ($tenantId): void {
                $join->on('access.person_id', '=', 'person.id')
                    ->where('access.tenant_id', '=', $tenantId)->where('access.status', '=', 'active');
            })
            ->where('shareholder.tenant_id', $tenantId)->where('shareholder.shareholder_type', 'individual')
            ->where('shareholder.is_active', true)->whereNull('shareholder.deleted_at')
            ->where('shareholder.user_id', (int) $actor->getAuthIdentifier())
            ->where('person.status', 'active')->whereNull('person.deleted_at')->exists();
    }

    private function canSelectNominator(int $tenantId, int $electionId, User $actor): bool
    {
        foreach (['governance.election.manage', 'governance.election.committee.administer'] as $permission) {
            if ($this->authorization->hasPermission(permissionSlug: $permission, user: $actor, tenantId: $tenantId)) {
                return true;
            }
        }
        if (!$this->authorization->hasPermission(
            permissionSlug: 'governance.election.committee.decide',
            user: $actor,
            tenantId: $tenantId,
        )) {
            return false;
        }
        return DB::table('governance_election_committee_members as member')
            ->join('governance_elections as election', function ($join): void {
                $join->on('election.tenant_id', '=', 'member.tenant_id')
                    ->on('election.id', '=', 'member.election_id')
                    ->on('election.authority_evidence_id', '=', 'member.appointment_evidence_id');
            })
            ->where('member.tenant_id', $tenantId)->where('member.election_id', $electionId)
            ->where('member.user_id', (int) $actor->getAuthIdentifier())
            ->where('member.status', 'active')->where('member.member_role', 'committee_member')
            ->where('election.status', 'authorized')->whereNotNull('election.authority_verified_at')
            ->exists();
    }

    private function resolveSelectedNominator(int $tenantId, int $electionId, User $actor, int $shareholderId): object
    {
        if (!$this->canSelectNominator($tenantId, $electionId, $actor)) {
            throw new AuthorizationException('Only an authorised election administrator or active committee member may nominate on behalf of a shareholder.');
        }
        $nominator = DB::table('shareholders as shareholder')
            ->join('people as person', 'person.id', '=', 'shareholder.person_id')
            ->join('person_tenant_accesses as access', function ($join) use ($tenantId): void {
                $join->on('access.person_id', '=', 'person.id')
                    ->where('access.tenant_id', '=', $tenantId)->where('access.status', '=', 'active');
            })
            ->where('shareholder.tenant_id', $tenantId)->where('shareholder.id', $shareholderId)
            ->where('shareholder.shareholder_type', 'individual')->where('shareholder.is_active', true)
            ->whereNull('shareholder.deleted_at')->where('person.status', 'active')->whereNull('person.deleted_at')
            ->first(['shareholder.*']);
        if (!$nominator) {
            throw ValidationException::withMessages(['nominator_shareholder_id' => 'Select an active individual shareholder in this tenant.']);
        }
        return $nominator;
    }

    private function resolveNominator(int $tenantId, User $actor): object
    {
        $actorId = (int) $actor->getAuthIdentifier();
        // Legal-entity representative nomination authority is not assumed.
        // It remains blocked until the operative governing rules are encoded
        // in an approved rule-set revision and this service is amended.
        $query = DB::table('shareholders as shareholder')
            ->join('people as person', function ($join): void {
                $join->on('person.id', '=', 'shareholder.person_id')
                    ->on('person.user_id', '=', 'shareholder.user_id');
            })
            ->join('person_tenant_accesses as access', function ($join) use ($tenantId): void {
                $join->on('access.person_id', '=', 'person.id')
                    ->where('access.tenant_id', '=', $tenantId)
                    ->where('access.status', '=', 'active');
            })
            ->where('shareholder.tenant_id', $tenantId)
            ->where('shareholder.shareholder_type', 'individual')
            ->where('shareholder.is_active', true)->whereNull('shareholder.deleted_at')
            ->where('shareholder.user_id', $actorId)
            ->where('person.status', 'active')->whereNull('person.deleted_at')
            ->select('shareholder.*')->limit(2);
        $matches = $query->get();
        if ($matches->count() !== 1) {
            throw new AuthorizationException('The authenticated account must resolve to exactly one active individual shareholder identity in this tenant; legal-entity representation remains disabled until an authoritative mandate source is approved.');
        }
        return $matches->first();
    }

    private function privateEvidenceFile(int $tenantId, int $fileId, User $actor): array
    {
        try {
            $file = $this->files->find($fileId, false, $actor);
        } catch (FileException) {
            $file = null;
        }
        if (!$file || (int) $file->tenant_id !== $tenantId || $file->status !== 'published'
            || $file->deleted_at !== null || (bool) $file->is_public) {
            throw ValidationException::withMessages(['file_id' => 'Candidate evidence must be private, published, non-deleted, and accessible in this tenant.']);
        }
        try {
            $response = $this->files->download($file, $actor);
            $bytes = $response->getContent();
        } catch (FileException) {
            $bytes = false;
        }
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) !== (int) $file->size) {
            throw ValidationException::withMessages(['file_id' => 'The private evidence bytes are unavailable or do not match the stored file size.']);
        }
        return [$file, $bytes, hash('sha256', $bytes)];
    }

    private function assertEvidenceReviewerIndependent(
        int $tenantId,
        int $electionId,
        GovernanceElectionCandidate $candidate,
        object $evidence,
        User $actor,
    ): void {
        $actorId = (int) $actor->getAuthIdentifier();
        $candidateUserId = (int) (DB::table('people')->where('id', $candidate->person_id)->value('user_id') ?? 0);
        if ($actorId === $candidateUserId
            || $actorId === (int) $evidence->attached_by
            || ($evidence->uploaded_by !== null && $actorId === (int) $evidence->uploaded_by)) {
            throw new AuthorizationException('Candidate, evidence uploader, and evidence submitter cannot review this evidence.');
        }

        $relatedSubmission = DB::table('governance_election_nomination_submissions as submissions')
            ->leftJoin('shareholders as holders', function ($join): void {
                $join->on('holders.id', '=', 'submissions.nominated_by_shareholder_id')
                    ->on('holders.tenant_id', '=', 'submissions.tenant_id');
            })
            ->where('submissions.tenant_id', $tenantId)
            ->where('submissions.election_id', $electionId)
            ->where('submissions.candidate_id', (int) $candidate->id)
            ->where(function ($query) use ($actorId): void {
                $query->where('submissions.submitted_by_user_id', $actorId)
                    ->orWhere('holders.user_id', $actorId)
                    ->orWhere('holders.representative_user_id', $actorId);
            })->exists();
        if ($relatedSubmission) {
            throw new AuthorizationException('A candidate nominator or nomination submitter cannot review this evidence.');
        }

        $member = DB::table('governance_election_committee_members')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->where('user_id', $actorId)->first();
        if ($member && $member->recused_at !== null) {
            $scope = (string) ($member->recusal_scope ?? '');
            if ($scope === 'all' || $scope === 'candidate:' . (int) $candidate->person_id
                || preg_match('/^candidate:[1-9][0-9]*$/', $scope) !== 1) {
                throw new AuthorizationException('A recused committee member cannot review evidence for this candidate.');
            }
        }

        $conflict = DB::table('governance_election_committee_conflicts')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->where('committee_user_id', $actorId)->where('status', 'active')
            ->where(function ($query) use ($candidate): void {
                $query->where('scope', 'all')
                    ->orWhere(function ($candidateScope) use ($candidate): void {
                        $candidateScope->where('scope', 'candidate')
                            ->where('subject_person_id', (int) $candidate->person_id);
                    });
            })->exists();
        if ($conflict) {
            throw new AuthorizationException('An active committee conflict prevents evidence review for this candidate.');
        }
    }

    private function attachEvidenceRecord(
        int $tenantId,
        int $electionId,
        GovernanceElectionCandidate $candidate,
        User $actor,
        int $fileId,
        string $evidenceType,
    ): object {
        [$file, , $contentDigest] = $this->privateEvidenceFile($tenantId, $fileId, $actor);
        $metadataDigest = hash('sha256', json_encode([
            'tenant_id' => $tenantId,
            'file_id' => (int) $file->id,
            'name' => (string) $file->name,
            'mime_type' => (string) $file->mime_type,
            'size' => (int) $file->size,
            'version' => (int) $file->version,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $id = DB::table('governance_election_candidate_evidence')->insertGetId([
            'tenant_id' => $tenantId,
            'election_id' => $electionId,
            'candidate_id' => $candidate->id,
            'file_id' => $fileId,
            'evidence_type' => $evidenceType,
            'metadata_digest' => $metadataDigest,
            'content_sha256' => $contentDigest,
            'uploaded_by' => $file->user_id === null ? null : (int) $file->user_id,
            'uploaded_at' => $file->created_at?->toDateTimeString(),
            'review_status' => 'pending_review',
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_reason' => null,
            'attached_by' => $actor->getAuthIdentifier(),
            'attached_at' => now('UTC'),
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->appendCandidateEvent($tenantId, $electionId, (int) $candidate->id, 'candidate.evidence.attached', $actor, [
            'evidence_id' => $id,
            'file_id' => $fileId,
            'evidence_type' => $evidenceType,
            'metadata_digest' => $metadataDigest,
            'content_sha256' => $contentDigest,
        ]);
        return DB::table('governance_election_candidate_evidence')->where('id', $id)->first();
    }

    private function assertCandidatePersonTenantAccess(int $tenantId, int $personId): object
    {
        $person = DB::table('people')->where('id', $personId)->where('status', 'active')
            ->whereNull('deleted_at')->first();
        $hasTenantAccess = DB::table('person_tenant_accesses')->where('person_id', $personId)
            ->where('tenant_id', $tenantId)->where('status', 'active')->exists();
        if (!$person || !$hasTenantAccess) {
            throw new ConflictHttpException('Candidate must remain an active canonical Person with active access to this tenant throughout consent and eligibility review.');
        }
        return $person;
    }

    private function isWithinWindow(GovernanceElectionNominationWindow $window): bool
    {
        $utc = new \DateTimeZone('UTC');
        $opensAt = new \DateTimeImmutable((string) $window->getRawOriginal('opens_at'), $utc);
        $closesAt = new \DateTimeImmutable((string) $window->getRawOriginal('closes_at'), $utc);
        $now = new \DateTimeImmutable('now', $utc);
        return $now >= $opensAt && $now < $closesAt;
    }

    private function hasActiveNomination(int $tenantId, int $electionId, int $candidateId): bool
    {
        return DB::table('governance_election_nomination_submissions as submissions')
            ->where('submissions.tenant_id', $tenantId)
            ->where('submissions.election_id', $electionId)
            ->where('submissions.candidate_id', $candidateId)
            ->where('submissions.status', 'submitted')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('governance_election_nomination_events as events')
                    ->whereColumn('events.nomination_submission_id', 'submissions.id')
                    ->where('events.event_type', 'withdrawn');
            })->exists();
    }

    private function appendWindowEvent(int $tenantId, int $electionId, int $windowId, string $eventType, User $actor, array $payload): void
    {
        $sequence = (int) DB::table('governance_election_nomination_window_events')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->where('window_id', $windowId)->max('sequence') + 1;
        $occurredAt = now('UTC')->toDateTimeString();
        DB::table('governance_election_nomination_window_events')->insert([
            'tenant_id' => $tenantId,
            'election_id' => $electionId,
            'window_id' => $windowId,
            'sequence' => $sequence,
            'event_type' => $eventType,
            'actor_user_id' => $actor->getAuthIdentifier(),
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'occurred_at' => $occurredAt,
            'created_at' => $occurredAt,
            'updated_at' => $occurredAt,
        ]);
        $this->auditDomainEvent(
            $tenantId, $electionId, 'governance_election_nomination_window', $windowId,
            'nomination_window.' . $eventType, $actor, $sequence, $payload, $occurredAt,
        );
    }

    private function appendNominationEvent(
        int $tenantId,
        int $electionId,
        int $candidateId,
        int $submissionId,
        string $eventType,
        User $actor,
        array $payload,
    ): void {
        $sequence = (int) DB::table('governance_election_nomination_events')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->where('nomination_submission_id', $submissionId)->max('sequence') + 1;
        $occurredAt = now('UTC')->toDateTimeString();
        DB::table('governance_election_nomination_events')->insert([
            'tenant_id' => $tenantId,
            'election_id' => $electionId,
            'candidate_id' => $candidateId,
            'nomination_submission_id' => $submissionId,
            'sequence' => $sequence,
            'event_type' => $eventType,
            'actor_user_id' => $actor->getAuthIdentifier(),
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'occurred_at' => $occurredAt,
            'created_at' => $occurredAt,
            'updated_at' => $occurredAt,
        ]);
        $this->auditDomainEvent(
            $tenantId, $electionId, 'governance_election_nomination', $submissionId,
            'nomination.' . $eventType, $actor, $sequence, $payload, $occurredAt,
        );
    }

    private function appendCandidateEvent(int $tenantId, int $electionId, int $candidateId, string $eventType, User $actor, array $payload): void
    {
        $sequence = (int) DB::table('governance_election_candidate_events')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->where('candidate_id', $candidateId)->max('sequence') + 1;
        $occurredAt = now('UTC')->toDateTimeString();
        DB::table('governance_election_candidate_events')->insert([
            'tenant_id' => $tenantId,
            'election_id' => $electionId,
            'candidate_id' => $candidateId,
            'sequence' => $sequence,
            'event_type' => $eventType,
            'actor_user_id' => $actor->getAuthIdentifier(),
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'occurred_at' => $occurredAt,
            'created_at' => $occurredAt,
            'updated_at' => $occurredAt,
        ]);
        $this->auditDomainEvent(
            $tenantId, $electionId, 'governance_election_candidate', $candidateId,
            $eventType, $actor, $sequence, $payload, $occurredAt,
        );
    }

    private function auditDomainEvent(
        int $tenantId,
        int $electionId,
        string $resourceType,
        int $resourceId,
        string $eventType,
        User $actor,
        int $sequence,
        array $payload,
        string $occurredAt,
    ): void {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('Governance audit records must share the domain mutation transaction.');
        }

        $safePayload = array_diff_key($payload, array_flip([
            'reason', 'remarks', 'statement', 'disclosure', 'content', 'file', 'evidence',
            'password', 'token', 'secret', 'authorization',
        ]));
        $payloadDigest = hash('sha256', json_encode(
            $safePayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
        $beforeDigest = is_string($payload['before_sha256'] ?? null) ? $payload['before_sha256'] : null;
        $afterDigest = is_string($payload['after_sha256'] ?? null) ? $payload['after_sha256'] : $payloadDigest;
        $reason = $payload['reason'] ?? $payload['remarks'] ?? $payload['statement'] ?? null;
        $reasonDigest = $payload['reason_sha256'] ?? $payload['rationale_sha256']
            ?? (is_string($reason) && trim($reason) !== '' ? hash('sha256', trim($reason)) : null);
        $decision = $payload['outcome'] ?? $payload['review_status'] ?? $payload['to_status'] ?? $payload['committee_status'] ?? null;
        $idempotencyKey = is_scalar($payload['idempotency_key'] ?? null) ? (string) $payload['idempotency_key'] : null;
        $correlationKey = is_string($payload['correlation_key'] ?? null) && trim($payload['correlation_key']) !== ''
            ? $payload['correlation_key']
            : $this->auditCorrelationKey($tenantId, $electionId, $resourceType, $resourceId, $eventType, $idempotencyKey);

        if ($resourceType === 'governance_election_nomination_window') {
            $action = 'governance.election.nomination_window.' . $eventType;
        } elseif ($resourceType === 'governance_election_nomination') {
            $action = 'governance.election.nomination.' . $eventType;
        } else {
            $action = 'governance.election.' . $eventType;
        }

        $auditResourceType = $resourceType;
        $auditResourceId = $resourceId;
        if (in_array($eventType, ['candidate.evidence.attached', 'candidate.evidence.reviewed'], true)
            && is_numeric($payload['evidence_id'] ?? null)) {
            $auditResourceType = 'governance_election_candidate_evidence';
            $auditResourceId = (int) $payload['evidence_id'];
        }
        $metadata = [
            'actor_user_id' => (int) $actor->getAuthIdentifier(),
            'tenant_id' => $tenantId,
            'election_id' => $electionId,
            'candidate_id' => $resourceType === 'governance_election_candidate' ? $resourceId : ($payload['candidate_id'] ?? null),
            'evidence_id' => is_numeric($payload['evidence_id'] ?? null) ? (int) $payload['evidence_id'] : null,
            'subject_type' => $auditResourceType,
            'subject_id' => $auditResourceId,
            'action' => $eventType,
            'decision' => $decision,
            'reason_sha256' => $reasonDigest,
            'correlation_key' => $correlationKey,
            'idempotency_key' => $idempotencyKey,
            'event_sequence' => $sequence,
            'occurred_at' => $occurredAt,
            'before_sha256' => $beforeDigest,
            'after_sha256' => $afterDigest,
            'payload_sha256' => $payloadDigest,
        ];
        $oldValues = $beforeDigest === null ? null : ['sha256' => $beforeDigest];
        $newValues = ['sha256' => $afterDigest, 'event_type' => $eventType];
        if ($decision !== null) {
            $newValues['decision'] = $decision;
        }

        $entry = $this->audit->log(
            action: $action,
            data: $metadata,
            user: $actor,
            tenantId: $tenantId,
            resourceType: $auditResourceType,
            resourceId: (string) $auditResourceId,
            oldValues: $oldValues,
            newValues: $newValues,
            requestId: $correlationKey,
        );
        if ($entry === null) {
            throw new RuntimeException('Required governance audit record could not be persisted; domain transaction rolled back.');
        }
    }

    private function auditCorrelationKey(
        int $tenantId,
        int $electionId,
        string $resourceType,
        int $resourceId,
        string $eventType,
        ?string $idempotencyKey = null,
    ): string {
        $requestId = request()->header('X-Request-ID') ?? request()->header('X-Correlation-ID');
        if (is_string($requestId) && trim($requestId) !== '') {
            $requestId = trim($requestId);
            return strlen($requestId) <= 64 ? $requestId : hash('sha256', $requestId);
        }
        return hash('sha256', implode('|', [
            $tenantId, $electionId, $resourceType, $resourceId, $eventType, $idempotencyKey ?? '',
        ]));
    }

    private function authorize(User $actor, int $tenantId, string $permission): void
    {
        if (!$this->authorization->hasPermission(permissionSlug: $permission, user: $actor, tenantId: $tenantId)) {
            throw new AuthorizationException('The required election permission is not granted in this tenant.');
        }
    }
}
