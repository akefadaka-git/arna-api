<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

/**
 * Implementations must read a legally authoritative, tenant-scoped mandate
 * registry and verify that the authenticated User is linked to the named
 * representative Person. No production source is approved by this change.
 */
interface GovernanceLegalEntityRepresentativeMandateSource
{
    public function findVerifiedMandate(
        int $tenantId,
        int $electionId,
        int $legalEntityId,
        int $legalEntityShareholderId,
        int $representativePersonId,
        int $authenticatedActorUserId,
        string $action,
        string $scope,
    ): ?GovernanceLegalEntityRepresentativeMandate;
}
