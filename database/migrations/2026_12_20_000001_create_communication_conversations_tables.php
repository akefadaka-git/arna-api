<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('communication_conversations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('created_by')->index();
            $table->string('kind', 12)->default('group');
            $table->string('title', 180)->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamps();
            $table->index(['tenant_id', 'last_message_at'], 'comm_conversation_tenant_recent_idx');
        });

        Schema::create('communication_conversation_participants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('added_by');
            $table->timestamp('last_read_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->timestamps();
            $table->unique(['conversation_id', 'user_id'], 'comm_conversation_participant_unique');
            $table->index(['tenant_id', 'user_id', 'left_at'], 'comm_conversation_user_active_idx');
        });

        Schema::create('communication_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id')->index();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('sender_id')->index();
            $table->text('body');
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'created_at'], 'comm_message_conversation_recent_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('communication_messages');
        Schema::dropIfExists('communication_conversation_participants');
        Schema::dropIfExists('communication_conversations');
    }
};
