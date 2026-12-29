<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use DateTimeImmutable;

final class GovernanceLegalEntityRepresentativeMandateAuthorizationService
{
    public function __construct(
        private readonly GovernanceLegalEntityRepresentativeMandateSource $source,
    ) {
    }

    public function allows(
        int $tenantId,
        int $electionId,
        int $legalEntityId,
        int $legalEntityShareholderId,
        int $representativePersonId,
        int $authenticatedActorUserId,
        string $action,
        string $scope,
        DateTimeImmutable $at,
    ): bool {
        $mandate = $this->source->findVerifiedMandate(
            $tenantId,
            $electionId,
            $legalEntityId,
            $legalEntityShareholderId,
            $representativePersonId,
            $authenticatedActorUserId,
            $action,
            $scope,
        );

        return $mandate?->authorizes(
            $tenantId,
            $electionId,
            $legalEntityId,
            $legalEntityShareholderId,
            $representativePersonId,
            $authenticatedActorUserId,
            $action,
            $scope,
            $at,
        ) ?? false;
    }
}
