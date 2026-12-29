<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use DateTimeImmutable;
use MaaleArna\Arna\Core\Domains\Governance\Services\DisabledGovernanceLegalEntityRepresentativeMandateSource;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceLegalEntityRepresentativeMandate;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceLegalEntityRepresentativeMandateAuthorizationService;
use PHPUnit\Framework\TestCase;

final class GovernanceLegalEntityRepresentativeMandateTest extends TestCase
{
    private function mandate(array $overrides = []): GovernanceLegalEntityRepresentativeMandate
    {
        $values = array_merge([
            'tenantId' => 11,
            'electionId' => 22,
            'legalEntityId' => 33,
            'legalEntityShareholderId' => 44,
            'representativePersonId' => 55,
            'representativeUserId' => 66,
            'authenticatedActorUserId' => 66,
            'permittedAction' => 'candidate.nominate',
            'permittedScope' => 'election:22:candidate.nominate',
            'mandateReference' => 'GA-MANDATE-2026-001',
            'evidenceReference' => 'registry:mandate:2026-001',
            'verificationAuthority' => 'Approved Legal/GA verification authority',
            'verificationReference' => 'LEGAL-VERIFICATION-2026-001',
            'status' => 'verified',
            'effectiveFrom' => new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
            'effectiveUntil' => new DateTimeImmutable('2027-01-01T00:00:00+00:00'),
            'verifiedAt' => new DateTimeImmutable('2026-12-11T00:00:00+00:00'),
            'revokedAt' => null,
        ], $overrides);

        return new GovernanceLegalEntityRepresentativeMandate(...$values);
    }

    public function test_verified_mandate_authorizes_only_named_principal_representative_actor_and_scope(): void
    {
        $mandate = $this->mandate();
        $at = new DateTimeImmutable('2026-12-29T12:00:00+00:00');

        $this->assertTrue($mandate->authorizes(
            11, 22, 33, 44, 55, 66, 'candidate.nominate', 'election:22:candidate.nominate', $at,
        ));

        $this->assertFalse($mandate->authorizes(
            11, 22, 33, 44, 55, 67, 'candidate.nominate', 'election:22:candidate.nominate', $at,
        ), 'A different authenticated actor cannot exercise the named representative mandate.');
        $this->assertFalse($mandate->authorizes(
            11, 22, 33, 44, 56, 66, 'candidate.nominate', 'election:22:candidate.nominate', $at,
        ), 'A different Person cannot exercise the mandate.');
        $this->assertFalse($mandate->authorizes(
            11, 22, 34, 44, 55, 66, 'candidate.nominate', 'election:22:candidate.nominate', $at,
        ), 'A different legal entity cannot exercise the mandate.');
        $this->assertFalse($mandate->authorizes(
            11, 22, 33, 45, 55, 66, 'candidate.nominate', 'election:22:candidate.nominate', $at,
        ), 'A different legal-entity shareholder principal cannot exercise the mandate.');
        $this->assertFalse($mandate->authorizes(
            11, 23, 33, 44, 55, 66, 'candidate.nominate', 'election:22:candidate.nominate', $at,
        ), 'A mandate cannot cross elections.');
        $this->assertFalse($mandate->authorizes(
            12, 22, 33, 44, 55, 66, 'candidate.nominate', 'election:22:candidate.nominate', $at,
        ), 'A mandate cannot cross tenants.');
        $this->assertFalse($mandate->authorizes(
            11, 22, 33, 44, 55, 66, 'candidate.nominate', 'election:22:all-actions', $at,
        ), 'A mandate cannot exceed its permitted scope.');
    }

    public function test_expired_future_effective_unverified_and_revoked_mandates_are_rejected(): void
    {
        $at = new DateTimeImmutable('2026-12-29T12:00:00+00:00');
        foreach ([
            $this->mandate(['effectiveUntil' => new DateTimeImmutable('2026-12-28T23:59:59+00:00')]),
            $this->mandate(['effectiveFrom' => new DateTimeImmutable('2026-12-30T00:00:00+00:00')]),
            $this->mandate(['status' => 'pending']),
            $this->mandate(['revokedAt' => new DateTimeImmutable('2026-12-20T00:00:00+00:00')]),
            $this->mandate(['verifiedAt' => null]),
            $this->mandate(['verifiedAt' => new DateTimeImmutable('2026-12-30T00:00:00+00:00')]),
        ] as $mandate) {
            $this->assertFalse($mandate->authorizes(
                11, 22, 33, 44, 55, 66, 'candidate.nominate', 'election:22:candidate.nominate', $at,
            ));
        }
    }

    public function test_missing_evidence_or_verification_authority_is_not_an_authorization(): void
    {
        $at = new DateTimeImmutable('2026-12-29T12:00:00+00:00');
        foreach ([
            $this->mandate(['evidenceReference' => '']),
            $this->mandate(['verificationAuthority' => '']),
            $this->mandate(['verificationReference' => '']),
            $this->mandate(['mandateReference' => '']),
        ] as $mandate) {
            $this->assertFalse($mandate->authorizes(
                11, 22, 33, 44, 55, 66, 'candidate.nominate', 'election:22:candidate.nominate', $at,
            ));
        }
    }

    public function test_disabled_authoritative_source_fails_closed_even_with_representative_account_assertion(): void
    {
        $authorization = new GovernanceLegalEntityRepresentativeMandateAuthorizationService(
            new DisabledGovernanceLegalEntityRepresentativeMandateSource(),
        );

        $this->assertFalse($authorization->allows(
            11, 22, 33, 44, 55, 66, 'candidate.nominate',
            'election:22:candidate.nominate',
            new DateTimeImmutable('2026-12-29T12:00:00+00:00'),
        ));
    }
}
