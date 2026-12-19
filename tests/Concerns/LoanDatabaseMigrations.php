<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

/**
 * DatabaseMigrations with safe, bounded schema setup for loan-domain tests.
 *
 * Loan migrations include intentionally irreversible history migrations, so
 * Laravel's normal per-test rollback is not suitable. On a persistent MySQL
 * test database, migrate once per PHP process and clear application data
 * before each subsequent test. This retains real commits for afterCommit
 * assertions while avoiding a full migrate:fresh for every test.
 *
 * SQLite (including :memory:) retains the original per-test migrate:fresh
 * behavior because its connection/database lifetime differs and its migration
 * cost is not the timeout bottleneck being corrected here.
 */
trait LoanDatabaseMigrations
{
    use DatabaseMigrations {
        runDatabaseMigrations as protected runDatabaseMigrationsWithRollback;
    }

    public function runDatabaseMigrations(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'mysql') {
            $this->artisan('migrate:fresh')->assertExitCode(0);

            return;
        }

        $databaseKey = implode('|', [
            $connection->getName(),
            (string) $connection->getConfig('host'),
            (string) $connection->getConfig('port'),
            $connection->getDatabaseName(),
        ]);

        if (! isset(LoanDatabaseMigrationState::$migratedDatabases[$databaseKey])) {
            $this->artisan('migrate:fresh')->assertExitCode(0);
            LoanDatabaseMigrationState::$migratedDatabases[$databaseKey] = true;

            return;
        }

        $this->clearApplicationTables($connection);
    }

    /**
     * Clear test rows while retaining migration-defined reference data.
     */
    private function clearApplicationTables(Connection $connection): void
    {
        $prefix = $connection->getTablePrefix();
        $preservedTables = ['migrations', 'document_type_catalogue'];
        $normalizeTableName = static function ($name) use ($prefix): ?string {
            if (! is_string($name)) {
                return null;
            }

            return $prefix !== '' && str_starts_with($name, $prefix)
                ? substr($name, strlen($prefix))
                : $name;
        };

        $tables = collect($connection->getSchemaBuilder()->getTables())
            ->map(static fn ($table): ?string => $normalizeTableName(data_get($table, 'name')))
            ->filter(static fn ($name): bool => is_string($name)
                && ! in_array($name, $preservedTables, true))
            ->values();

        $autoIncrementTables = collect($connection->select(
            "SELECT DISTINCT TABLE_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND EXTRA LIKE '%auto_increment%'"
        ))
            ->map(static fn ($column): ?string => $normalizeTableName(data_get($column, 'TABLE_NAME')))
            ->filter(static fn ($name): bool => is_string($name))
            ->all();

        $connection->statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach ($tables as $table) {
                $connection->table($table)->delete();

                if (in_array($table, $autoIncrementTables, true)) {
                    $wrappedTable = $connection->getQueryGrammar()->wrapTable($table);
                    $connection->statement("ALTER TABLE {$wrappedTable} AUTO_INCREMENT = 1");
                }
            }
        } finally {
            $connection->statement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}

/**
 * Process-wide migration state shared by every loan test class in one shard.
 *
 * @internal
 */
final class LoanDatabaseMigrationState
{
    /** @var array<string, true> */
    public static array $migratedDatabases = [];
}
