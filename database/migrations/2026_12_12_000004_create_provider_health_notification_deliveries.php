<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('platform_integration_health_notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('alert_id')->constrained('platform_integration_health_alerts', 'id', 'pihnd_alert_fk')->cascadeOnDelete();
            $table->string('channel', 24)->default('email');
            $table->char('recipient_hash', 64);
            $table->string('recipient_address', 254);
            $table->timestamp('cooldown_window');
            $table->string('status', 24)->default('queued');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();
            $table->unique(['alert_id', 'channel', 'recipient_hash', 'cooldown_window'], 'pihnd_dedupe_uq');
            $table->index(['status', 'available_at'], 'pihnd_pending_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_integration_health_notification_deliveries');
    }
};
