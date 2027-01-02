<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Contracts;

interface FinanceApprovalAuthorityResolverContract
{
    /**
     * Resolve authority from trusted, verified corporate instruments.
     *
     * Implementations must not trust role slugs, caller-supplied authority
     * flags, or an approval record's own assertion that it is valid.
     *
     * @param array<string, mixed> $evidence
     * @return array{status:string, reason:string, authority_snapshot?:array<string,mixed>}
     */
    public function resolve(array $evidence): array;
}
