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
            $table->char('assignment_key', 64)->unique('user_role_assignment_key_unique');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            // Scope records extend the canonical user_has_roles pivot; they do not replace it.
            $table->foreign(['user_id', 'role_id'], 'user_role_assignment_canonical_pivot_fk')
                ->references(['user_id', 'role_id'])->on('user_has_roles')->cascadeOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->foreignId('application_id')->nullable()->constrained('platform_applications')->nullOnDelete();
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
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 1000)->nullable();
            $table->string('approval_reference', 150)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'tenant_id', 'status'], 'user_role_assignment_effective_lookup');
            $table->index(['user_id', 'role_id', 'scope_type', 'scope_id'], 'user_role_assignment_scope_lookup');
        });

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
                'platform_admin' => 'application',
                'manager' => 'department',
                'finance_manager', 'cashier' => 'financial_entity',
                'hr_manager' => 'hr_unit',
                'committee' => 'committee',
                default => in_array($row->scope, ['platform', 'tenant', 'application', 'department', 'governance_body', 'position'], true)
                    ? $row->scope
                    : 'tenant',
            };
            $status = match ($row->slug) {
                'platform_admin' => $applicationId === null ? 'suspended' : 'active',
                'manager', 'finance_manager', 'cashier', 'hr_manager', 'committee' => 'suspended',
                default => 'active',
            };

            $assignmentIdentity = [
                'user_id' => (int) $row->user_id,
                'role_id' => (int) $row->role_id,
                'tenant_id' => $tenantId === null ? null : (int) $tenantId,
                'application_id' => $applicationId === null ? null : (int) $applicationId,
                'scope_type' => $scopeType,
                'scope_id' => $scopeType === 'tenant' ? $tenantId : ($scopeType === 'application' ? $applicationId : null),
                'department_id' => null,
                'financial_entity_id' => null,
                'financial_account_id' => null,
                'financial_period_id' => null,
                'hr_unit_id' => null,
                'governance_body_id' => null,
                'position_id' => null,
                'committee_id' => null,
            ];
            $assignmentKey = hash('sha256', json_encode($assignmentIdentity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            DB::table('user_role_assignments')->insert([
                'assignment_key' => $assignmentKey,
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
