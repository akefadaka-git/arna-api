<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    /**
     * Backfill only unambiguous, currently valid legacy tenant grants.
     *
     * Legacy pivots do not carry expiry or revocation state. Therefore this
     * migration never invents lifecycle history: it copies only rows that
     * still exist, whose tenant-owned target is active, and whose user has an
     * active membership in that same tenant. Shared-catalogue permissions
     * (tenant_id IS NULL) are intentionally excluded because the legacy
     * direct-permission pivot does not identify the tenant they belong to.
     */
    public function up(): void
    {
        foreach (['tenant_user_role_assignments', 'scoped_permission_assignments'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Required tenant-access table [{$table}] is missing.");
            }
        }

        $now = now();

        DB::table('user_has_roles as legacy')
            ->join('roles as role', 'role.id', '=', 'legacy.role_id')
            ->join('tenant_memberships as membership', function ($join): void {
                $join->on('membership.user_id', '=', 'legacy.user_id')
                    ->on('membership.tenant_id', '=', 'role.tenant_id');
            })
            ->join('users as user', 'user.id', '=', 'legacy.user_id')
            ->join('tenants as tenant', 'tenant.id', '=', 'role.tenant_id')
            ->where('tenant.is_active', true)
            ->whereNull('tenant.deleted_at')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('tenant_user_role_assignments as existing')
                    ->whereColumn('existing.tenant_id', 'role.tenant_id')
                    ->whereColumn('existing.user_id', 'legacy.user_id')
                    ->whereColumn('existing.role_id', 'legacy.role_id');
            })
            ->where('role.scope', 'tenant')
            ->whereNotNull('role.tenant_id')
            ->where('role.is_active', true)
            ->whereNull('role.deleted_at')
            ->where('membership.status', 'active')
            ->where('user.is_active', true)
            ->whereNull('user.deleted_at')
            ->selectRaw(
                'role.tenant_id, legacy.user_id, role.id, legacy.assigned_at, legacy.assigned_by'
            )
            ->orderBy('role.tenant_id')
            ->orderBy('legacy.user_id')
            ->orderBy('role.id')
            ->chunk(500, function ($rows) use ($now): void {
                $inserts = [];
                foreach ($rows as $row) {
                    $assignedAt = $row->assigned_at ?? $now;
                    $inserts[] = [
                        'tenant_id' => (int) $row->tenant_id,
                        'user_id' => (int) $row->user_id,
                        'role_id' => (int) $row->id,
                        'status' => 'active',
                        'assigned_at' => $assignedAt,
                        'assigned_by' => $row->assigned_by,
                        'reason' => 'Forward-only legacy RBAC backfill; source pivot retained for audit.',
                        'valid_from' => $assignedAt,
                        'valid_until' => null,
                        'revoked_at' => null,
                        'revoked_by' => null,
                        'revocation_reason' => null,
                        'expired_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($inserts !== []) {
                    DB::table('tenant_user_role_assignments')->insertOrIgnore($inserts);
                }
            });

        DB::table('user_has_permissions as legacy')
            ->join('permissions as permission', 'permission.id', '=', 'legacy.permission_id')
            ->join('tenant_memberships as membership', 'membership.user_id', '=', 'legacy.user_id')
            ->join('users as user', 'user.id', '=', 'legacy.user_id')
            ->join('tenants as tenant', 'tenant.id', '=', 'membership.tenant_id')
            ->where('tenant.is_active', true)
            ->whereNull('tenant.deleted_at')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('scoped_permission_assignments as existing')
                    ->where('existing.subject_type', 'user')
                    ->whereColumn('existing.tenant_id', 'membership.tenant_id')
                    ->whereColumn('existing.subject_id', 'legacy.user_id')
                    ->whereColumn('existing.permission_id', 'legacy.permission_id')
                    ->where('existing.scope_type', 'tenant');
            })
            ->where('permission.scope', 'tenant')
            ->where(function ($query): void {
                $query->whereColumn('permission.tenant_id', 'membership.tenant_id')
                    ->orWhereNull('permission.tenant_id');
            })
            ->where(function ($query): void {
                $query->whereNotNull('permission.tenant_id')
                    ->orWhereNotExists(function ($ambiguous): void {
                        $ambiguous->selectRaw('1')->from('tenant_memberships as other_membership')
                            ->whereColumn('other_membership.user_id', 'legacy.user_id')
                            ->where('other_membership.status', 'active')
                            ->whereColumn('other_membership.tenant_id', '<>', 'membership.tenant_id');
                    });
            })
            ->where('permission.is_active', true)
            ->whereNull('permission.deleted_at')
            ->where('membership.status', 'active')
            ->where('user.is_active', true)
            ->whereNull('user.deleted_at')
            ->selectRaw(
                'membership.tenant_id, legacy.user_id, permission.id, legacy.assigned_at, legacy.assigned_by'
            )
            ->orderBy('membership.tenant_id')
            ->orderBy('legacy.user_id')
            ->orderBy('permission.id')
            ->chunk(500, function ($rows) use ($now): void {
                $inserts = [];
                foreach ($rows as $row) {
                    $assignedAt = $row->assigned_at ?? $now;
                    $inserts[] = [
                        'tenant_id' => (int) $row->tenant_id,
                        'subject_type' => 'user',
                        'subject_id' => (int) $row->user_id,
                        'permission_id' => (int) $row->id,
                        'scope_type' => 'tenant',
                        'status' => 'active',
                        'assigned_at' => $assignedAt,
                        'assigned_by' => $row->assigned_by,
                        'reason' => 'Forward-only legacy direct-permission backfill; source pivot retained for audit.',
                        'valid_from' => $assignedAt,
                        'valid_until' => null,
                        'revoked_at' => null,
                        'revoked_by' => null,
                        'revocation_reason' => null,
                        'expired_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($inserts !== []) {
                    DB::table('scoped_permission_assignments')->insertOrIgnore($inserts);
                }
            });
    }

    /**
     * Backfilled grants are intentionally not deleted on rollback. Removing
     * them could erase assignments created or relied upon after this migration.
     */
    public function down(): void
    {
        // Forward-only data migration.
    }
};
