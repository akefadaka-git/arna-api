<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Services;

use MaaleArna\Arna\Core\Domains\Finance\Contracts\FinanceApprovalAuthorityResolverContract;

/**
 * Safe default until certified operative Articles/bylaws and adopted
 * resolutions are reconciled and a trusted authority resolver is implemented.
 */
final class UnresolvedFinanceApprovalAuthorityResolver implements FinanceApprovalAuthorityResolverContract
{
    public function resolve(array $evidence): array
    {
        return [
            'status' => 'unresolved',
            'reason' => 'No verified corporate authority registry is available. The supplied evidence cannot self-authorize.',
        ];
    }
}
