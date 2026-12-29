<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use DateTimeImmutable;

/**
 * Immutable authority evidence contract. It is a verifier input, not proof by
 * itself; callers must obtain it from an approved authoritative source.
 */
final readonly class GovernanceLegalEntityRepresentativeMandate
{
    public function __construct(
        public int $tenantId,
        public int $electionId,
        public int $legalEntityId,
        public int $legalEntityShareholderId,
        public int $representativePersonId,
        public int $representativeUserId,
        public int $authenticatedActorUserId,
        public string $permittedAction,
        public string $permittedScope,
        public string $mandateReference,
        public string $evidenceReference,
        public string $verificationAuthority,
        public string $verificationReference,
        public string $status,
        public DateTimeImmutable $effectiveFrom,
        public ?DateTimeImmutable $effectiveUntil,
        public ?DateTimeImmutable $verifiedAt,
        public ?DateTimeImmutable $revokedAt,
    ) {
    }

    public function authorizes(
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
        if (
            min(
                $this->tenantId, $this->electionId, $this->legalEntityId,
                $this->legalEntityShareholderId, $this->representativePersonId,
                $this->representativeUserId, $this->authenticatedActorUserId,
            ) < 1
            || $tenantId < 1 || $electionId < 1 || $legalEntityId < 1
            || $legalEntityShareholderId < 1 || $representativePersonId < 1
            || $authenticatedActorUserId < 1
            || trim($action) === '' || trim($scope) === ''
            || $this->tenantId !== $tenantId
            || $this->electionId !== $electionId
            || $this->legalEntityId !== $legalEntityId
            || $this->legalEntityShareholderId !== $legalEntityShareholderId
            || $this->representativePersonId !== $representativePersonId
            || $this->representativeUserId !== $authenticatedActorUserId
            || $this->authenticatedActorUserId !== $authenticatedActorUserId
            || $this->permittedAction !== $action
            || $this->permittedScope !== $scope
        ) {
            return false;
        }

        if (
            $this->status !== 'verified'
            || $this->revokedAt !== null
            || $this->verifiedAt === null
            || $this->verifiedAt > $at
            || trim($this->mandateReference) === ''
            || trim($this->evidenceReference) === ''
            || trim($this->verificationAuthority) === ''
            || trim($this->verificationReference) === ''
            || $this->effectiveFrom > $at
            || ($this->effectiveUntil !== null && $this->effectiveUntil < $at)
        ) {
            return false;
        }

        return true;
    }
}
