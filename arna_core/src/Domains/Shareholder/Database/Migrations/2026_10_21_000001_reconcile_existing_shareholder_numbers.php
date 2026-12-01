<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareholderNumberReconciler;

return new class extends Migration
{
    public function up(): void
    {
        app(ShareholderNumberReconciler::class)->reconcile();
    }

    public function down(): void
    {
        // Shareholder identity history is irreversible in persistent databases.
        // The full test suite uses disposable SQLite :memory: and discards it.
        if (
            app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
        ) {
            return;
        }

        throw new RuntimeException('Shareholder numbering and legacy aliases are permanent identity history.');
    }
};
