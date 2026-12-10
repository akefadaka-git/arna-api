<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_folders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name', 160);
            $table->boolean('acl_enabled')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'file_folders_tenant_id_unique');
            $table->index(['tenant_id', 'parent_id']);
            $table->unique(['tenant_id', 'parent_id', 'name'], 'file_folders_tenant_parent_name_unique');
            $table->foreign(['tenant_id', 'parent_id'], 'file_folders_tenant_parent_fk')
                ->references(['tenant_id', 'id'])->on('file_folders')->restrictOnDelete();
        });

        Schema::create('file_folder_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('folder_id');
            $table->foreign(['tenant_id', 'folder_id'], 'file_folder_permissions_tenant_folder_fk')
                ->references(['tenant_id', 'id'])->on('file_folders')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('permission_slug', 64);
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['folder_id', 'user_id', 'permission_slug'], 'file_folder_user_permission_unique');
            $table->index(['tenant_id', 'folder_id'], 'file_folder_permissions_tenant_folder_index');
            $table->index(['tenant_id', 'user_id', 'permission_slug']);
        });

        Schema::table('files', function (Blueprint $table): void {
            // Composite keys prevent a file from pointing at another tenant's folder.
            // The core files migration already defines the tenant/id unique key used below.
            $table->unsignedBigInteger('folder_id')->nullable()->after('tenant_id');
            $table->index(['tenant_id', 'folder_id']);
            $table->foreign(['tenant_id', 'folder_id'], 'files_tenant_folder_fk')
                ->references(['tenant_id', 'id'])->on('file_folders')->restrictOnDelete();
        });

        Schema::create('file_tags', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('color', 24)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'file_tags_tenant_id_unique');
            $table->unique(['tenant_id', 'name']);
        });

        Schema::create('file_file_tag', function (Blueprint $table): void {
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('file_id');
            $table->unsignedBigInteger('tag_id');
            $table->foreign(['tenant_id', 'file_id'], 'file_file_tag_tenant_file_fk')
                ->references(['tenant_id', 'id'])->on('files')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'tag_id'], 'file_file_tag_tenant_tag_fk')
                ->references(['tenant_id', 'id'])->on('file_tags')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->primary(['file_id', 'tag_id']);
            $table->index(['tenant_id', 'file_id'], 'file_file_tag_tenant_file_index');
            $table->index(['tenant_id', 'tag_id']);
        });

        Schema::create('file_favorites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('file_id');
            $table->foreign(['tenant_id', 'file_id'], 'file_favorites_tenant_file_fk')
                ->references(['tenant_id', 'id'])->on('files')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'user_id', 'file_id']);
            $table->index(['tenant_id', 'file_id'], 'file_favorites_tenant_file_index');
            $table->index(['tenant_id', 'user_id']);
        });

        Schema::create('file_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('file_id');
            $table->foreign(['tenant_id', 'file_id'], 'file_shares_tenant_file_fk')
                ->references(['tenant_id', 'id'])->on('files')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('scope', 16)->default('view');
            $table->timestamp('expires_at');
            $table->string('password_hash')->nullable();
            $table->unsignedInteger('max_accesses')->nullable();
            $table->unsignedInteger('access_count')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'file_shares_tenant_id_unique');
            $table->index(['tenant_id', 'file_id', 'revoked_at']);
            $table->index('expires_at');
        });

        Schema::create('file_share_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            // Nullable audit references intentionally retain events after resource deletion.
            // Their tenant consistency is maintained by the controller's tenant-scoped writes.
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
            $table->dropForeign('files_tenant_folder_fk');
            $table->dropIndex(['tenant_id', 'folder_id']);
            $table->dropColumn('folder_id');
        });
        Schema::dropIfExists('file_folders');
    }
};
