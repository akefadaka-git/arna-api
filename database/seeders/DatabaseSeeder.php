<?php

declare(strict_types=1);

namespace Database\Seeders;

use Database\Seeders\Support\SeederRegistry;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceChartOfAccountsSeeder;
use MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareClassSeeder;
use RuntimeException;

/**
 * Complete ARNA production database initialization entry point.
 *
 * php artisan db:seed --force executes every registered production seeder
 * through dependency-ordered orchestrators. Demo/test fixtures and retired
 * hard-coded loan catalogue/policy seeders are excluded. Required schema is
 * checked before initialization. The canonical legal entity is bootstrapped
 * before Finance catalogues.
 */
final class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /** @var list<class-string> */
    private const EXPECTED_INITIALIZATION_ORDER = [
        ArnaCoreSeeder::class,
        ShareClassSeeder::class,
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

        // Approved reference catalogues follow their dependencies. Loan
        // products and financial terms are deliberately not seeded: their
        // legacy static seeders now fail closed pending the approved,
        // tenant-scoped versioned configuration workflow.
        $this->call([
            ShareClassSeeder::class,
            FinanceChartOfAccountsSeeder::class,
        ]);

        $this->command?->info(
            'ARNA production initialization finished: approved core, share-class and Finance references executed; demo fixtures and retired loan catalogue/policy seeders excluded.'
        );
    }

    /**
     * Fail before any baseline writes when the required legal-entity schema
     * is missing or incompatible.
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
