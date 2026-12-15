<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * Rebuild the schema for every test that must observe real committed writes.
 *
 * These suites exercise DB::afterCommit() behavior and intentionally do not
 * wrap each test in a rollback transaction. Because committed fixtures remain
 * after a test, reset Laravel's shared RefreshDatabase migration flag when the
 * application is destroyed. The next RefreshDatabase test will then rebuild
 * the schema instead of inheriting committed fixtures or stale AUTO_INCREMENT
 * state from this suite.
 */
trait DatabaseMigrationsWithoutRollback
{
    use DatabaseMigrations {
        runDatabaseMigrations as private runDatabaseMigrationsWithRollback;
    }

    public function runDatabaseMigrations(): void
    {
        RefreshDatabaseState::$migrated = false;

        $this->artisan('migrate:fresh');
        $this->app[Kernel::class]->setArtisan(null);

        $this->beforeApplicationDestroyed(static function (): void {
            RefreshDatabaseState::$migrated = false;
        });
    }
}
