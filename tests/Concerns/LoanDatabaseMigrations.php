<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * DatabaseMigrations with safe teardown for intentionally irreversible migrations.
 *
 * Laravel's DatabaseMigrations trait rolls migrations back after each test.
 * That is incompatible with migrations whose down() method deliberately
 * refuses to erase permanent identity history. Rebuild the test schema before
 * each test instead; migrate:fresh drops the schema without invoking migration
 * down() methods, and preserves real transaction commits needed by afterCommit
 * event assertions.
 */
trait LoanDatabaseMigrations
{
    use DatabaseMigrations {
        runDatabaseMigrations as protected runDatabaseMigrationsWithRollback;
    }

    public function runDatabaseMigrations(): void
    {
        $this->artisan('migrate:fresh');
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
        RefreshDatabaseState::$migrated = false;
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);

        // A fresh schema invalidates RefreshDatabase's process-wide migrated flag.
        RefreshDatabaseState::$migrated = false;
    }
}
