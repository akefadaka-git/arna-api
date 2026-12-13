<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * Refresh the schema for each test without rolling back irreversible history
 * migrations. Each test still runs against a real committed database, so
 * DB::afterCommit() behavior remains observable.
 */
trait DatabaseMigrationsWithoutRollback
{
    use DatabaseMigrations {
        runDatabaseMigrations as private runDatabaseMigrationsWithRollback;
    }

    public function runDatabaseMigrations(): void
    {
        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->afterRefreshingDatabase();
        RefreshDatabaseState::$migrated = false;
    }
}
