<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('authorization_matrix_change_sets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('version');
            $table->foreignId('role_id')->constrained('roles')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('proposed_by')->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->cascadeOnUpdate()->restrictOnDelete();
            $table->string('status', 24)->default('pending_approval');
            $table->string('reason', 1000);
            $table->json('before_permission_ids');
            $table->json('proposed_permission_ids');
            $table->json('scope_snapshot');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['role_id', 'version']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('authorization_matrix_change_sets');
    }
};
