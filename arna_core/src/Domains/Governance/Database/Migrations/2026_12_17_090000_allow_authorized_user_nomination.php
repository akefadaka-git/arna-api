<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * SQLite requires foreign-key enforcement to be disabled outside a
     * transaction while Laravel rebuilds a table for a column change.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        $this->changeNominatorNullability(true);
    }

    public function down(): void
    {
        if (DB::table('governance_election_nomination_submissions')
            ->whereNull('nominated_by_shareholder_id')
            ->exists()) {
            throw new RuntimeException(
                'Cannot restore the required shareholder nominator while authorized-user nominations exist.'
            );
        }

        $this->changeNominatorNullability(false);
    }

    private function changeNominatorNullability(bool $nullable): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            // MODIFY preserves the existing foreign key and indexes. Using
            // Blueprint::change() here can attempt to drop an index that
            // MySQL is currently using to enforce the shareholder FK.
            DB::statement(
                'ALTER TABLE governance_election_nomination_submissions '
                . 'MODIFY COLUMN nominated_by_shareholder_id BIGINT UNSIGNED '
                . ($nullable ? 'NULL' : 'NOT NULL')
            );

            return;
        }

        if ($driver === 'sqlite') {
            $this->changeSqliteNominatorNullability($nullable);

            return;
        }

        DB::transaction(function () use ($nullable): void {
            Schema::table('governance_election_nomination_submissions', function (Blueprint $table) use ($nullable): void {
                $table->unsignedBigInteger('nominated_by_shareholder_id')
                    ->nullable($nullable)
                    ->change();
            });
        });
    }

    private function changeSqliteNominatorNullability(bool $nullable): void
    {
        $foreignKeysEnabled = (int) (DB::selectOne('PRAGMA foreign_keys')->foreign_keys ?? 0) === 1;

        if ($foreignKeysEnabled) {
            DB::statement('PRAGMA foreign_keys = OFF');
        }

        try {
            DB::transaction(function () use ($nullable): void {
                Schema::table('governance_election_nomination_submissions', function (Blueprint $table) use ($nullable): void {
                    $table->unsignedBigInteger('nominated_by_shareholder_id')
                        ->nullable($nullable)
                        ->change();
                });

                $violations = DB::select('PRAGMA foreign_key_check');
                if ($violations !== []) {
                    throw new RuntimeException(
                        'SQLite nomination migration would violate existing foreign keys: '
                        . json_encode($violations, JSON_THROW_ON_ERROR)
                    );
                }
            });
        } finally {
            if ($foreignKeysEnabled) {
                DB::statement('PRAGMA foreign_keys = ON');
            }
        }
    }
};
