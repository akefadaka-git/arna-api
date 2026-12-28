<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\FileManagement\Services\FileService;
use MaaleArna\Arna\Core\Exceptions\FileException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class GovernanceElectionCertificationService
{
    private const REQUIRED_CERTIFICATION_EVIDENCE = [
        'legal_electorate',
        'candidate_list',
        'voting_channel',
        'tally',
        'reconciliation',
        'committee_resolution',
        'audit_verification',
    ];

    private const ALLOWED_EVIDENCE_TYPES = [
        'legal_electorate',
        'candidate_list',
        'voting_channel',
        'tally',
        'reconciliation',
        'committee_resolution',
        'audit_verification',
        'ratification_authority',
        'ratification_resolution',
    ];

    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly FileService $files,
    ) {
    }

    public function show(int $tenantId, int $electionId, User $actor): array
    {
        $this->authorize($actor, $tenantId, 'governance.election.certification.view');
        $this->election($tenantId, $electionId);

        return [
            'evidence' => DB::table('governance_election_certification_evidence')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->orderBy('id')->get(),
            'certification' => DB::table('governance_election_certifications')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->orderByDesc('version')->first(),
        ];
    }

    public function showRatifications(int $tenantId, int $electionId, User $actor): array
    {
        $this->authorize($actor, $tenantId, 'governance.election.ratification.view');
        $this->election($tenantId, $electionId);
        return DB::table('governance_election_ratifications')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)->orderBy('version')->get()->all();
    }

    public function recordEvidence(
        int $tenantId,
        int $electionId,
        string $evidenceType,
        int $documentId,
        string $sourceReference,
        User $actor,
    ): object {
        $permission = in_array($evidenceType, ['ratification_authority', 'ratification_resolution'], true)
            ? 'governance.election.ratification.prepare'
            : 'governance.election.certification.prepare';
        $this->authorize($actor, $tenantId, $permission);
        if (!in_array($evidenceType, self::ALLOWED_EVIDENCE_TYPES, true)
            || $documentId < 1 || mb_strlen(trim($sourceReference)) < 5 || mb_strlen($sourceReference) > 200) {
            throw ValidationException::withMessages(['evidence' => 'A supported evidence type, published document and source reference are required.']);
        }

        [$document, $digest] = $this->publishedDocument($tenantId, $documentId, $actor);

        return DB::transaction(function () use ($tenantId, $electionId, $evidenceType, $document, $digest, $sourceReference, $actor): object {
            $this->election($tenantId, $electionId, true);
            $id = DB::table('governance_election_certification_evidence')->insertGetId([
                'tenant_id' => $tenantId,
                'election_id' => $electionId,
                'evidence_type' => $evidenceType,
                'document_id' => (int) $document->getKey(),
                'content_sha256' => $digest,
                'source_reference' => trim($sourceReference),
                'status' => 'pending_verification',
                'recorded_by' => (int) $actor->getAuthIdentifier(),
                'recorded_at' => now('UTC'),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->appendEvent($tenantId, $electionId, 'evidence', $id, 'recorded', $actor, [
                'evidence_type' => $evidenceType, 'document_id' => (int) $document->getKey(), 'sha256' => $digest,
            ]);
            return DB::table('governance_election_certification_evidence')->where('id', $id)->first();
        }, 3);
    }

    public function verifyEvidence(int $tenantId, int $electionId, int $evidenceId, string $reason, User $actor): object
    {
        $this->authorize($actor, $tenantId, 'governance.election.certification.verify');
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'An evidence-verification reason of at least 10 characters is required.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $evidenceId, $reason, $actor): object {
            $this->election($tenantId, $electionId, true);
            $evidence = DB::table('governance_election_certification_evidence')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('id', $evidenceId)->lockForUpdate()->first();
            if (!$evidence) {
                throw new NotFoundHttpException('Certification evidence was not found in this tenant and election.');
            }
            if ($evidence->status !== 'pending_verification'
                || (int) $evidence->recorded_by === (int) $actor->getAuthIdentifier()) {
                throw new ConflictHttpException('Evidence must be pending and verified by an actor other than its recorder.');
            }
            [, $actualDigest] = $this->publishedDocument($tenantId, (int) $evidence->document_id, $actor);
            if (!hash_equals(strtolower((string) $evidence->content_sha256), $actualDigest)) {
                throw new ConflictHttpException('The published evidence bytes changed after they were recorded.');
            }
            DB::table('governance_election_certification_evidence')->where('id', $evidenceId)->update([
                'status' => 'verified',
                'verified_by' => (int) $actor->getAuthIdentifier(),
                'verified_at' => now('UTC'),
                'verification_reason' => trim($reason),
                'updated_at' => now('UTC'),
            ]);
            $this->appendEvent($tenantId, $electionId, 'evidence', $evidenceId, 'verified', $actor, [
                'sha256' => $actualDigest, 'reason' => trim($reason),
            ]);
            return DB::table('governance_election_certification_evidence')->where('id', $evidenceId)->first();
        }, 3);
    }

    public function prepareCertification(int $tenantId, int $electionId, User $actor): object
    {
        $this->authorize($actor, $tenantId, 'governance.election.certification.prepare');

        return DB::transaction(function () use ($tenantId, $electionId, $actor): object {
            $election = $this->election($tenantId, $electionId, true);
            if (!in_array($election->status, ['authorized', 'scheduled', 'voting', 'completed', 'closed'], true)
                || empty($election->authority_evidence_id) || empty($election->authority_verified_by)
                || empty($election->authority_verified_at) || empty($election->rule_set_digest)) {
                throw new ConflictHttpException('Certification is blocked until current, independently verified election authority and an approved rule-set exist.');
            }
            $this->assertVerifiedAuthority($tenantId, $electionId, $election);
            $candidateDigest = $this->candidateSnapshotDigest($tenantId, $electionId);
            $evidence = $this->verifiedEvidenceManifest($tenantId, $electionId, self::REQUIRED_CERTIFICATION_EVIDENCE);
            $manifestDigest = hash('sha256', json_encode([
                'evidence' => $evidence, 'authority_evidence_id' => (int) $election->authority_evidence_id,
                'authority_reference' => (string) $election->authority_reference,
                'rule_set_version' => (string) $election->rule_set_version,
                'rule_set_digest' => strtolower((string) $election->rule_set_digest),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $latestPrepared = DB::table('governance_election_certifications')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('status', 'prepared')->orderByDesc('version')->first();
            if ($latestPrepared && hash_equals((string) $latestPrepared->candidate_snapshot_digest, $candidateDigest)
                && hash_equals((string) $latestPrepared->evidence_manifest_digest, $manifestDigest)) {
                return $latestPrepared;
            }
            $version = (int) DB::table('governance_election_certifications')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->max('version') + 1;
            $id = DB::table('governance_election_certifications')->insertGetId([
                'tenant_id' => $tenantId,
                'election_id' => $electionId,
                'version' => $version,
                'status' => 'prepared',
                'candidate_snapshot_digest' => $candidateDigest,
                'evidence_manifest_digest' => $manifestDigest,
                'evidence_manifest' => json_encode([
                    'evidence' => $evidence,
                    'authority_evidence_id' => (int) $election->authority_evidence_id,
                    'authority_reference' => (string) $election->authority_reference,
                    'rule_set_version' => (string) $election->rule_set_version,
                    'rule_set_digest' => strtolower((string) $election->rule_set_digest),
                    'voter_register_is_not_legal_eligibility' => true,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'prepared_by' => (int) $actor->getAuthIdentifier(),
                'prepared_at' => now('UTC'),
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->appendEvent($tenantId, $electionId, 'certification', $id, 'prepared', $actor, [
                'version' => $version, 'candidate_snapshot_digest' => $candidateDigest,
                'evidence_manifest_digest' => $manifestDigest,
            ]);
            return DB::table('governance_election_certifications')->where('id', $id)->first();
        }, 3);
    }

    public function decideCertification(
        int $tenantId,
        int $electionId,
        int $certificationId,
        int $expectedVersion,
        string $decision,
        string $reason,
        int $quorumRequired,
        array $approvingMemberIds,
        string $quorumReference,
        User $actor,
    ): object {
        $this->authorize($actor, $tenantId, 'governance.election.certification.decide');
        if ($decision !== 'certify' && $decision !== 'reject') {
            throw ValidationException::withMessages(['decision' => 'Certification decision must be certify or reject.']);
        }
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 2000
            || $quorumRequired < 1 || trim($quorumReference) === '' || mb_strlen($quorumReference) > 200) {
            throw ValidationException::withMessages(['decision' => 'A reasoned decision, positive quorum and quorum-rule reference are required.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $certificationId, $expectedVersion, $decision, $reason, $quorumRequired, $approvingMemberIds, $quorumReference, $actor): object {
            $this->election($tenantId, $electionId, true);
            $cert = DB::table('governance_election_certifications')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $certificationId)->lockForUpdate()->first();
            if (!$cert) throw new NotFoundHttpException('Certification package not found.');
            if ($cert->status !== 'prepared' || (int) $cert->version !== $expectedVersion) {
                throw new ConflictHttpException('Certification package is not prepared or its version is stale.');
            }
            $approvers = $this->assertCommitteeQuorum($tenantId, $electionId, $approvingMemberIds, $quorumRequired, (int) $actor->getAuthIdentifier());
            $committeeResolution = $this->verifiedEvidenceOfType($tenantId, $electionId, 'committee_resolution');
            if (!$committeeResolution || !hash_equals((string) $committeeResolution->source_reference, trim($quorumReference))) {
                throw new ConflictHttpException('The quorum reference must match the independently verified committee-resolution evidence.');
            }
            if ($decision === 'certify') {
                $this->assertPreparedEvidenceCurrent($tenantId, $electionId, $cert, $actor);
            }
            $digest = hash('sha256', json_encode([
                'tenant_id' => $tenantId, 'election_id' => $electionId, 'certification_id' => $certificationId,
                'version' => $expectedVersion + 1, 'decision' => $decision, 'decided_by' => (int) $actor->getAuthIdentifier(), 'reason' => trim($reason),
                'quorum_required' => $quorumRequired, 'approving_member_ids' => $approvers,
                'quorum_reference' => trim($quorumReference), 'evidence_manifest_digest' => $cert->evidence_manifest_digest,
                'candidate_snapshot_digest' => $cert->candidate_snapshot_digest,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            DB::table('governance_election_certifications')->where('id', $certificationId)->update([
                'status' => $decision === 'certify' ? 'certified' : 'rejected',
                'version' => $expectedVersion + 1,
                'decided_by' => (int) $actor->getAuthIdentifier(),
                'decision' => $decision,
                'decision_reason' => trim($reason),
                'quorum_required' => $quorumRequired,
                'approving_member_ids' => json_encode($approvers, JSON_THROW_ON_ERROR),
                'quorum_reference' => trim($quorumReference),
                'decided_at' => now('UTC'),
                'certification_digest' => $digest,
                'updated_at' => now('UTC'),
            ]);
            $this->appendEvent($tenantId, $electionId, 'certification', $certificationId, 'decision_recorded', $actor, [
                'decision' => $decision, 'digest' => $digest, 'approving_member_ids' => $approvers,
            ]);
            return DB::table('governance_election_certifications')->where('id', $certificationId)->first();
        }, 3);
    }

    public function verifyCertification(int $tenantId, int $electionId, int $certificationId, string $reason, User $actor): object
    {
        $this->authorize($actor, $tenantId, 'governance.election.certification.verify');
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'An independent verification reason of at least 10 characters is required.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $certificationId, $reason, $actor): object {
            $this->election($tenantId, $electionId, true);
            $cert = DB::table('governance_election_certifications')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $certificationId)->lockForUpdate()->first();
            if (!$cert) throw new NotFoundHttpException('Certification package not found.');
            if ($cert->status !== 'certified' || (int) $cert->prepared_by === (int) $actor->getAuthIdentifier()
                || (int) $cert->decided_by === (int) $actor->getAuthIdentifier()) {
                throw new ConflictHttpException('Verification requires a certified package and a verifier distinct from its preparer and certifier.');
            }
            $this->assertPreparedEvidenceCurrent($tenantId, $electionId, $cert);
            if (!$this->verifyEventChain($tenantId, $electionId, 'certification', $certificationId)) {
                throw new ConflictHttpException('Certification event-chain verification failed.');
            }
            DB::table('governance_election_certifications')->where('id', $certificationId)->update([
                'status' => 'verified',
                'verified_by' => (int) $actor->getAuthIdentifier(),
                'verified_at' => now('UTC'),
                'verification_reason' => trim($reason),
                'updated_at' => now('UTC'),
            ]);
            $this->appendEvent($tenantId, $electionId, 'certification', $certificationId, 'independently_verified', $actor, [
                'certification_digest' => $cert->certification_digest, 'reason' => trim($reason),
            ]);
            return DB::table('governance_election_certifications')->where('id', $certificationId)->first();
        }, 3);
    }

    public function decideRatification(
        int $tenantId,
        int $electionId,
        int $certificationId,
        int $resolutionEvidenceId,
        string $idempotencyKey,
        string $resolutionReference,
        string $decision,
        string $reason,
        int $quorumRequired,
        array $approvingMemberIds,
        User $actor,
    ): object {
        $this->authorize($actor, $tenantId, 'governance.election.ratification.decide');
        if (!in_array($decision, ['ratified', 'rejected', 'deferred'], true)
            || trim($idempotencyKey) === '' || mb_strlen($idempotencyKey) > 100
            || trim($resolutionReference) === '' || mb_strlen($resolutionReference) > 200
            || mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > 2000 || $quorumRequired < 1) {
            throw ValidationException::withMessages(['ratification' => 'A supported ratification outcome, resolution reference, reason and positive quorum are required.']);
        }

        return DB::transaction(function () use ($tenantId, $electionId, $certificationId, $resolutionEvidenceId, $idempotencyKey, $resolutionReference, $decision, $reason, $quorumRequired, $approvingMemberIds, $actor): object {
            $this->election($tenantId, $electionId, true);
            $cert = DB::table('governance_election_certifications')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $certificationId)->lockForUpdate()->first();
            if (!$cert || $cert->status !== 'verified') {
                throw new ConflictHttpException('Ratification requires independently verified certification.');
            }
            if (in_array((int) $actor->getAuthIdentifier(), [(int) $cert->prepared_by, (int) $cert->decided_by, (int) $cert->verified_by], true)) {
                throw new AuthorizationException('The certification preparer, certifier or verifier cannot record ratification.');
            }
            $authority = $this->verifiedEvidenceOfType($tenantId, $electionId, 'ratification_authority');
            $resolution = DB::table('governance_election_certification_evidence')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $resolutionEvidenceId)
                ->where('evidence_type', 'ratification_resolution')->where('status', 'verified')->first();
            if (!$authority || !$resolution) {
                throw new ConflictHttpException('Verified ratifying-organ authority and resolution evidence are required.');
            }
            if (!hash_equals(trim($resolutionReference), (string) $resolution->source_reference)) {
                throw new ConflictHttpException('The supplied ratification resolution reference must match the independently verified resolution evidence.');
            }
            if (!$this->verifyEventChain($tenantId, $electionId, 'evidence', (int) $authority->id)
                || !$this->verifyEventChain($tenantId, $electionId, 'evidence', (int) $resolution->id)) {
                throw new ConflictHttpException('Ratification evidence event-chain verification failed.');
            }
            [, $authorityBytesDigest] = $this->publishedDocument($tenantId, (int) $authority->document_id, $actor);
            [, $resolutionBytesDigest] = $this->publishedDocument($tenantId, (int) $resolution->document_id, $actor);
            if ((int) $actor->getAuthIdentifier() === (int) $authority->recorded_by
                || (int) $actor->getAuthIdentifier() === (int) $authority->verified_by
                || (int) $actor->getAuthIdentifier() === (int) $resolution->recorded_by
                || (int) $actor->getAuthIdentifier() === (int) $resolution->verified_by
                || !hash_equals((string) $authority->content_sha256, $authorityBytesDigest)
                || !hash_equals((string) $resolution->content_sha256, $resolutionBytesDigest)) {
                throw new ConflictHttpException('Ratification authority or resolution document changed after independent verification.');
            }
            $latestRatification = DB::table('governance_election_ratifications')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->orderByDesc('version')->first();
            if ($latestRatification && $latestRatification->status === 'ratified') {
                throw new ConflictHttpException('This election already has a ratified result; a new ratification cannot silently supersede it.');
            }
            $approvers = $this->assertTenantQuorum($tenantId, $approvingMemberIds, $quorumRequired, (int) $actor->getAuthIdentifier());
            if (array_intersect($approvers, [(int) $cert->prepared_by, (int) $cert->decided_by, (int) $cert->verified_by]) !== []) {
                throw new AuthorizationException('Certification preparer, certifier and verifier cannot participate in the ratifying quorum.');
            }
            $requestDigest = hash('sha256', json_encode([
                'certification_id' => $certificationId, 'resolution_evidence_id' => $resolutionEvidenceId,
                'resolution_reference' => trim($resolutionReference), 'decision' => $decision,
                'reason' => trim($reason), 'quorum_required' => $quorumRequired, 'approving_member_ids' => $approvers,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $existing = DB::table('governance_election_ratifications')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('idempotency_key', trim($idempotencyKey))->first();
            if ($existing) {
                if (!hash_equals((string) $existing->request_digest, $requestDigest)) {
                    throw new ConflictHttpException('The ratification idempotency key was reused with a different decision payload.');
                }
                return $existing;
            }
            $version = (int) DB::table('governance_election_ratifications')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)->max('version') + 1;
            $digest = hash('sha256', json_encode([
                'tenant_id' => $tenantId, 'election_id' => $electionId, 'certification_digest' => $cert->certification_digest,
                'resolution_digest' => $resolution->content_sha256, 'authority_digest' => $authority->content_sha256,
                'decision' => $decision, 'reason' => trim($reason), 'request_digest' => $requestDigest, 'quorum_required' => $quorumRequired,
                'approving_member_ids' => $approvers, 'resolution_reference' => trim($resolutionReference), 'version' => $version,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $id = DB::table('governance_election_ratifications')->insertGetId([
                'tenant_id' => $tenantId, 'election_id' => $electionId, 'certification_id' => $certificationId,
                'version' => $version, 'status' => $decision, 'idempotency_key' => trim($idempotencyKey),
                'request_digest' => $requestDigest, 'resolution_evidence_id' => $resolutionEvidenceId,
                'resolution_reference' => trim($resolutionReference), 'quorum_required' => $quorumRequired,
                'approving_member_ids' => json_encode($approvers, JSON_THROW_ON_ERROR),
                'decided_by' => (int) $actor->getAuthIdentifier(), 'decision_reason' => trim($reason),
                'decided_at' => now('UTC'), 'ratification_digest' => $digest,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->appendEvent($tenantId, $electionId, 'ratification', $id, 'decision_recorded', $actor, [
                'decision' => $decision, 'digest' => $digest, 'certification_id' => $certificationId,
            ]);
            return DB::table('governance_election_ratifications')->where('id', $id)->first();
        }, 3);
    }

    private function candidateSnapshotDigest(int $tenantId, int $electionId): string
    {
        $candidates = DB::table('governance_election_candidates')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->orderBy('id')->get()->toArray();
        $cases = DB::table('governance_election_candidate_cases')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->orderBy('id')->get()->toArray();
        if ($candidates === []) throw new ConflictHttpException('Certification is blocked because no persisted candidate list exists.');
        foreach ($candidates as $candidate) {
            $decision = DB::table('governance_election_candidate_decisions')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('candidate_id', $candidate->id)
                ->orderByDesc('aggregate_version')->first();
            $finalStatus = in_array($candidate->status, ['eligible', 'ineligible', 'approved_for_election'], true);
            $decisionMatches = $decision && (
                ($candidate->status === 'approved_for_election' && $decision->outcome === 'eligible')
                || (in_array($candidate->status, ['eligible', 'ineligible'], true) && $decision->outcome === $candidate->status)
            );
            if (!$finalStatus || !$decisionMatches) {
                throw new ConflictHttpException('Certification is blocked until every candidate has a persisted final eligibility decision matching the current candidate state.');
            }
        }
        if (DB::table('governance_election_candidate_cases')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->whereNotIn('status', ['upheld', 'dismissed'])->exists()) {
            throw new ConflictHttpException('Certification is blocked while any candidate objection or appeal remains unresolved.');
        }
        foreach (['governance_election_nomination_windows', 'governance_election_candidate_case_windows'] as $table) {
            if (DB::getSchemaBuilder()->hasTable($table)
                && DB::table($table)->where('tenant_id', $tenantId)->where('election_id', $electionId)
                    ->whereNotIn('status', ['closed'])->exists()) {
                throw new ConflictHttpException('Certification is blocked until all configured nomination, objection and appeal windows are closed.');
            }
        }
        $decisions = DB::table('governance_election_candidate_decisions')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->orderBy('candidate_id')->orderBy('aggregate_version')->get()->toArray();
        return hash('sha256', json_encode(['candidates' => $candidates, 'decisions' => $decisions, 'cases' => $cases], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function verifiedEvidenceManifest(int $tenantId, int $electionId, array $requiredTypes): array
    {
        $rows = DB::table('governance_election_certification_evidence')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('status', 'verified')->orderBy('evidence_type')->orderBy('id')->get();
        $manifest = [];
        foreach ($requiredTypes as $type) {
            $row = $rows->where('evidence_type', $type)->last();
            if (!$row) throw new ConflictHttpException("Certification is blocked: verified {$type} evidence is missing.");
            $manifest[] = [
                'id' => (int) $row->id, 'type' => $type, 'document_id' => (int) $row->document_id,
                'sha256' => strtolower((string) $row->content_sha256), 'source_reference' => (string) $row->source_reference,
                'recorded_by' => (int) $row->recorded_by, 'verified_by' => (int) $row->verified_by,
            ];
        }
        return $manifest;
    }

    private function assertPreparedEvidenceCurrent(int $tenantId, int $electionId, object $cert, User $actor): void
    {
        $election = $this->election($tenantId, $electionId);
        $this->assertVerifiedAuthority($tenantId, $electionId, $election);
        $authorityEvidence = DB::table('governance_election_authority_evidence')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('id', $election->authority_evidence_id)->first();
        [, $authorityDigest] = $this->publishedDocument($tenantId, (int) $authorityEvidence->document_id, $actor);
        if (!hash_equals(strtolower((string) $authorityEvidence->content_sha256), $authorityDigest)) {
            throw new ConflictHttpException('The published election authority document changed after verification.');
        }
        $manifest = $this->verifiedEvidenceManifest($tenantId, $electionId, self::REQUIRED_CERTIFICATION_EVIDENCE);
        $digest = hash('sha256', json_encode([
            'evidence' => $manifest, 'authority_evidence_id' => (int) $election->authority_evidence_id,
            'authority_reference' => (string) $election->authority_reference,
            'rule_set_version' => (string) $election->rule_set_version,
            'rule_set_digest' => strtolower((string) $election->rule_set_digest),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if (!hash_equals((string) $cert->evidence_manifest_digest, $digest)
            || !hash_equals((string) $cert->candidate_snapshot_digest, $this->candidateSnapshotDigest($tenantId, $electionId))) {
            throw new ConflictHttpException('Certification evidence or candidate list changed after package preparation.');
        }
        foreach ($manifest as $item) {
            $row = DB::table('governance_election_certification_evidence')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('id', $item['id'])->first();
            if (!$this->verifyEventChain($tenantId, $electionId, 'evidence', (int) $row->id)) {
                throw new ConflictHttpException('A certification evidence event chain failed verification.');
            }
            [, $actual] = $this->publishedDocument($tenantId, (int) $row->document_id, $actor);
            if (!hash_equals($item['sha256'], $actual)) throw new ConflictHttpException('A published certification evidence document changed after verification.');
        }
    }

    private function assertVerifiedAuthority(int $tenantId, int $electionId, object $election): void
    {
        $evidence = DB::table('governance_election_authority_evidence')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('id', $election->authority_evidence_id)
            ->where('status', 'verified')->whereNotNull('reviewed_by')->whereNotNull('verified_by')
            ->whereNotNull('verified_at')->whereColumn('recorded_by', '<>', 'reviewed_by')
            ->whereColumn('recorded_by', '<>', 'verified_by')->whereColumn('reviewed_by', '<>', 'verified_by')->first();
        if (!$evidence || !hash_equals((string) $election->authority_reference, (string) $evidence->instrument_reference)) {
            throw new ConflictHttpException('The election authority evidence is missing, stale or not independently verified.');
        }
    }

    private function assertCommitteeQuorum(int $tenantId, int $electionId, array $ids, int $required, int $actorId): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) < $required || !in_array($actorId, $ids, true)) {
            throw new ConflictHttpException('The certification decision does not meet its recorded committee quorum or omit the acting certifier.');
        }
        foreach ($ids as $id) {
            $member = DB::table('governance_election_committee_members')->where('tenant_id', $tenantId)
                ->where('election_id', $electionId)->where('user_id', $id)->where('status', 'active')->first();
            if (!$member || ($member->member_role ?? null) !== 'committee_member'
                || $member->recused_at !== null
                || !DB::table('person_tenant_accesses')->where('tenant_id', $tenantId)
                    ->where('person_id', (int) ($member->person_id ?? 0))->where('status', 'active')->exists()) {
                throw new AuthorizationException('Every certifying member must have an active committee appointment and no election-wide recusal.');
            }
        }
        return $ids;
    }

    private function assertTenantQuorum(int $tenantId, array $ids, int $required, int $actorId): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) < $required || !in_array($actorId, $ids, true)) {
            throw new ConflictHttpException('The ratification decision does not meet its documented quorum or omit the acting ratifier.');
        }
        foreach ($ids as $id) {
            if (!DB::table('tenant_memberships')->where('tenant_id', $tenantId)->where('user_id', $id)->exists()
                || !DB::table('users')->where('id', $id)->where('is_active', true)->whereNull('deleted_at')->exists()) {
                throw new AuthorizationException('Every ratifying member must be an active user with membership in this tenant.');
            }
        }
        return $ids;
    }

    private function verifiedEvidenceOfType(int $tenantId, int $electionId, string $type): ?object
    {
        return DB::table('governance_election_certification_evidence')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('evidence_type', $type)->where('status', 'verified')
            ->orderByDesc('id')->first();
    }

    private function verifyEventChain(int $tenantId, int $electionId, string $type, int $aggregateId): bool
    {
        $previous = null;
        $rows = DB::table('governance_election_certification_events')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('aggregate_type', $type)->where('aggregate_id', $aggregateId)
            ->orderBy('sequence')->get();
        if ($rows->isEmpty()) return false;
        foreach ($rows as $index => $row) {
            if ((int) $row->sequence !== $index + 1 || $row->previous_event_digest !== $previous) return false;
            $expected = hash('sha256', json_encode([
                'tenant_id' => $tenantId, 'election_id' => $electionId, 'aggregate_type' => $type,
                'aggregate_id' => $aggregateId, 'sequence' => (int) $row->sequence, 'event_type' => $row->event_type,
                'actor_user_id' => (int) $row->actor_user_id, 'payload' => json_decode($row->payload, true),
                'previous_event_digest' => $previous, 'occurred_at' => (string) $row->occurred_at,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (!hash_equals((string) $row->event_digest, $expected)) return false;
            $previous = $expected;
        }
        return true;
    }

    private function appendEvent(int $tenantId, int $electionId, string $type, int $aggregateId, string $eventType, User $actor, array $payload): void
    {
        $last = DB::table('governance_election_certification_events')->where('tenant_id', $tenantId)
            ->where('election_id', $electionId)->where('aggregate_type', $type)->where('aggregate_id', $aggregateId)
            ->orderByDesc('sequence')->first();
        $sequence = (int) ($last->sequence ?? 0) + 1;
        $previous = $last->event_digest ?? null;
        $occurredAt = now('UTC')->format('Y-m-d H:i:s');
        $canonical = [
            'tenant_id' => $tenantId, 'election_id' => $electionId, 'aggregate_type' => $type,
            'aggregate_id' => $aggregateId, 'sequence' => $sequence, 'event_type' => $eventType,
            'actor_user_id' => (int) $actor->getAuthIdentifier(), 'payload' => $payload,
            'previous_event_digest' => $previous, 'occurred_at' => $occurredAt,
        ];
        $digest = hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        DB::table('governance_election_certification_events')->insert([
            'tenant_id' => $tenantId, 'election_id' => $electionId, 'aggregate_type' => $type,
            'aggregate_id' => $aggregateId, 'sequence' => $sequence, 'event_type' => $eventType,
            'actor_user_id' => (int) $actor->getAuthIdentifier(),
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'previous_event_digest' => $previous, 'event_digest' => $digest,
            'occurred_at' => $occurredAt,
        ]);
    }

    private function publishedDocument(int $tenantId, int $documentId, User $actor): array
    {
        try {
            $document = $this->files->find($documentId, false, $actor);
            $response = $document ? $this->files->download($document, $actor) : null;
            $bytes = $response?->getContent();
        } catch (FileException) {
            $document = null;
            $bytes = false;
        }
        if (!$document || (int) $document->tenant_id !== $tenantId || $document->status !== 'published'
            || !is_string($bytes) || $bytes === '') {
            throw ValidationException::withMessages(['document_id' => 'Evidence must be a published, non-deleted document with readable bytes in this tenant.']);
        }
        return [$document, hash('sha256', $bytes)];
    }

    private function election(int $tenantId, int $electionId, bool $lock = false): object
    {
        $query = DB::table('governance_elections')->where('tenant_id', $tenantId)->where('id', $electionId);
        if ($lock) $query->lockForUpdate();
        $election = $query->first();
        if (!$election) throw new NotFoundHttpException('Election not found in this tenant.');
        return $election;
    }

    private function authorize(User $actor, int $tenantId, string $permission): void
    {
        if ($tenantId < 1 || !$this->authorization->hasPermission(permissionSlug: $permission, user: $actor, tenantId: $tenantId)) {
            throw new AuthorizationException('The required certification or ratification permission is not granted in this tenant.');
        }
    }
}
