<?php

declare(strict_types=1);

namespace Database\Seeders;

use Database\Seeders\Support\SeederRegistry;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceChartOfAccountsSeeder;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductRulesPolicySeeder;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductsSeeder;
use MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareClassSeeder;
use RuntimeException;

/**
 * Complete ARNA production database initialization entry point.
 *
 * php artisan db:seed --force executes every registered production seeder
 * through dependency-ordered orchestrators. Demo/test fixtures are excluded.
 * Required source records are checked before the first write; missing
 * prerequisites fail the command rather than silently skipping a seeder.
 */
final class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /** @var list<class-string> */
    private const EXPECTED_INITIALIZATION_ORDER = [
        ArnaCoreSeeder::class,
        ShareClassSeeder::class,
        LoanProductsSeeder::class,
        LoanProductRulesPolicySeeder::class,
        FinanceChartOfAccountsSeeder::class,
    ];

    public function run(): void
    {
        $definition = SeederRegistry::definitions()[self::class] ?? null;
        if ($definition === null || $definition['prerequisites'] !== self::EXPECTED_INITIALIZATION_ORDER) {
            throw new RuntimeException(
                'ARNA default seeder order differs from the validated production initialization plan.'
            );
        }

        SeederRegistry::validate();
        $this->assertLegalEntitySchemaExists();

        $this->command?->info('ARNA complete database initialization started.');

        // ArnaCoreSeeder executes tenant/application/RBAC reference data first,
        // then approved bootstrap identities, shareholder records and draft
        // corporate pages. It never publishes corporate content.
        $this->call(ArnaCoreSeeder::class);
        $this->assertRequiredSourceRecordsExist();

        // Controlled domain catalogues follow their dependencies:
        // share classes; loan products; versioned lending policy; then CoA.
        $this->call([
            ShareClassSeeder::class,
            LoanProductsSeeder::class,
            LoanProductRulesPolicySeeder::class,
            FinanceChartOfAccountsSeeder::class,
        ]);

        $this->command?->info(
            'ARNA complete database initialization finished: all registered production seeders executed in dependency order; fixtures excluded.'
        );
    }

    /**
     * Fail before the baseline creates or changes any record if Finance's
     * required authoritative legal-entity source is not present.
     *
     * This is an application-level seeder prerequisite, not a request for an
     * operator to inspect production data manually. The same rule is exercised
     * on disposable MySQL by the clean-install workflow.
     */
    private function assertLegalEntitySchemaExists(): void
    {
        if (! Schema::hasTable('legal_entities')) {
            throw new RuntimeException(
                'ARNA default seeding requires the legal_entities migration. Run migrations before db:seed.'
            );
        }

        foreach (['id', 'tenant_id', 'code', 'name_en', 'base_currency', 'status'] as $column) {
            if (! Schema::hasColumn('legal_entities', $column)) {
                throw new RuntimeException(
                    "ARNA default seeding requires legal_entities.{$column}; run the current migrations before db:seed."
                );
            }
        }
    }

    /**
     * The canonical first-install entity must exist before controlled Finance
     * catalogues execute. ArnaCoreSeeder establishes it after the tenant
     * baseline and before any identity initialization.
     */
    private function assertRequiredSourceRecordsExist(): void
    {
        $hasActiveEntity = DB::table('legal_entities')
            ->where('status', 'active')
            ->exists();

        if (! $hasActiveEntity) {
            throw new RuntimeException(
                'ARNA default seeding requires an active legal entity after first-install bootstrap; no Finance catalogues were run.'
            );
        }
    }
}
