<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use DateTimeImmutable;
use MaaleArna\Arna\Core\Domains\Finance\Contracts\FinanceApprovalAuthorityResolverContract;

/**
 * Fail-closed gate for Finance policy and production integration readiness.
 *
 * Approval evidence is not authority by itself. A trusted resolver must verify
 * the operative source, competent body, approver mandate, signatures, quorum,
 * scope, and effective dates before any requirement can be considered closed.
 */
final class FinancePolicyApprovalGate
{
    public function __construct(
        private readonly FinanceApprovalAuthorityResolverContract $authorityResolver,
    ) {
    }

    /**
     * @param array<string, array<string, mixed>> $evidenceByRequirement
     * @return array{ready:bool, requirements:array<string,array<string,mixed>>, blocked:list<string>}
     */
    public function evaluate(array $evidenceByRequirement): array
    {
        $requirements = config('finance.policy_approval_requirements_v1', []);
        $results = [];
        $blocked = [];

        foreach ($requirements as $key => $requirement) {
            $evidence = $evidenceByRequirement[$key] ?? null;
            $reason = null;

            if (!is_array($evidence)) {
                $reason = 'approval_evidence_missing';
            } elseif (($evidence['status'] ?? null) !== 'approved') {
                $reason = 'approval_not_final';
            } elseif (!$this->hasEvidenceEnvelope($evidence, $requirement)) {
                $reason = 'approval_evidence_incomplete';
            } else {
                $authority = $this->authorityResolver->resolve($evidence);
                if (($authority['status'] ?? null) !== 'verified') {
                    $reason = 'competent_authority_not_verified';
                } elseif (!$this->isWithinEffectivePeriod($evidence)) {
                    $reason = 'approval_not_current';
                }
            }

            $results[$key] = [
                'status' => $reason === null ? 'approved' : 'blocked',
                'reason' => $reason,
                'title' => $requirement['title'],
                'authority_route' => $requirement['authority_route'],
            ];

            if ($reason !== null) {
                $blocked[] = $key;
            }
        }

        return [
            'ready' => $blocked === [] && $requirements !== [],
            'requirements' => $results,
            'blocked' => $blocked,
        ];
    }

    /**
     * @param array<string, mixed> $evidence
     * @param array<string, mixed> $requirement
     */
    private function hasEvidenceEnvelope(array $evidence, array $requirement): bool
    {
        foreach ([
            'decision_reference',
            'decision_sha256',
            'authority_source_reference',
            'authority_source_sha256',
            'approver_actor_id',
            'approver_office',
            'approved_at',
            'effective_from',
            'evidence_refs',
        ] as $field) {
            if (!isset($evidence[$field]) || (is_string($evidence[$field]) && trim($evidence[$field]) === '')) {
                return false;
            }
        }

        if (!is_array($evidence['evidence_refs']) || !array_is_list($evidence['evidence_refs'])) {
            return false;
        }

        foreach (($requirement['required_evidence'] ?? []) as $requiredEvidence) {
            if (!in_array($requiredEvidence, $evidence['evidence_refs'], true)) {
                return false;
            }
        }

        return preg_match('/^[a-f0-9]{64}$/i', (string) $evidence['decision_sha256']) === 1
            && preg_match('/^[a-f0-9]{64}$/i', (string) $evidence['authority_source_sha256']) === 1
            && filter_var($evidence['approver_actor_id'], FILTER_VALIDATE_INT) !== false
            && (int) $evidence['approver_actor_id'] > 0;
    }

    /** @param array<string, mixed> $evidence */
    private function isWithinEffectivePeriod(array $evidence): bool
    {
        try {
            $now = new DateTimeImmutable('now');
            $from = new DateTimeImmutable((string) $evidence['effective_from']);
            $until = isset($evidence['effective_until'])
                ? new DateTimeImmutable((string) $evidence['effective_until'])
                : null;
            $approvedAt = new DateTimeImmutable((string) $evidence['approved_at']);
        } catch (\Throwable) {
            return false;
        }

        return $approvedAt <= $now && $from <= $now && ($until === null || $until >= $now);
    }
}
