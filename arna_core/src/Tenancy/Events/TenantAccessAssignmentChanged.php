<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Tenancy\\Events;

use Illuminate\\Contracts\\Events\\ShouldDispatchAfterCommit;

final class TenantAccessAssignmentChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $tenantId,
        public readonly string $subjectType,
        public readonly int $subjectId,
    ) {
    }
}
