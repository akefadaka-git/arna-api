<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * Fresh schema per test without running migration down() methods.
 *
 * These suites need real commits for DB::afterCommit() assertions. Running
 * migrate:fresh before each test keeps isolation while avoiding SQLite's
 * unsupported named-foreign-key rollback path.
 */
trait FreshDatabaseMigrations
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
        // Reset it so the next transactional test cannot reuse committed fixtures.
        RefreshDatabaseState::$migrated = false;
    }
}
