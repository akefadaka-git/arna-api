<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('platform_integrations', function (Blueprint $table): void {
            $table->boolean('monitoring_enabled')->default(false);
            $table->unsignedSmallInteger('monitoring_interval_minutes')->default(15);
            $table->timestamp('next_health_check_at')->nullable();
            $table->timestamp('last_health_check_at')->nullable();
            $table->index(['monitoring_enabled', 'next_health_check_at'], 'pi_monitoring_due_idx');
        });
        Schema::create('platform_integration_health_state_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('integration_id')->constrained('platform_integrations', 'id', 'pihsh_integration_fk')->cascadeOnDelete();
            $table->string('from_state', 24)->nullable();
            $table->string('to_state', 24);
            $table->string('source', 24);
            $table->foreignId('health_check_id')->nullable()->constrained('platform_integration_health_checks', 'id', 'pihsh_check_fk')->nullOnDelete();
            $table->timestamp('occurred_at')->index();
            $table->timestamps();
            $table->index(['integration_id', 'occurred_at'], 'pihsh_integration_time_idx');
        });
        Schema::create('platform_integration_health_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('integration_id')->constrained('platform_integrations', 'id', 'pih_alert_integration_fk')->cascadeOnDelete();
            $table->string('alert_key', 160);
            $table->string('state', 24);
            $table->string('severity', 16)->default('warning');
            $table->unsignedInteger('occurrence_count')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['integration_id', 'alert_key'], 'pih_alert_integration_key_uq');
            $table->index(['integration_id', 'resolved_at'], 'pih_alert_open_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_integration_health_alerts');
        Schema::dropIfExists('platform_integration_health_state_history');
        Schema::table('platform_integrations', function (Blueprint $table): void {
            $table->dropIndex('pi_monitoring_due_idx');
            $table->dropColumn(['monitoring_enabled', 'monitoring_interval_minutes', 'next_health_check_at', 'last_health_check_at']);
        });
    }
};
