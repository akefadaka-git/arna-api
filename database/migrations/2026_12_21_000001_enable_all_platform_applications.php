<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

/**
 * Enable every registered ARNA platform application.
 *
 * Application availability is controlled by is_active and the user's
 * app.<slug>.access permission. Frontend readiness must never suppress a
 * registered application from the platform catalogue or launcher.
 *
 * This migration is intentionally additive and idempotent for existing rows.
 * It restores soft-deleted application catalogue rows because the platform
 * owner policy requires every registered platform application to remain enabled.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_applications')) {
            throw new RuntimeException('platform_applications must exist before enabling the application catalogue.');
        }

        DB::table('platform_applications')->update([
            'is_active' => true,
            'is_frontend_ready' => true,
            'deleted_at' => null,
            'updated_at' => now(),
        ]);

        Schema::table('platform_applications', function (Blueprint $table): void {
            $table->boolean('is_frontend_ready')->default(true)->change();
        });
    }

    public function down(): void
    {
        // Deliberately retain enabled state and the true default. Disabling
        // platform applications is no longer an allowed rollback behavior.
    }
};
