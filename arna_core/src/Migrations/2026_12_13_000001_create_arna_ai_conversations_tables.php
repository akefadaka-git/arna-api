<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('arna_ai_conversations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('agent_key', 80);
            $table->string('title', 160)->nullable();
            $table->enum('status', ['active', 'archived'])->default('active');
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'arna_ai_conversations_tenant_id_unique');
            $table->index(['tenant_id', 'user_id', 'status', 'updated_at'], 'arna_ai_conversations_owner_status_idx');
        });

        Schema::create('arna_ai_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->uuid('conversation_id');
            $table->foreignId('user_id')->constrained('users')->cascadeOnUpdate()->cascadeOnDelete();
            $table->enum('role', ['user']);
            $table->text('content');
            $table->enum('status', ['stored'])->default('stored');
            $table->uuid('client_idempotency_key')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->foreign(['tenant_id', 'conversation_id'], 'arna_ai_messages_tenant_conversation_fk')
                ->references(['tenant_id', 'id'])->on('arna_ai_conversations')
                ->cascadeOnUpdate()->cascadeOnDelete();
            $table->unique(['tenant_id', 'user_id', 'client_idempotency_key'], 'arna_ai_messages_idempotency_unique');
            $table->index(['tenant_id', 'conversation_id', 'created_at'], 'arna_ai_messages_conversation_created_idx');
        });

        // Register the capability permission without granting it to any role or user.
        DB::table('permissions')->insertOrIgnore([
            'name_en' => 'Use ARNA AI conversations',
            'name_am' => 'የARNA AI ውይይቶችን መጠቀም',
            'slug' => 'ai.conversation.use',
            'description_en' => 'Create and manage personal AI conversation records.',
            'description_am' => 'የግል AI ውይይቶችን መፍጠርና ማስተዳደር።',
            'category' => 'ai',
            'scope' => 'tenant',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Keep the RBAC catalogue entry on rollback: it may predate this migration
        // or already be referenced by governance-managed role assignments.
        Schema::dropIfExists('arna_ai_messages');
        Schema::dropIfExists('arna_ai_conversations');
    }
};
