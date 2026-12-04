<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('share_subscription_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('share_subscription_id');
            $table->unsignedInteger('sequence');
            $table->string('event_type', 32);
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('reason', 500)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at');
            $table->foreign(['tenant_id', 'share_subscription_id'], 'share_subscription_events_tenant_subscription_fk')
                ->references(['tenant_id', 'id'])
                ->on('share_subscriptions')
                ->restrictOnDelete();
            $table->unique(['share_subscription_id', 'sequence'], 'share_subscription_events_sequence_unique');
            $table->index(['tenant_id', 'share_subscription_id', 'sequence'], 'share_subscription_events_tenant_sequence_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('share_subscription_events');
    }
};
