<?php

declare(strict_types=1);

use Illuminate\\Contracts\\Console\\Kernel;
use Illuminate\\Database\\QueryException;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getenv('ARNA_MIGRATION_PROBE') !== '1') {
    fwrite(STDERR, "Set ARNA_MIGRATION_PROBE=1 to run the disposable migration probe.\n");
    exit(2);
}

$originalDefault = config('database.default');
$originalConfig = config("database.connections.{$originalDefault}");
$driver = DB::connection()->getDriverName();

if (!in_array($driver, ['mysql', 'sqlite'], true)) {
    throw new RuntimeException("Unsupported migration probe driver: {$driver}");
}

$probeDatabase = null;
$adminConnection = null;

try {
    if ($driver === 'mysql') {
        $adminConnection = DB::connection();
        $probeDatabase = 'arna_nomination_probe_' . substr(
            hash('sha256', (string) (getenv('GITHUB_RUN_ID') ?: 'local') . ':' . getmypid()),
            0,
            12,
        );
        $adminConnection->statement(
            "CREATE DATABASE `{$probeDatabase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );

        $probeConfig = $originalConfig;
        $probeConfig['database'] = $probeDatabase;
        config(['database.connections.nomination_probe' => $probeConfig]);
    } else {
        config([
            'database.connections.nomination_probe' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
    }

    config(['database.default' => 'nomination_probe']);
    DB::purge('nomination_probe');
    DB::reconnect('nomination_probe');

    Schema::create('shareholders', function ($table): void {
        $table->unsignedBigInteger('id')->primary();
        $table->unsignedBigInteger('tenant_id');
        $table->unique(['tenant_id', 'id'], 'shareholders_tenant_id_uq');
    });

    Schema::create('governance_election_nomination_submissions', function ($table): void {
        $table->id();
        $table->unsignedBigInteger('tenant_id');
        $table->unsignedBigInteger('election_id');
        $table->unsignedBigInteger('candidate_id');
        $table->unsignedBigInteger('nominated_by_shareholder_id');
        $table->unique(
            ['tenant_id', 'election_id', 'candidate_id', 'nominated_by_shareholder_id'],
            'gov_nom_holder_candidate_uq',
        );
        $table->foreign(
            ['tenant_id', 'nominated_by_shareholder_id'],
            'gov_nom_shareholder_fk',
        )->references(['tenant_id', 'id'])->on('shareholders')->restrictOnDelete();
    });

    $migration = require dirname(__DIR__)
        . '/arna_core/src/Domains/Governance/Database/Migrations/2026_12_17_090000_allow_authorized_user_nomination.php';

    $assertSchema = static function (bool $nullable) use ($driver): void {
        $columns = Schema::getColumns('governance_election_nomination_submissions');
        $column = collect($columns)->first(
            static fn (array $item): bool => $item['name'] === 'nominated_by_shareholder_id'
        );

        if ($column === null || (bool) $column['nullable'] !== $nullable) {
            throw new RuntimeException('Nominator nullability does not match the expected migration state.');
        }

        $indexes = Schema::getIndexes('governance_election_nomination_submissions');
        $unique = collect($indexes)->first(
            static fn (array $item): bool => $item['name'] === 'gov_nom_holder_candidate_uq'
        );
        if ($unique === null || !(bool) $unique['unique']) {
            throw new RuntimeException('The shareholder/candidate unique constraint was not preserved.');
        }

        if ($driver === 'mysql') {
            $foreignKeys = Schema::getForeignKeys('governance_election_nomination_submissions');
            $foreignKey = collect($foreignKeys)->first(
                static fn (array $item): bool => $item['name'] === 'gov_nom_shareholder_fk'
            );
            if ($foreignKey === null) {
                throw new RuntimeException('The named shareholder foreign key was not preserved on MySQL.');
            }
        } else {
            $foreignKeys = DB::select('PRAGMA foreign_key_list(governance_election_nomination_submissions)');
            $hasTenantReference = collect($foreignKeys)->contains(
                static fn (object $item): bool => $item->table === 'shareholders'
                    && $item->from === 'tenant_id'
                    && $item->to === 'tenant_id'
            );
            $hasShareholderReference = collect($foreignKeys)->contains(
                static fn (object $item): bool => $item->table === 'shareholders'
                    && $item->from === 'nominated_by_shareholder_id'
                    && $item->to === 'id'
            );
            $foreignKeysEnabled = (int) (DB::selectOne('PRAGMA foreign_keys')->foreign_keys ?? 0) === 1;

            if (!$hasTenantReference || !$hasShareholderReference || !$foreignKeysEnabled) {
                throw new RuntimeException('The composite shareholder foreign key or SQLite FK enforcement was not preserved.');
            }
        }
    };

    $assertConstraintsRejectInvalidRows = static function (): void {
        try {
            DB::table('governance_election_nomination_submissions')->insert([
                'tenant_id' => 7,
                'election_id' => 8,
                'candidate_id' => 9,
                'nominated_by_shareholder_id' => 999,
            ]);
            throw new RuntimeException('The shareholder foreign key accepted an unknown shareholder.');
        } catch (QueryException) {
            // Expected: the shareholder FK must reject an unknown parent.
        }

        try {
            DB::table('governance_election_nomination_submissions')->insert([
                'tenant_id' => 7,
                'election_id' => 8,
                'candidate_id' => 9,
                'nominated_by_shareholder_id' => 100,
            ]);
            throw new RuntimeException('The shareholder/candidate unique constraint accepted a duplicate.');
        } catch (QueryException) {
            // Expected: the unique constraint must reject a duplicate nomination.
        }
    };

    DB::table('shareholders')->insert(['id' => 100, 'tenant_id' => 7]);
    $migration->up();
    $assertSchema(true);

    DB::table('governance_election_nomination_submissions')->insert([
        'tenant_id' => 7,
        'election_id' => 8,
        'candidate_id' => 9,
        'nominated_by_shareholder_id' => 100,
    ]);

    $nullNominatorRowId = DB::table('governance_election_nomination_submissions')->insertGetId([
        'tenant_id' => 7,
        'election_id' => 8,
        'candidate_id' => 10,
        'nominated_by_shareholder_id' => null,
    ]);

    $rollbackBlockedByNull = false;
    try {
        $migration->down();
    } catch (RuntimeException $exception) {
        $rollbackBlockedByNull = str_contains($exception->getMessage(), 'authorized-user nominations exist');
    }

    if (!$rollbackBlockedByNull) {
        throw new RuntimeException('Rollback did not protect authorized-user nominations with a NULL shareholder reference.');
    }

    DB::table('governance_election_nomination_submissions')->where('id', $nullNominatorRowId)->delete();

    $migration->down();
    $assertSchema(false);
    $assertConstraintsRejectInvalidRows();

    $migration->up();
    $assertSchema(true);
    $assertConstraintsRejectInvalidRows();

    fwrite(STDOUT, "PASS driver={$driver}: up/down/up nullability, shareholder FK and unique constraint preserved and enforced.\n");
} finally {
    DB::disconnect('nomination_probe');
    DB::purge('nomination_probe');
    config(['database.default' => $originalDefault]);

    if ($driver === 'mysql' && $probeDatabase !== null && $adminConnection !== null) {
        $adminConnection->statement("DROP DATABASE IF EXISTS `{$probeDatabase}`");
    }
}
