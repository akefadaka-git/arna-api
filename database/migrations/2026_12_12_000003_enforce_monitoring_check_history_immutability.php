<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL is the production engine. SQLite regression remains portable;
        // append-only writes are additionally enforced by service boundaries.
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER monitoring_checks_reject_update
            BEFORE UPDATE ON monitoring_checks
            FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'monitoring_checks is append-only'
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER monitoring_checks_reject_delete
            BEFORE DELETE ON monitoring_checks
            FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'monitoring_checks is append-only'
        SQL);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS monitoring_checks_reject_delete');
        DB::unprepared('DROP TRIGGER IF EXISTS monitoring_checks_reject_update');
    }
};
