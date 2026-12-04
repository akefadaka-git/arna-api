<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Services;

/**
 * Fail-closed structural rules for statutory-register source evidence.
 *
 * "Verified" records a distinct human attestation that the referenced source
 * and its supplied digest were checked. It does not establish legal validity,
 * title, share quantity, voting rights, or election eligibility.
 */
final class ShareholderRegisterEvidencePolicy
{
    public const STATUS_PENDING = 'pending_verification';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_REJECTED = 'rejected';

    public const EVIDENCE_TYPES = [
        'official_register_extract',
        'share_issue_instrument',
        'transfer_instrument',
        'corporate_resolution',
        'court_or_regulator_order',
        'other_source',
    ];

    /** @param array<string,mixed> $input @return array{allowed:bool,reason_codes:list<string>,attributes:array<string,mixed>} */
    public function evaluateSubmission(array $input, int $actorId): array
    {
        $reasons = [];
        $type = $input['evidence_type'] ?? null;
        $reference = $input['source_reference'] ?? null;
        $issuer = $input['issuer_name'] ?? null;
        $receivedAt = $input['received_at'] ?? null;
        $documentReference = $input['source_document_reference'] ?? null;
        $digest = $input['source_sha256'] ?? null;

        if ($actorId < 1) {
            $reasons[] = 'invalid_submitter';
        }
        if (! is_string($type) || ! in_array($type, self::EVIDENCE_TYPES, true)) {
            $reasons[] = 'invalid_evidence_type';
        }
        if (! is_string($reference) || trim($reference) === '' || mb_strlen(trim($reference)) > 160) {
            $reasons[] = 'source_reference_required';
        }
        if (! is_string($issuer) || trim($issuer) === '' || mb_strlen(trim($issuer)) > 255) {
            $reasons[] = 'issuer_name_required';
        }
        if (! is_string($receivedAt) || trim($receivedAt) === '') {
            $reasons[] = 'received_at_required';
        }
        if ($documentReference !== null && (! is_string($documentReference) || trim($documentReference) === '' || mb_strlen(trim($documentReference)) > 160)) {
            $reasons[] = 'invalid_source_document_reference';
        }
        if ($digest !== null && (! is_string($digest) || preg_match('/^[a-f0-9]{64}$/i', $digest) !== 1)) {
            $reasons[] = 'invalid_source_sha256';
        }
        if ($documentReference !== null && $digest === null) {
            $reasons[] = 'document_digest_required';
        }

        $allowed = $reasons === [];
        $attributes = $allowed ? [
            'evidence_type' => $type,
            'source_reference' => trim($reference),
            'issuer_name' => trim($issuer),
            'source_document_reference' => $documentReference === null ? null : trim($documentReference),
            'source_sha256' => $digest === null ? null : strtolower($digest),
            'source_page_reference' => isset($input['source_page_reference']) ? trim((string) $input['source_page_reference']) : null,
            'source_record_date' => $input['source_record_date'] ?? null,
            'received_at' => trim($receivedAt),
            'submitted_by' => $actorId,
            'status' => self::STATUS_PENDING,
            'version' => 1,
        ] : [];

        return ['allowed' => $allowed, 'reason_codes' => array_values(array_unique($reasons)), 'attributes' => $attributes];
    }

    /** @param array<string,mixed> $evidence @return array{allowed:bool,reason_codes:list<string>,status:string} */
    public function evaluateDecision(array $evidence, int $actorId, string $decision, string $note): array
    {
        $reasons = [];
        $submitterId = (int) ($evidence['submitted_by'] ?? 0);
        if (($evidence['status'] ?? null) !== self::STATUS_PENDING) {
            $reasons[] = 'evidence_not_pending';
        }
        if ($actorId < 1 || $submitterId < 1) {
            $reasons[] = 'invalid_actor';
        } elseif ($actorId === $submitterId) {
            $reasons[] = 'submitter_cannot_verify_own_evidence';
        }
        if (! in_array($decision, ['verify', 'reject'], true)) {
            $reasons[] = 'invalid_decision';
        }
        if (trim($note) === '') {
            $reasons[] = 'decision_note_required';
        }

        $allowed = $reasons === [];
        return [
            'allowed' => $allowed,
            'reason_codes' => array_values(array_unique($reasons)),
            'status' => ! $allowed ? (string) ($evidence['status'] ?? self::STATUS_PENDING)
                : ($decision === 'verify' ? self::STATUS_VERIFIED : self::STATUS_REJECTED),
        ];
    }
}
