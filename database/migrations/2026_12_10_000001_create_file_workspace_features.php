<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_folders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('file_folders')->restrictOnDelete();
            $table->string('name', 160);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'parent_id']);
            $table->unique(['tenant_id', 'parent_id', 'name'], 'file_folders_tenant_parent_name_unique');
        });

        Schema::create('file_folder_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('folder_id')->constrained('file_folders')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('permission_slug', 64);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['folder_id', 'user_id', 'permission_slug'], 'file_folder_user_permission_unique');
            $table->index(['tenant_id', 'user_id', 'permission_slug']);
        });

        Schema::table('files', function (Blueprint $table): void {
            $table->foreignId('folder_id')->nullable()->after('tenant_id')
                ->constrained('file_folders')->nullOnDelete();
            $table->index(['tenant_id', 'folder_id']);
        });

        Schema::create('file_tags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('color', 24)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('file_file_tag', function (Blueprint $table): void {
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('file_id')->constrained('files')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('file_tags')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->primary(['file_id', 'tag_id']);
            $table->index(['tenant_id', 'tag_id']);
        });

        Schema::create('file_favorites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('file_id')->constrained('files')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'user_id', 'file_id']);
            $table->index(['tenant_id', 'user_id']);
        });

        Schema::create('file_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('file_id')->constrained('files')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('scope', 16)->default('view');
            $table->timestamp('expires_at');
            $table->string('password_hash')->nullable();
            $table->unsignedInteger('max_accesses')->nullable();
            $table->unsignedInteger('access_count')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'file_id', 'revoked_at']);
            $table->index('expires_at');
        });

        Schema::create('file_share_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('share_id')->nullable()->constrained('file_shares')->nullOnDelete();
            $table->foreignId('file_id')->nullable()->constrained('files')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 48);
            $table->string('ip_hash', 64)->nullable();
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'file_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_share_events');
        Schema::dropIfExists('file_folder_permissions');
        Schema::dropIfExists('file_shares');
        Schema::dropIfExists('file_favorites');
        Schema::dropIfExists('file_file_tag');
        Schema::dropIfExists('file_tags');
        Schema::table('files', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'folder_id']);
            $table->dropConstrainedForeignId('folder_id');
        });
        Schema::dropIfExists('file_folders');
    }
};
