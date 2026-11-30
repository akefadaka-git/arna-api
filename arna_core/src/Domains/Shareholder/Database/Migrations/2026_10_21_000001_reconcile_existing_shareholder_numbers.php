<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareholderNumberReconciler;

return new class extends Migration
{
    public function up(): void
    {
        app(ShareholderNumberReconciler::class)->reconcile();
    }

    public function down(): void
    {
        // Production numbering history is permanent. In disposable tests,
        // remove only the reconciliation rows created in the test database so
        // DatabaseMigrations can tear down the earlier shareholder schema.
        if (app()->environment('testing')) {
            foreach ([
                'shareholder_legacy_aliases',
                'shareholder_number_reservations',
                'shareholder_number_sequences',
            ] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }

            if (Schema::hasTable('shareholders') && Schema::hasColumn('shareholders', 'shareholder_number')) {
                DB::table('shareholders')->update(['shareholder_number' => null]);
            }

            return;
        }

        throw new RuntimeException('Shareholder numbering and legacy aliases are permanent identity history.');
    }
};
