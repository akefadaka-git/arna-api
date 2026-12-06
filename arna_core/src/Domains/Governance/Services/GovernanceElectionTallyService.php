<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class GovernanceElectionTallyService
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function records(int $tenantId, int $electionId): array
    {
        return DB::table('governance_election_tally_records')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->orderByDesc('revision')->get()
            ->map(static fn ($record): array => (array) $record)->all();
    }

    public function prepare(int $tenantId, int $electionId, array $reconciliation, array $candidateTallies,
        string $sheetReference, string $signatureReference, string $reason, User $actor,
        string $recordType = 'tally', ?int $parentRecordId = null): array
    {
        $this->syntheticOnly();
        $permission = $recordType === 'recount' ? 'governance.election.tally.recount' : 'governance.election.tally.prepare';
        $this->authorize($actor, $tenantId, $permission);
        $reconciliation = $this->validateReconciliation($reconciliation);
        $candidateTallies = $this->validateCandidateTallies($tenantId, $electionId, $candidateTallies);
        foreach (['tally_sheet_reference' => $sheetReference, 'teller_signature_reference' => $signatureReference] as $key => $value) {
            if (trim($value) === '' || mb_strlen($value) > 200) {
                throw ValidationException::withMessages([$key => 'A durable source reference of at most 200 characters is required.']);
            }
        }
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'A reason of 10 to 2000 characters is required.']);
        }
        if (!in_array($recordType, ['tally', 'recount'], true)) {
            throw ValidationException::withMessages(['record_type' => 'Unsupported tally record type.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $reconciliation, $candidateTallies, $sheetReference,
            $signatureReference, $reason, $actor, $recordType, $parentRecordId): array {
            $box = DB::table('governance_election_ballot_boxes')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->lockForUpdate()->first();
            if (!$box || $box->state !== 'closed') {
                throw ValidationException::withMessages(['ballot_box' => 'A confirmed, closed ballot box is required before tally or recount.']);
            }
            if (DB::table('governance_election_certifications')->where('tenant_id', $tenantId)->where('election_id', $electionId)->exists()) {
                throw new ConflictHttpException('A certified election cannot accept another tally or recount.');
            }
            $closedCounts = json_decode((string) $box->closure_counts, true, 512, JSON_THROW_ON_ERROR);
            foreach (['issued', 'cast', 'spoiled', 'unused', 'returned'] as $key) {
                if ((int) $reconciliation[$key] !== (int) ($closedCounts[$key] ?? -1)) {
                    throw ValidationException::withMessages(['reconciliation.' . $key => 'Tally reconciliation must match the independently confirmed ballot-box closure counts.']);
                }
            }
            if ($recordType === 'tally' && $parentRecordId !== null) {
                throw ValidationException::withMessages(['parent_record_id' => 'An initial tally cannot have a parent record.']);
            }
            if ($recordType === 'recount') {
                $parent = DB::table('governance_election_tally_records')->where('tenant_id', $tenantId)
                    ->where('election_id', $electionId)->where('id', $parentRecordId)->lockForUpdate()->first();
                $latestApprovedId = DB::table('governance_election_tally_records')->where('tenant_id', $tenantId)
                    ->where('election_id', $electionId)->orderByDesc('revision')->value('id');
                if (!$parent || $parent->state !== 'approved' || (int) $latestApprovedId !== (int) $parentRecordId) {
                    throw ValidationException::withMessages(['parent_record_id' => 'A recount must link to the latest independently approved tally.']);
                }
                if (DB::table('governance_election_tally_records')->where('tenant_id', $tenantId)
                    ->where('election_id', $electionId)->where('state', 'pending_review')->exists()) {
                    throw new ConflictHttpException('Resolve the pending tally review before creating a recount.');
                }
            } elseif (DB::table('governance_election_tally_records')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->exists()) {
                throw new ConflictHttpException('An initial tally already exists; subsequent counts must be recorded as linked recounts.');
            }

            $ballotTokens = DB::table('governance_election_anonymous_ballots')->where('election_id', $electionId)
                ->where('ballot_state', 'cast')->orderBy('id')->pluck('ballot_token')->all();
            $ballotSetDigest = hash('sha256', implode('|', $ballotTokens));
            if ((int) $reconciliation['cast'] !== count($ballotTokens)) {
                throw ValidationException::withMessages(['reconciliation.cast' => 'The tally cast count must match the closed anonymous ballot set.']);
            }
            $revision = (int) DB::table('governance_election_tally_records')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->max('revision') + 1;
            $payload = [
                'tenant_id' => $tenantId, 'election_id' => $electionId, 'revision' => $revision,
                'record_type' => $recordType, 'parent_record_id' => $parentRecordId,
                'reconciliation' => $reconciliation, 'candidate_tallies' => $candidateTallies,
                'ballot_set_digest' => $ballotSetDigest, 'tally_sheet_reference' => trim($sheetReference),
                'teller_signature_reference' => trim($signatureReference), 'prepared_by' => (int) $actor->getAuthIdentifier(),
                'preparation_reason' => trim($reason),
            ];
            $digest = $this->digest($payload);
            $storedPayload = $payload;
            $storedPayload['reconciliation'] = json_encode($reconciliation, JSON_THROW_ON_ERROR);
            $storedPayload['candidate_tallies'] = json_encode($candidateTallies, JSON_THROW_ON_ERROR);
            $id = DB::table('governance_election_tally_records')->insertGetId($storedPayload + [
                'state' => 'pending_review', 'record_digest' => $digest,
                'prepared_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return (array) DB::table('governance_election_tally_records')->where('id', $id)->first();
        }, 3);
    }

    public function approve(int $tenantId, int $electionId, int $recordId, string $reason, User $actor): array
    {
        $this->syntheticOnly();
        $this->authorize($actor, $tenantId, 'governance.election.tally.approve');
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => 'An independent approval reason of 10 to 1000 characters is required.']);
        }
        return DB::transaction(function () use ($tenantId, $electionId, $recordId, $reason, $actor): array {
            $record = DB::table('governance_election_tally_records')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $recordId)->lockForUpdate()->first();
            if (!$record || $record->state !== 'pending_review') {
                throw new ConflictHttpException('The tally record is missing or no longer pending review.');
            }
            if ((int) $record->prepared_by === (int) $actor->getAuthIdentifier()) {
                throw ValidationException::withMessages(['reviewer' => 'The tally preparer cannot approve their own tally.']);
            }
            $currentDigest = $this->ballotSetDigest($electionId);
            if (!hash_equals((string) $record->ballot_set_digest, $currentDigest)) {
                throw new ConflictHttpException('The anonymous ballot set changed after tally preparation; the tally must be prepared again.');
            }
            $payload = [
                'tenant_id' => (int) $record->tenant_id, 'election_id' => (int) $record->election_id,
                'revision' => (int) $record->revision, 'record_type' => $record->record_type,
                'parent_record_id' => $record->parent_record_id === null ? null : (int) $record->parent_record_id,
                'reconciliation' => json_decode((string) $record->reconciliation, true, 512, JSON_THROW_ON_ERROR),
                'candidate_tallies' => json_decode((string) $record->candidate_tallies, true, 512, JSON_THROW_ON_ERROR),
                'ballot_set_digest' => $record->ballot_set_digest, 'tally_sheet_reference' => $record->tally_sheet_reference,
                'teller_signature_reference' => $record->teller_signature_reference, 'prepared_by' => (int) $record->prepared_by,
                'preparation_reason' => $record->preparation_reason,
            ];
            if (!hash_equals((string) $record->record_digest, $this->digest($payload))) {
                throw new ConflictHttpException('The tally record digest does not match its stored evidence.');
            }
            DB::table('governance_election_tally_records')->where('id', $recordId)->update([
                'state' => 'approved', 'approved_by' => (int) $actor->getAuthIdentifier(),
                'approved_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.u'), 'updated_at' => now(),
            ]);
            return (array) DB::table('governance_election_tally_records')->where('id', $recordId)->first();
        }, 3);
    }

    public function certify(int $tenantId, int $electionId, int $recordId, string $evidenceReference, string $reason, User $actor): array
    {
        $this->syntheticOnly();
        $this->authorize($actor, $tenantId, 'governance.election.results.certify');
        if (trim($evidenceReference) === '' || mb_strlen($evidenceReference) > 200
            || mb_strlen(trim($reason)) < 20 || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['certification' => 'A durable evidence reference and a reason of 20 to 2000 characters are required.']);
        }
        return DB::transaction(function () use ($tenantId, $electionId, $recordId, $evidenceReference, $reason, $actor): array {
            $box = DB::table('governance_election_ballot_boxes')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->lockForUpdate()->first();
            $record = DB::table('governance_election_tally_records')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $recordId)->lockForUpdate()->first();
            if (!$box || $box->state !== 'closed' || !$record || $record->state !== 'approved') {
                throw ValidationException::withMessages(['certification' => 'A closed ballot box and independently approved tally are required before certification.']);
            }
            $latest = DB::table('governance_election_tally_records')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->orderByDesc('revision')->value('id');
            if ((int) $latest !== $recordId) {
                throw ValidationException::withMessages(['tally_record_id' => 'Only the latest approved tally or recount can be certified.']);
            }
            if (in_array((int) $actor->getAuthIdentifier(), [(int) $record->prepared_by, (int) $record->approved_by], true)) {
                throw ValidationException::withMessages(['certifier' => 'The certifier must be independent from both tally preparation and approval.']);
            }
            if (DB::table('governance_election_certifications')->where('tenant_id', $tenantId)->where('election_id', $electionId)->exists()) {
                throw new ConflictHttpException('This election already has a certification record.');
            }
            $now = Carbon::now('UTC')->format('Y-m-d H:i:s.u');
            $certificatePayload = [
                'tenant_id' => $tenantId, 'election_id' => $electionId, 'tally_record_id' => $recordId,
                'tally_digest' => $record->record_digest, 'certified_by' => (int) $actor->getAuthIdentifier(),
                'evidence_reference' => trim($evidenceReference), 'reason' => trim($reason), 'certified_at' => $now,
            ];
            $storedCertificate = $certificatePayload;
            unset($storedCertificate['reason']);
            $storedCertificate['certification_reason'] = trim($reason);
            $id = DB::table('governance_election_certifications')->insertGetId($storedCertificate + [
                'state' => 'certified', 'certificate_digest' => $this->digest($certificatePayload),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return (array) DB::table('governance_election_certifications')->where('id', $id)->first();
        }, 3);
    }

    public function publishedResult(int $tenantId, int $electionId): array
    {
        $cert = DB::table('governance_election_certifications')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('state', 'certified')->first();
        if (!$cert) throw new ConflictHttpException('No certified aggregate result is available for publication.');
        $tally = DB::table('governance_election_tally_records')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('id', $cert->tally_record_id)->where('state', 'approved')->first();
        if (!$tally || !hash_equals((string) $cert->tally_digest, (string) $tally->record_digest)) {
            throw new ConflictHttpException('The certified tally evidence no longer matches its certification digest.');
        }
        $certificatePayload = [
            'tenant_id' => (int) $cert->tenant_id, 'election_id' => (int) $cert->election_id,
            'tally_record_id' => (int) $cert->tally_record_id, 'tally_digest' => $cert->tally_digest,
            'certified_by' => (int) $cert->certified_by, 'evidence_reference' => $cert->evidence_reference,
            'reason' => $cert->certification_reason, 'certified_at' => $cert->certified_at,
        ];
        if (!hash_equals((string) $cert->certificate_digest, $this->digest($certificatePayload))) {
            throw new ConflictHttpException('The certification record digest does not match its stored evidence.');
        }
        return [
            'election_id' => $electionId, 'revision' => (int) $tally->revision,
            'record_type' => $tally->record_type,
            'reconciliation' => json_decode((string) $tally->reconciliation, true, 512, JSON_THROW_ON_ERROR),
            'candidate_tallies' => json_decode((string) $tally->candidate_tallies, true, 512, JSON_THROW_ON_ERROR),
            'certification' => [
                'state' => $cert->state, 'certified_at' => $cert->certified_at,
                'certificate_digest' => $cert->certificate_digest, 'evidence_reference' => $cert->evidence_reference,
            ],
            'notice' => 'Synthetic aggregate only. The service does not determine winners, thresholds, seat allocation or legal authority.',
        ];
    }


    private function digest(array $payload): string
    {
        return hash('sha256', json_encode($this->canonicalize($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value);
        foreach ($value as $key => $item) $value[$key] = $this->canonicalize($item);
        return $value;
    }

    private function validateReconciliation(array $counts): array
    {
        $keys = ['issued', 'cast', 'spoiled', 'unused', 'returned', 'valid', 'invalid', 'challenged'];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $counts) || filter_var($counts[$key], FILTER_VALIDATE_INT) === false || (int) $counts[$key] < 0) {
                throw ValidationException::withMessages(['reconciliation.' . $key => 'Each reconciliation count must be a non-negative integer.']);
            }
            $counts[$key] = (int) $counts[$key];
        }
        if ($counts['cast'] !== $counts['valid'] + $counts['invalid'] + $counts['challenged']) {
            throw ValidationException::withMessages(['reconciliation' => 'Cast ballots must reconcile to valid, invalid and challenged ballots.']);
        }
        return $counts;
    }

    private function validateCandidateTallies(int $tenantId, int $electionId, array $rows): array
    {
        if ($rows === []) throw ValidationException::withMessages(['candidate_tallies' => 'At least one candidate tally row is required.']);
        $normalized = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['candidate_id'], $row['votes'], $row['voting_weight'])
                || filter_var($row['candidate_id'], FILTER_VALIDATE_INT) === false
                || filter_var($row['votes'], FILTER_VALIDATE_INT) === false || (int) $row['votes'] < 0
                || !is_numeric($row['voting_weight']) || (float) $row['voting_weight'] < 0) {
                throw ValidationException::withMessages(['candidate_tallies' => 'Each row requires candidate_id, non-negative votes and non-negative voting_weight.']);
            }
            $candidateId = (int) $row['candidate_id'];
            if (isset($seen[$candidateId]) || !DB::table('governance_election_candidates')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $candidateId)->where('status', 'eligible')->exists()) {
                throw ValidationException::withMessages(['candidate_tallies' => 'Candidate rows must be unique, eligible and belong to this tenant election.']);
            }
            $seen[$candidateId] = true;
            $normalized[] = ['candidate_id' => $candidateId, 'votes' => (int) $row['votes'], 'voting_weight' => (string) $row['voting_weight']];
        }
        return $normalized;
    }

    private function ballotSetDigest(int $electionId): string
    {
        $tokens = DB::table('governance_election_anonymous_ballots')->where('election_id', $electionId)
            ->where('ballot_state', 'cast')->orderBy('id')->pluck('ballot_token')->all();
        return hash('sha256', implode('|', $tokens));
    }

    private function syntheticOnly(): void
    {
        if (!app()->environment(['local', 'testing'])) {
            throw new AuthorizationException('Synthetic election tally and certification endpoints are disabled outside local and test environments.');
        }
    }

    private function authorize(User $actor, int $tenantId, string $permission): void
    {
        if ($tenantId < 1 || !$this->authorization->hasPermission(permissionSlug: $permission, user: $actor, tenantId: $tenantId)) {
            throw new AuthorizationException('The required election tally permission is not granted in this tenant.');
        }
    }
}
