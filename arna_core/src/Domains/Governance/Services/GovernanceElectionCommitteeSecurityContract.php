<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use MaaleArna\Arna\Core\Auth\Models\User;

/**
 * Narrow collaboration contract for candidate screening and the election
 * committee security chain. The concrete implementation remains final.
 */
interface GovernanceElectionCommitteeSecurityContract
{
    public function assertMayDecide(
        int $tenantId,
        int $electionId,
        int $candidatePersonId,
        User $actor,
    ): void;

    /**
     * @param array<string, mixed> $payload
     */
    public function recordCandidateSecurityEvent(
        int $tenantId,
        int $electionId,
        int $candidateId,
        int $candidatePersonId,
        string $eventType,
        array $payload,
        User $actor,
        string $reference,
    ): void;
}
