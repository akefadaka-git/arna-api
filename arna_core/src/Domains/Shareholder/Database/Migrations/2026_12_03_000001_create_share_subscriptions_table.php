<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('share_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('shareholder_id');
            $table->foreignId('share_class_id')->constrained('share_classes')->restrictOnDelete();
            $table->uuid('public_id')->unique();
            $table->string('idempotency_key', 128)->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->unsignedInteger('requested_quantity');
            $table->decimal('nominal_value', 20, 4);
            $table->char('currency', 3);
            $table->decimal('capital_amount', 20, 4);
            $table->decimal('service_fee_rate', 7, 4);
            $table->decimal('service_fee_amount', 20, 4);
            $table->decimal('registration_fee_amount', 20, 4);
            $table->decimal('total_amount', 20, 4);
            $table->string('pricing_policy_version', 32);
            $table->json('pricing_snapshot');
            $table->string('status', 16)->default('draft');
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('review_reason', 500)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'share_subscriptions_tenant_id_id_unique');
            $table->unique(['tenant_id', 'idempotency_key'], 'share_subscriptions_idempotency_unique');
            $table->index(['tenant_id', 'status', 'created_at'], 'share_subscriptions_tenant_status_index');
            $table->index(['tenant_id', 'shareholder_id'], 'share_subscriptions_holder_index');
            $table->foreign(['tenant_id', 'shareholder_id'], 'share_subscriptions_tenant_shareholder_fk')
                ->references(['tenant_id', 'id'])
                ->on('shareholders')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('share_subscriptions');
    }
};
