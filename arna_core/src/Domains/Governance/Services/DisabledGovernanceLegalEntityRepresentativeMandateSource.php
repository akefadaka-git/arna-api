<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

/**
 * Explicit fail-closed source until Legal/GA approves and connects an
 * authoritative mandate registry.
 */
final class DisabledGovernanceLegalEntityRepresentativeMandateSource implements GovernanceLegalEntityRepresentativeMandateSource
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
    ): ?GovernanceLegalEntityRepresentativeMandate {
        return null;
    }
}
