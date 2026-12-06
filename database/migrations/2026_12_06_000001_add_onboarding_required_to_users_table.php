<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'onboarding_required')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->boolean('onboarding_required')
                    ->default(false)
                    ->after('password_changed_at')
                    ->comment('Require first-login profile completion before normal application access');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'onboarding_required')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('onboarding_required');
            });
        }
    }
};
