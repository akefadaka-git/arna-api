<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_integration_webhooks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained('tenant_integration_connections')->cascadeOnDelete();
            $table->string('webhook_key', 120);
            $table->string('event_type', 160)->index();
            $table->string('endpoint_path', 255);
            $table->string('signing_secret_reference', 255)->nullable();
            $table->string('signature_algorithm', 24)->default('hmac-sha256');
            $table->string('lifecycle_state', 24)->default('draft')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'webhook_key'], 'tiw_tenant_webhook_key_unique');
            $table->index(['tenant_id', 'connection_id', 'lifecycle_state'], 'tiw_tenant_connection_state_idx');
        });

        Schema::create('tenant_integration_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained('tenant_integration_connections')->cascadeOnDelete();
            $table->foreignId('webhook_id')->nullable()->constrained('tenant_integration_webhooks')->nullOnDelete();
            $table->string('delivery_key', 160);
            $table->string('event_type', 160)->index();
            $table->string('direction', 12)->default('outbound');
            $table->string('status', 24)->default('pending')->index();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(5);
            $table->char('payload_sha256', 64);
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->string('last_error_code', 80)->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'delivery_key'], 'tid_tenant_delivery_key_unique');
            $table->index(['tenant_id', 'status', 'created_at'], 'tid_tenant_status_created_idx');
            $table->index(['tenant_id', 'connection_id', 'created_at'], 'tid_tenant_connection_created_idx');
        });

        Schema::create('tenant_integration_delivery_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_id')->constrained('tenant_integration_deliveries')->cascadeOnDelete();
            $table->unsignedSmallInteger('attempt_number');
            $table->string('outcome', 24)->index();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->char('evidence_sha256', 64)->nullable();
            $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('attempted_at')->index();
            $table->timestamps();
            $table->unique(['delivery_id', 'attempt_number'], 'tid_attempt_number_unique');
        });

        Schema::create('tenant_integration_delivery_retries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_id')->constrained('tenant_integration_deliveries')->cascadeOnDelete();
            $table->string('idempotency_key', 100);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('state', 24)->default('queued');
            $table->timestamp('requested_at');
            $table->timestamps();
            $table->unique(['delivery_id', 'idempotency_key'], 'tid_retry_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_integration_delivery_retries');
        Schema::dropIfExists('tenant_integration_delivery_attempts');
        Schema::dropIfExists('tenant_integration_deliveries');
        Schema::dropIfExists('tenant_integration_webhooks');
    }
};
