<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * Rebuild the schema for each loan service test without rolling back
 * intentionally irreversible identity-history migrations.
 *
 * These tests require real commits for after-commit event assertions. Since
 * migrate:fresh leaves committed fixtures behind, clear Laravel's shared
 * RefreshDatabase migration flag after each application teardown so the next
 * transaction-based test starts from a genuinely fresh schema.
 */
trait LoanDatabaseMigrations
{
    use DatabaseMigrations {
        runDatabaseMigrations as protected runDatabaseMigrationsWithRollback;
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
