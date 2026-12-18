<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

final class TenantAccessAssignmentChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    public function __construct(
        public readonly int $tenantId,
        public readonly string $subjectType,
        public readonly int $subjectId,
    ) {
    }
}
