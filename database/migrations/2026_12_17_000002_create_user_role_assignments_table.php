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
        if (Schema::hasTable('user_role_assignments')) {
            return;
        }

        Schema::create('user_role_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            // Scope records extend the canonical user_has_roles pivot; they do not replace it.
            $table->foreign(['user_id', 'role_id'], 'user_role_assignment_canonical_pivot_fk')
                ->references(['user_id', 'role_id'])->on('user_has_roles')->cascadeOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $table->foreignId('application_id')->nullable()->constrained('platform_applications')->restrictOnDelete();
            $table->string('scope_type', 40)->default('tenant');
            $table->unsignedBigInteger('scope_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable()->index();
            $table->unsignedBigInteger('financial_entity_id')->nullable()->index();
            $table->unsignedBigInteger('financial_account_id')->nullable()->index();
            $table->unsignedBigInteger('financial_period_id')->nullable()->index();
            $table->unsignedBigInteger('hr_unit_id')->nullable()->index();
            $table->unsignedBigInteger('governance_body_id')->nullable()->index();
            $table->unsignedBigInteger('position_id')->nullable()->index();
            $table->unsignedBigInteger('committee_id')->nullable()->index();
            $table->json('mandate')->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->unsignedTinyInteger('active_assignment_key')->nullable()->storedAs("CASE WHEN status = 'active' THEN 1 ELSE NULL END");
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->timestamp('expired_at')->nullable()->index();
            $table->string('revocation_reason', 1000)->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 1000)->nullable();
            $table->string('approval_reference', 150)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'role_id', 'active_assignment_key'], 'user_role_assignment_one_active_scope');
            $table->index(['user_id', 'tenant_id', 'status'], 'user_role_assignment_effective_lookup');
            $table->index(['user_id', 'role_id', 'scope_type', 'scope_id'], 'user_role_assignment_scope_lookup');
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE user_role_assignments ADD CONSTRAINT user_role_assignment_status_check CHECK (status IN ('active', 'suspended', 'revoked', 'expired'))");
            DB::statement("ALTER TABLE user_role_assignments ADD CONSTRAINT user_role_assignment_scope_check CHECK (scope_type IN ('tenant', 'application', 'platform', 'department', 'financial_entity', 'hr_unit', 'committee', 'governance_body', 'position'))");
            DB::statement("ALTER TABLE user_role_assignments ADD CONSTRAINT user_role_assignment_window_check CHECK (expires_at IS NULL OR starts_at IS NULL OR expires_at > starts_at)");
            DB::statement("ALTER TABLE user_role_assignments ADD CONSTRAINT user_role_assignment_revocation_check CHECK ((status = 'revoked' AND revoked_at IS NOT NULL AND revocation_reason IS NOT NULL) OR (status <> 'revoked' AND revoked_at IS NULL AND revocation_reason IS NULL))");
            DB::statement("ALTER TABLE user_role_assignments ADD CONSTRAINT user_role_assignment_expiry_check CHECK ((status = 'expired' AND expired_at IS NOT NULL) OR (status <> 'expired' AND expired_at IS NULL))");
            DB::statement("ALTER TABLE user_role_assignments ADD CONSTRAINT user_role_assignment_scope_target_check CHECK (status <> 'active' OR (scope_type = 'tenant' AND tenant_id IS NOT NULL AND scope_id = tenant_id) OR (scope_type = 'application' AND tenant_id IS NOT NULL AND application_id IS NOT NULL AND scope_id = application_id) OR (scope_type = 'platform' AND tenant_id IS NULL AND application_id IS NULL AND scope_id IS NULL) OR (scope_type = 'department' AND department_id IS NOT NULL AND scope_id = department_id) OR (scope_type = 'financial_entity' AND financial_entity_id IS NOT NULL AND scope_id = financial_entity_id) OR (scope_type = 'hr_unit' AND hr_unit_id IS NOT NULL AND scope_id = hr_unit_id) OR (scope_type = 'committee' AND committee_id IS NOT NULL AND scope_id = committee_id) OR scope_type IN ('governance_body', 'position'))");
        }

        // Preserve existing canonical user_has_roles assignments as scope records,
        // scope-sensitive roles are suspended until their required assignment
        // dimensions (platform, department, financial entity, HR unit, mandate) exist.
        if (!Schema::hasTable('user_has_roles') || !Schema::hasTable('roles')) {
            return;
        }

        $query = DB::table('user_has_roles as ur')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->leftJoin('users as u', 'u.id', '=', 'ur.user_id')
            ->select([
                'ur.user_id', 'ur.role_id', 'ur.assigned_at', 'ur.assigned_by',
                'r.slug', 'r.scope', 'r.tenant_id', 'r.application_id',
            ]);

        if (Schema::hasColumn('users', 'default_tenant_id')) {
            $query->addSelect('u.default_tenant_id');
        }

        foreach ($query->get() as $row) {
            $tenantId = in_array($row->slug, ['super_admin', 'platform_admin'], true)
                ? null
                : ($row->tenant_id ?? ($row->default_tenant_id ?? null));
            $applicationId = $row->application_id;
            $scopeType = match ($row->slug) {
                'platform_admin' => 'platform',
                'manager', 'department_head' => 'department',
                'cashier', 'cfo' => 'financial_entity',
                'committee', 'committee_chair' => 'committee',
                default => in_array($row->scope, ['platform', 'tenant', 'application', 'department', 'governance_body', 'position'], true)
                    ? $row->scope
                    : 'tenant',
            };
            $status = match ($row->slug) {
                'platform_admin' => 'active',
                'manager', 'department_head', 'cashier', 'cfo', 'committee', 'committee_chair' => 'suspended',
                default => 'active',
            };

            DB::table('user_role_assignments')->insert([
                'user_id' => $row->user_id,
                'role_id' => $row->role_id,
                'tenant_id' => $tenantId,
                'application_id' => $applicationId,
                'scope_type' => $scopeType,
                'scope_id' => $scopeType === 'tenant' ? $tenantId : ($scopeType === 'application' ? $applicationId : null),
                'status' => $status,
                'starts_at' => $row->assigned_at,
                'assigned_by' => $row->assigned_by,
                'reason' => 'Backfilled from the legacy user-role pivot; review scope before privileged activation.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_role_assignments');
    }
};
