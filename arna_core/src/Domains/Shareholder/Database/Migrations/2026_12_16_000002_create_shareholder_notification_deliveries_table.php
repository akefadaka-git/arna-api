<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shareholder_notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('shareholder_id')->constrained('shareholders')->restrictOnDelete();
            $table->foreignId('recipient_user_id')->constrained('users')->restrictOnDelete();
            $table->string('event_key', 120);
            $table->string('audience', 40);
            $table->string('dedupe_key', 120);
            $table->json('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'recipient_user_id', 'dedupe_key'],
                'shnotify_tenant_recipient_dedupe_unique'
            );
            $table->index(['status', 'created_at'], 'shnotify_status_created_idx');
            $table->index(['tenant_id', 'shareholder_id'], 'shnotify_tenant_shareholder_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shareholder_notification_deliveries');
    }
};
