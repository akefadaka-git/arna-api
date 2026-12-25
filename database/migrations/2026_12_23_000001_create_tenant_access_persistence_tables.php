<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create tenant-scoped access persistence without changing legacy RBAC pivots.
     *
     * The generated active key is deterministic and supported by MySQL 8.
     * Expired active rows are transitioned to status=expired transactionally
     * before a replacement grant is created by the service layer.
     */
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'roles_tenant_id_id_unique');
        });

        Schema::table('permissions', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'permissions_tenant_id_id_unique');
        });

        Schema::create('tenant_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('name', 160);
            $table->string('slug', 120);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('tenant_id', 'tenant_groups_tenant_fk')
                ->references('id')->on('tenants')->restrictOnDelete()->cascadeOnUpdate();
            $table->unique(['tenant_id', 'id'], 'tenant_groups_tenant_id_id_unique');
            $table->unique(['tenant_id', 'slug'], 'tenant_groups_tenant_slug_unique');
            $table->index(['tenant_id', 'is_active'], 'tenant_groups_tenant_active_index');
        });

        Schema::create('tenant_group_memberships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('user_id');
            $table->string('status', 16)->default('active');
            $table->timestamp('assigned_at')->useCurrent();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('joined_at')->nullable()->useCurrent();
            $table->timestamp('valid_from')->useCurrent();
            $table->timestamp('valid_until')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('revocation_reason')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->unsignedTinyInteger('active_assignment_key')->nullable()
                ->storedAs("CASE WHEN status = 'active' THEN 1 ELSE NULL END");
            $table->timestamps();

            $table->foreign(['tenant_id', 'group_id'], 'tenant_group_memberships_group_fk')
                ->references(['tenant_id', 'id'])->on('tenant_groups')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign(['tenant_id', 'user_id'], 'tenant_group_memberships_member_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete()->cascadeOnUpdate();
            $table->unique(
                ['tenant_id', 'group_id', 'user_id', 'active_assignment_key'],
                'tenant_group_memberships_active_unique'
            );
            $table->index(['tenant_id', 'user_id', 'status'], 'tenant_group_memberships_user_status_index');
        });

        Schema::create('tenant_user_role_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $this->assignmentLifecycle($table);

            $table->foreign(['tenant_id', 'user_id'], 'tenant_user_roles_member_fk')
                ->references(['tenant_id', 'user_id'])->on('tenant_memberships')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign(['tenant_id', 'role_id'], 'tenant_user_roles_role_fk')
                ->references(['tenant_id', 'id'])->on('roles')->restrictOnDelete()->restrictOnUpdate();
            $table->unique(
                ['tenant_id', 'user_id', 'role_id', 'active_assignment_key'],
                'tenant_user_roles_active_unique'
            );
            $table->index(['tenant_id', 'user_id', 'status'], 'tenant_user_roles_user_status_index');
        });

        Schema::create('tenant_group_role_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('role_id');
            $this->assignmentLifecycle($table);

            $table->foreign(['tenant_id', 'group_id'], 'tenant_group_roles_group_fk')
                ->references(['tenant_id', 'id'])->on('tenant_groups')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign(['tenant_id', 'role_id'], 'tenant_group_roles_role_fk')
                ->references(['tenant_id', 'id'])->on('roles')->restrictOnDelete()->cascadeOnUpdate();
            $table->unique(
                ['tenant_id', 'group_id', 'role_id', 'active_assignment_key'],
                'tenant_group_roles_active_unique'
            );
            $table->index(['tenant_id', 'group_id', 'status'], 'tenant_group_roles_group_status_index');
        });

        Schema::create('scoped_permission_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->enum('subject_type', ['user', 'group']);
            $table->unsignedBigInteger('subject_id');
            $table->unsignedBigInteger('permission_id');
            $table->string('scope_type', 16)->default('tenant');
            $this->assignmentLifecycle($table);

            $table->foreign('tenant_id', 'scoped_permissions_tenant_fk')
                ->references('id')->on('tenants')->restrictOnDelete()->cascadeOnUpdate();
            // Permission catalogue rows may be shared (tenant_id NULL). The
            // assignment's tenant_id remains the authorization scope; the
            // resolver enforces permission ownership (same tenant or shared).
            $table->foreign('permission_id', 'scoped_permissions_permission_fk')
                ->references('id')->on('permissions')->restrictOnDelete()->restrictOnUpdate();
            $table->unique(
                ['tenant_id', 'subject_type', 'subject_id', 'permission_id', 'scope_type', 'active_assignment_key'],
                'scoped_permissions_active_unique'
            );
            $table->index(
                ['tenant_id', 'subject_type', 'subject_id', 'status'],
                'scoped_permissions_subject_status_index'
            );
        });

        Schema::create('tenant_policy_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->enum('assignment_type', ['role', 'permission']);
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('permission_id')->nullable();
            $this->assignmentLifecycle($table);
            $table->unsignedBigInteger('active_target_id')->storedAs("CASE WHEN assignment_type = 'role' THEN role_id ELSE permission_id END");

            $table->foreign('tenant_id', 'tenant_policy_tenant_fk')
                ->references('id')->on('tenants')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign(['tenant_id', 'role_id'], 'tenant_policy_role_fk')
                ->references(['tenant_id', 'id'])->on('roles')->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'permission_id'], 'tenant_policy_permission_fk')
                ->references(['tenant_id', 'id'])->on('permissions')->restrictOnDelete()->restrictOnUpdate();
            $table->unique(
                ['tenant_id', 'assignment_type', 'active_target_id', 'active_assignment_key'],
                'tenant_policy_active_unique'
            );
            $table->index(['tenant_id', 'assignment_type', 'status'], 'tenant_policy_type_status_index');
        });

        // MySQL 8.0.16+ enforces CHECK constraints. SQLite's test driver
        // cannot add CHECK constraints after table creation; equivalent
        // validation is covered by service tests there. MySQL 8.0.32 CI
        // exercises the database-enforced constraints.
        if (DB::getDriverName() === 'mysql') {
            foreach ([
                'tenant_group_memberships',
                'tenant_user_role_assignments',
                'tenant_group_role_assignments',
                'scoped_permission_assignments',
                'tenant_policy_assignments',
            ] as $table) {
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_status_check CHECK (status IN ('active', 'revoked', 'expired'))");
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_validity_check CHECK (valid_until IS NULL OR valid_until > valid_from)");
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_revocation_check CHECK ((status = 'revoked' AND revoked_at IS NOT NULL AND revocation_reason IS NOT NULL) OR (status <> 'revoked' AND revoked_at IS NULL AND revocation_reason IS NULL))");
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_expiry_check CHECK ((status = 'expired' AND expired_at IS NOT NULL) OR (status <> 'expired' AND expired_at IS NULL))");
            }

            DB::statement("ALTER TABLE scoped_permission_assignments ADD CONSTRAINT scoped_permissions_scope_check CHECK (scope_type = 'tenant')");
            DB::statement("ALTER TABLE tenant_policy_assignments ADD CONSTRAINT tenant_policy_target_check CHECK ((assignment_type = 'role' AND role_id IS NOT NULL AND permission_id IS NULL) OR (assignment_type = 'permission' AND permission_id IS NOT NULL AND role_id IS NULL))");
        }
    }

    /**
     * Add the common lifecycle columns and deterministic active-row key.
     */
    private function assignmentLifecycle(Blueprint $table): void
    {
        $table->string('status', 16)->default('active');
        $table->timestamp('assigned_at')->useCurrent();
        $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
        $table->text('reason');
        $table->timestamp('valid_from')->useCurrent();
        $table->timestamp('valid_until')->nullable();
        $table->timestamp('revoked_at')->nullable();
        $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
        $table->text('revocation_reason')->nullable();
        $table->timestamp('expired_at')->nullable();
        $table->unsignedTinyInteger('active_assignment_key')->nullable()
            ->storedAs("CASE WHEN status = 'active' THEN 1 ELSE NULL END");
        $table->timestamps();
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_policy_assignments');
        Schema::dropIfExists('scoped_permission_assignments');
        Schema::dropIfExists('tenant_group_role_assignments');
        Schema::dropIfExists('tenant_user_role_assignments');
        Schema::dropIfExists('tenant_group_memberships');
        Schema::dropIfExists('tenant_groups');

        Schema::table('permissions', function (Blueprint $table): void {
            $table->dropUnique('permissions_tenant_id_id_unique');
        });
        Schema::table('roles', function (Blueprint $table): void {
            $table->dropUnique('roles_tenant_id_id_unique');
        });
    }
};
