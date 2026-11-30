<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\DatabaseMigrations;

/**
 * Run a fresh migration before each test without invoking migration down().
 *
 * These suites require real commits for DB::afterCommit() assertions. A fresh
 * in-memory schema per test provides isolation while avoiding rollback paths
 * that SQLite cannot execute for named foreign-key constraints.
 */
trait FreshDatabaseMigrations
{
    use DatabaseMigrations {
        runDatabaseMigrations as protected runDatabaseMigrationsWithRollback;
    }

    public function runDatabaseMigrations(): void
    {
        $this->artisan('migrate:fresh', $this->migrateFreshUsing());
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
    }
}
