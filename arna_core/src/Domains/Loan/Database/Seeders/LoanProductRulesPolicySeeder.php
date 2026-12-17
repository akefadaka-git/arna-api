<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Loan\Database\Seeders;

use Illuminate\Database\Seeder;
use LogicException;

/**
 * Retired legacy seeder.
 *
 * Interest, grace-period, arrears and penalty terms are financial policy.
 * They must be database-configurable, versioned, independently reviewable
 * and explicitly approved before activation. This seeder must not create
 * or attach a default policy.
 */
final class LoanProductRulesPolicySeeder extends Seeder
{
    public function run(): void
    {
        throw new LogicException(
            'Static loan-policy seeding is retired. Create and approve a tenant-scoped versioned loan policy through the approved configuration workflow; no financial terms were activated.'
        );
    }
}
