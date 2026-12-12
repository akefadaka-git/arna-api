<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_monitoring_configurations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('monitor_key', 80);
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('interval_seconds')->default(300);
            $table->unsignedSmallInteger('timeout_seconds')->default(5);
            $table->unsignedInteger('stale_after_seconds')->default(900);
            $table->json('thresholds')->nullable();
            $table->unsignedInteger('config_version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('next_check_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'monitor_key'], 'tenant_monitor_config_unique');
            $table->index(['enabled', 'next_check_at'], 'tenant_monitor_due_idx');
        });

        Schema::create('monitoring_checks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('configuration_id')->constrained('tenant_monitoring_configurations')->cascadeOnDelete();
            $table->string('monitor_key', 80);
            $table->string('status', 16);
            $table->timestamp('checked_at');
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('summary_code', 100);
            $table->json('details')->nullable();
            $table->unsignedInteger('config_version');
            $table->uuid('correlation_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'monitor_key', 'checked_at'], 'monitoring_checks_history_idx');
            $table->index(['tenant_id', 'status', 'checked_at'], 'monitoring_checks_status_idx');
        });

        Schema::create('monitoring_alerts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('fingerprint', 160);
            $table->string('monitor_key', 80);
            $table->string('status', 20)->default('open');
            $table->string('severity', 16);
            $table->string('title_code', 100);
            $table->text('summary')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'fingerprint'], 'monitoring_alert_fingerprint_unique');
            $table->index(['tenant_id', 'status', 'severity', 'opened_at'], 'monitoring_alerts_filter_idx');
        });

        Schema::create('monitoring_alert_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('alert_id');
            $table->foreign('alert_id')->references('id')->on('monitoring_alerts')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('sequence_number');
            $table->string('event_type', 32);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->string('reason', 500)->nullable();
            $table->timestamp('occurred_at');
            $table->unique(['alert_id', 'sequence_number'], 'monitoring_alert_event_sequence_unique');
            $table->index(['tenant_id', 'alert_id', 'occurred_at'], 'monitoring_alert_events_idx');
        });

        Schema::create('notification_delivery_policies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('category', 64);
            $table->string('channel', 24);
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('cooldown_seconds')->default(300);
            $table->unsignedSmallInteger('max_attempts')->default(5);
            $table->timestamps();
            $table->unique(['tenant_id', 'category', 'channel'], 'notification_delivery_policy_unique');
        });

        Schema::create('notification_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('notification_id');
            $table->foreign('notification_id')->references('id')->on('platform_notifications')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('channel', 24);
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->string('last_error_code', 100)->nullable();
            $table->timestamps();
            $table->unique(['notification_id', 'channel'], 'notification_delivery_dedupe_unique');
            $table->index(['tenant_id', 'status', 'next_attempt_at'], 'notification_delivery_due_idx');
        });

        Schema::create('notification_delivery_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('delivery_id');
            $table->foreign('delivery_id')->references('id')->on('notification_deliveries')->cascadeOnDelete();
            $table->unsignedSmallInteger('attempt_number');
            $table->string('outcome', 20);
            $table->string('error_code', 100)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('attempted_at');
            $table->unique(['delivery_id', 'attempt_number'], 'notification_delivery_attempt_unique');
            $table->index(['tenant_id', 'delivery_id', 'attempted_at'], 'notification_delivery_attempts_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_delivery_attempts');
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('notification_delivery_policies');
        Schema::dropIfExists('monitoring_alert_events');
        Schema::dropIfExists('monitoring_alerts');
        Schema::dropIfExists('monitoring_checks');
        Schema::dropIfExists('tenant_monitoring_configurations');
    }
};
