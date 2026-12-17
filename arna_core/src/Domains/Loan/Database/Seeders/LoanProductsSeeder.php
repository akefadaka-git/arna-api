<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Loan\Database\Seeders;

use Illuminate\Database\Seeder;
use LogicException;

/**
 * Retired legacy seeder.
 *
 * Loan products are tenant-scoped business configuration and must be
 * created through the approved database-configurable workflow. Static
 * product identities, limits, terms or activation flags must never be
 * provisioned by the default production seed sequence.
 */
final class LoanProductsSeeder extends Seeder
{
    public function run(): void
    {
        throw new LogicException(
            'Static loan-product seeding is retired. Configure tenant-specific products through the approved, versioned loan configuration workflow; no products were created.'
        );
    }
}
