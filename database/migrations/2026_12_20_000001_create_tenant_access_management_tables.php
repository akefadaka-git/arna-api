<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('slug', 100);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'slug']);
            $table->unique(['tenant_id', 'id'], 'tenant_groups_tenant_id_id_unique');
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('tenant_group_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('group_id')->constrained('tenant_groups')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('status', 16)->default('active');
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->foreign(['tenant_id', 'group_id'], 'tenant_group_memberships_tenant_group_fk')->references(['tenant_id', 'id'])->on('tenant_groups')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'], 'tenant_group_memberships_tenant_user_fk')->references(['tenant_id', 'user_id'])->on('tenant_memberships')->cascadeOnUpdate()->cascadeOnDelete();
            $table->unique(['tenant_id', 'group_id', 'user_id']);
            $table->index(['tenant_id', 'user_id', 'status']);
            $table->index(['tenant_id', 'group_id', 'status']);
        });

        Schema::create('tenant_group_role_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('group_id')->constrained('tenant_groups')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('status', 16)->default('active');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->foreign(['tenant_id', 'group_id'], 'tenant_group_roles_tenant_group_fk')->references(['tenant_id', 'id'])->on('tenant_groups')->cascadeOnUpdate()->cascadeOnDelete();
            $table->unique(['tenant_id', 'group_id', 'role_id']);
            $table->index(['tenant_id', 'status', 'starts_at', 'ends_at'], 'tenant_group_role_effective_idx');
        });

        Schema::create('tenant_user_role_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('status', 16)->default('active');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->foreign(['tenant_id', 'user_id'], 'tenant_user_roles_tenant_membership_fk')->references(['tenant_id', 'user_id'])->on('tenant_memberships')->cascadeOnUpdate()->cascadeOnDelete();
            $table->unique(['tenant_id', 'user_id', 'role_id']);
            $table->index(['tenant_id', 'status', 'starts_at', 'ends_at'], 'tenant_user_role_effective_idx');
        });

        Schema::create('scoped_permission_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('subject_type', 16);
            $table->unsignedBigInteger('subject_id');
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('scope_type', 24)->default('tenant');
            $table->string('status', 16)->default('active');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'subject_type', 'subject_id', 'permission_id'], 'scoped_permission_subject_unique');
            $table->index(['tenant_id', 'subject_type', 'subject_id', 'status'], 'scoped_permission_subject_status_idx');
            $table->index(['tenant_id', 'permission_id', 'status'], 'scoped_permission_tenant_status_idx');
        });

        Schema::create('tenant_policy_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('assignment_type', 16);
            $table->unsignedBigInteger('target_id');
            $table->foreignId('role_id')->nullable()->constrained('roles')->cascadeOnUpdate()->cascadeOnDelete();
            $table->foreignId('permission_id')->nullable()->constrained('permissions')->cascadeOnUpdate()->cascadeOnDelete();
            $table->string('status', 16)->default('active');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'assignment_type', 'target_id'], 'tenant_policy_assignment_unique');
            $table->index(['tenant_id', 'status', 'starts_at', 'ends_at'], 'tenant_policy_effective_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_policy_assignments');
        Schema::dropIfExists('scoped_permission_assignments');
        Schema::dropIfExists('tenant_user_role_assignments');
        Schema::dropIfExists('tenant_group_role_assignments');
        Schema::dropIfExists('tenant_group_memberships');
        Schema::dropIfExists('tenant_groups');
    }
};
