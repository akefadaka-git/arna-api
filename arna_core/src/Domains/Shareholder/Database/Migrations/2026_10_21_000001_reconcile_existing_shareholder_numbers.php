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
        // Reconciliation history is permanent outside tests. Test databases are
        // disposable and migrate:fresh resets their data before the next case.
        if (app()->environment('testing')) {
            return;
        }

        throw new RuntimeException('Shareholder numbering and legacy aliases are permanent identity history.');
    }
};
