<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotent pivot helper for tenant membership and role assignment; records joined_at, assigned_at and assigned_by.
 *
 * @package Database\Seeders\Support
 */
final class UserAttacher
{
    /**
     * Ensure the user is a member of the tenant.
     *
     * No-op when the membership already exists; otherwise attaches
     * the user with a `joined_at` timestamp of `now()`.
     *
     * Idempotent. See the class docblock §"attachUserToTenant — the
     * semantics".
     *
     * @param User   $user   the user to attach. Must be persisted.
     * @param Tenant $tenant the tenant to attach the user to. Must
     *                       be persisted.
     *
     * @return void
     */
    public function attachUserToTenant(User $user, Tenant $tenant): void
    {
        /*
         * Existence check via a single SELECT EXISTS query. See the
         * class docblock §"attachUserToTenant — the semantics" for
         * why this is a query and not a loaded-collection check.
         */
        if (!$user->tenants()->where('tenant_id', $tenant->id)->exists()) {
            $user->tenants()->attach($tenant->id, ['joined_at' => now()]);
        }
    }

    /**
     * Ensure the user holds the role.
     *
     * No-op when the role is null, or when the user already holds
     * the role; otherwise attaches the role with `assigned_at` set
     * to `now()` and `assigned_by` set to the given attributor's id
     * (or null).
     *
     * Idempotent. See the class docblock §"attachRole — the
     * semantics".
     *
     * @param User      $user       the user to attach the role to.
     *                              Must be persisted.
     * @param Role|null $role       the role to attach, or null to
     *                              skip. A null role is a data
     *                              condition (an unresolved
     *                              catalogue slug), not a caller
     *                              defect.
     * @param User|null $assignedBy the user to attribute the
     *                              assignment to, or null for "no
     *                              attributor". The seeder passes
     *                              the super administrator for
     *                              every assignment except the
     *                              super administrator's own.
     *
     * @return void
     */
    public function attachRole(User $user, ?Role $role, ?User $assignedBy): void
    {
        /*
         * Null-role skip. See the class docblock §"attachRole — the
         * semantics".
         */
        if ($role === null) {
            return;
        }

        /*
         * Existence check. Same rationale as the tenant attach.
         */
        if (!$user->roles()->where('role_id', $role->id)->exists()) {
            $user->roles()->attach($role->id, [
                'assigned_at' => now(),
                'assigned_by' => $assignedBy?->id,
            ]);
        }

        // New role grants must always receive their scope/effectivity record.
        // Existing history (including revocation) is never silently reactivated.
        if (!Schema::hasTable('user_role_assignments')
            || DB::table('user_role_assignments')->where('user_id', $user->id)
                ->where('role_id', $role->id)->exists()) {
            return;
        }

        $scopeType = match ($role->slug) {
            'super_admin' => 'platform',
            'platform_admin' => 'platform',
            'manager', 'department_head' => 'department',
            'cashier', 'cfo' => 'financial_entity',
            'committee', 'committee_chair' => 'committee',
            default => $role->scope,
        };
        // Platform assignments are global by definition; never bind them to a user's default tenant.
        $tenantId = $scopeType === 'platform'
            ? null
            : ($role->tenant_id ?? $user->default_tenant_id);
        $scopeId = match ($scopeType) {
            'platform' => null,
            'application' => $role->application_id,
            'tenant' => $tenantId,
            default => null,
        };
        $needsDimension = in_array($scopeType, ['department', 'financial_entity', 'hr_unit', 'committee'], true);
        $status = ($needsDimension || ($scopeType === 'application' && $role->application_id === null)
            || ($scopeType === 'tenant' && $tenantId === null)) ? 'suspended' : 'active';

        DB::table('user_role_assignments')->insert([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'tenant_id' => $tenantId,
            'application_id' => $role->application_id,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'status' => $status,
            'starts_at' => now(),
            'assigned_by' => $assignedBy?->id,
            'reason' => 'Seeder role membership scope record; privileged dimensions require explicit approval.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}