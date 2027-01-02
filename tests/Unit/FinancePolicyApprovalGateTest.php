<?php

declare(strict_types=1);

namespace Tests\Unit;

use LogicException;
use MaaleArna\Arna\Core\Domains\Finance\Contracts\FinanceApprovalAuthorityResolverContract;
use MaaleArna\Arna\Core\Domains\Finance\Services\FinancePolicyApprovalGate;
use MaaleArna\Arna\Core\Domains\Finance\Services\UnresolvedFinanceApprovalAuthorityResolver;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class FinancePolicyApprovalGateTest extends TestCase
{
    #[Test]
    public function every_finance_policy_requirement_is_blocked_when_evidence_is_missing(): void
    {
        $result = (new FinancePolicyApprovalGate(new UnresolvedFinanceApprovalAuthorityResolver()))->evaluate([]);

        self::assertFalse($result['ready']);
        self::assertCount(11, $result['blocked']);
        self::assertSame('approval_evidence_missing', $result['requirements']['corporate_authority']['reason']);
    }

    #[Test]
    public function an_approval_record_cannot_self_assert_competent_authority(): void
    {
        $evidence = $this->completeEvidence();
        $result = (new FinancePolicyApprovalGate(new UnresolvedFinanceApprovalAuthorityResolver()))
            ->evaluate($this->evidenceForEveryRequirement($evidence));

        self::assertFalse($result['ready']);
        self::assertSame('competent_authority_not_verified', $result['requirements']['corporate_authority']['reason']);
        self::assertCount(11, $result['blocked']);
    }

    #[Test]
    public function incomplete_or_unhashed_approval_evidence_is_rejected_before_authority_resolution(): void
    {
        $evidence = $this->completeEvidence();
        unset($evidence['authority_source_sha256']);

        $resolver = new class implements FinanceApprovalAuthorityResolverContract {
            public function resolve(array $evidence): array
            {
                throw new LogicException('Authority resolver must not run for an incomplete evidence envelope.');
            }
        };

        $result = (new FinancePolicyApprovalGate($resolver))->evaluate([
            'corporate_authority' => $evidence,
        ]);

        self::assertSame('approval_evidence_incomplete', $result['requirements']['corporate_authority']['reason']);
    }

    #[Test]
    public function missing_requirement_specific_evidence_is_rejected(): void
    {
        $evidence = $this->completeEvidence();
        $evidence['evidence_refs'] = [];

        $resolver = new class implements FinanceApprovalAuthorityResolverContract {
            public function resolve(array $evidence): array
            {
                throw new LogicException('Authority resolver must not run without requirement-specific evidence.');
            }
        };

        $result = (new FinancePolicyApprovalGate($resolver))->evaluate([
            'corporate_authority' => $evidence,
        ]);

        self::assertSame('approval_evidence_incomplete', $result['requirements']['corporate_authority']['reason']);
    }

    #[Test]
    public function even_verified_authority_cannot_use_an_expired_decision(): void
    {
        $evidence = $this->completeEvidence();
        $evidence['effective_from'] = '2020-01-01T00:00:00+00:00';
        $evidence['effective_until'] = '2020-12-31T23:59:59+00:00';

        $resolver = new class implements FinanceApprovalAuthorityResolverContract {
            public function resolve(array $evidence): array
            {
                return ['status' => 'verified', 'reason' => 'Test-only verified authority.'];
            }
        };

        $result = (new FinancePolicyApprovalGate($resolver))->evaluate([
            'corporate_authority' => $evidence,
        ]);

        self::assertSame('approval_not_current', $result['requirements']['corporate_authority']['reason']);
    }

    /** @return array<string, array<string, mixed>> */
    private function evidenceForEveryRequirement(array $evidence): array
    {
        $result = [];
        foreach (config('finance.policy_approval_requirements_v1') as $key => $requirement) {
            $copy = $evidence;
            $copy['evidence_refs'] = $requirement['required_evidence'];
            $result[$key] = $copy;
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function completeEvidence(): array
    {
        $requirements = config('finance.policy_approval_requirements_v1');

        return [
            'status' => 'approved',
            'decision_reference' => 'RES-TEST-001',
            'decision_sha256' => str_repeat('a', 64),
            'authority_source_reference' => 'CERTIFIED-INSTRUMENT-TEST',
            'authority_source_sha256' => str_repeat('b', 64),
            'approver_actor_id' => 1,
            'approver_office' => 'TEST-ONLY',
            'approved_at' => gmdate(DATE_ATOM),
            'effective_from' => '2020-01-01T00:00:00+00:00',
            'effective_until' => null,
            'evidence_refs' => $requirements['corporate_authority']['required_evidence'],
        ];
    }
}
