<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('domain_event_outbox', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->uuid('claim_token')->nullable()->unique();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $table->string('aggregate_type',120);
            $table->string('aggregate_id',100);
            $table->string('event_type',160);
            $table->unsignedSmallInteger('schema_version');
            $table->json('payload');
            $table->timestamp('occurred_at');
            $table->timestamp('available_at');
            $table->string('status',20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('locked_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->index(['status','available_at'],'domain_event_outbox_dispatch_idx');
            $table->index(['status','locked_at'],'domain_event_outbox_lease_idx');
            $table->index(['tenant_id','aggregate_type','aggregate_id'],'domain_event_outbox_aggregate_idx');
            $table->index(['event_type','occurred_at'],'domain_event_outbox_type_time_idx');
        });

        Schema::create('api_idempotency_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('operation',120);
            $table->string('idempotency_key',96);
            $table->char('request_hash',64);
            $table->string('state',16)->default('processing');
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_body')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id','actor_user_id','operation','idempotency_key'],'api_idempotency_scope_key_unique');
            $table->index(['state','expires_at'],'api_idempotency_expiry_idx');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('api_idempotency_records');
        Schema::dropIfExists('domain_event_outbox');
    }
};
