<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('governance_meetings', function (Blueprint $table): void {
            $table->dateTime('actual_started_at')->nullable()->after('ends_at');
            $table->dateTime('actual_ended_at')->nullable()->after('actual_started_at');
            $table->dateTime('adjourned_at')->nullable()->after('actual_ended_at');
            $table->dateTime('cancelled_at')->nullable()->after('adjourned_at');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')
                ->constrained('users')->restrictOnDelete();
            $table->text('cancellation_reason')->nullable()->after('cancelled_by');
            $table->unsignedInteger('version')->default(0)->after('cancellation_reason');
        });
    }

    public function down(): void
    {
        Schema::table('governance_meetings', function (Blueprint $table): void {
            $table->dropForeign(['cancelled_by']);
            $table->dropColumn([
                'actual_started_at',
                'actual_ended_at',
                'adjourned_at',
                'cancelled_at',
                'cancelled_by',
                'cancellation_reason',
                'version',
            ]);
        });
    }
};
