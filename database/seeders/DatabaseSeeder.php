<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Database\Seeders\Support\SeederRegistry;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceChartOfAccountsSeeder;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductRulesPolicySeeder;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductsSeeder;
use MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareClassSeeder;

/**
 * Complete ARNA production database initialization entry point.
 *
 * php artisan db:seed --force executes the baseline, canonical identity
 * initialization, corporate-site drafts, and every registered controlled
 * domain reference seeder in dependency order. Any missing prerequisite or
 * failed seeder aborts the command; nothing is silently skipped.
 */
final class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        // Validate the complete registry and every hard prerequisite before
        // the first write, so an incomplete production source record cannot
        // leave the database half-initialized.
        SeederRegistry::validate();

        $this->command?->info('ARNA complete database initialization started.');

        // Establish tenant/RBAC reference data, then canonical identities and
        // draft-only corporate content. This orchestrator validates its own
        // exact registry order before writing.
        $this->call(ArnaCoreSeeder::class);

        // Execute every remaining registered production domain seeder.
        // Product policy depends on loan products; finance CoA requires at
        // least one pre-existing active legal entity and fails if absent.
        $this->call([
            ShareClassSeeder::class,
            LoanProductsSeeder::class,
            LoanProductRulesPolicySeeder::class,
            FinanceChartOfAccountsSeeder::class,
        ]);

        $this->command?->info(
            'ARNA complete database initialization finished: baseline, identities, corporate drafts, share classes, loan products, loan policy and finance chart of accounts executed.'
        );
    }
}
