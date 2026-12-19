<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Services;

use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\UserRoleAssignment;

/** Owns atomic writes to the canonical role pivot and its scope/lifecycle record. */
final class RoleAssignmentLifecycleService
{
    public function assign(User $user, Role $role, array $attributes = [], ?User $actor = null): UserRoleAssignment
    {
        return DB::transaction(function () use ($user, $role, $attributes, $actor): UserRoleAssignment {
            $role = Role::query()->whereKey($role->id)->lockForUpdate()->firstOrFail();
            $scopeType = (string) ($attributes['scope_type'] ?? $role->scope ?? 'tenant');
            $tenantId = $scopeType === 'platform' ? null : ($attributes['tenant_id'] ?? ($role->tenant_id ?? $user->default_tenant_id));
            $applicationId = $scopeType === 'platform' ? null : ($attributes['application_id'] ?? $role->application_id);
            $status = (string) ($attributes['status'] ?? 'active');

            abort_unless(in_array($status, ['active', 'suspended'], true), 422, 'Invalid role-assignment status.');
            abort_unless(in_array($scopeType, [
                'platform', 'tenant', 'application', 'department', 'financial_entity',
                'hr_unit', 'governance_body', 'position', 'committee',
            ], true), 422, 'Invalid role-assignment scope.');

            if ($role->slug === 'super_admin') {
                abort_unless($scopeType === 'platform' && $tenantId === null && $applicationId === null, 422);
            } elseif ($role->slug === 'platform_admin') {
                abort_unless($scopeType === 'application' && ($status !== 'active' || $applicationId !== null), 422);
            } elseif ($role->slug === 'manager') {
                abort_unless($scopeType === 'department', 422);
            } elseif (in_array($role->slug, ['finance_manager', 'cashier'], true)) {
                abort_unless($scopeType === 'financial_entity', 422);
            } elseif ($role->slug === 'hr_manager') {
                abort_unless($scopeType === 'hr_unit', 422);
            } elseif ($role->slug === 'committee') {
                abort_unless($scopeType === 'committee', 422);
            } else {
                abort_unless($scopeType === $role->scope, 422, 'Assignment scope does not match the role scope.');
            }

            $scopeColumns = [
                'department' => 'department_id',
                'financial_entity' => 'financial_entity_id',
                'hr_unit' => 'hr_unit_id',
                'governance_body' => 'governance_body_id',
                'position' => 'position_id',
                'committee' => 'committee_id',
            ];
            foreach ($scopeColumns as $scope => $column) {
                if ($scopeType === $scope && $status === 'active') {
                    abort_unless(!empty($attributes[$column]), 422, "Active {$scope} assignments require {$column}.");
                }
            }
            if ($scopeType === 'tenant') {
                abort_unless($tenantId !== null, 422, 'Tenant assignments require a tenant.');
            }
            if ($scopeType === 'application') {
                abort_unless($status !== 'active' || $applicationId !== null, 422, 'Active application assignments require an application.');
            }
            if ($scopeType === 'committee' && $status === 'active') {
                $mandate = $attributes['mandate'] ?? null;
                abort_unless(is_array($mandate) && !empty($mandate['authority'])
                    && !empty($mandate['starts_at']) && !empty($mandate['ends_at']), 422,
                    'Active committee assignments require a complete mandate.');
            }

            $now = now();
            $existing = UserRoleAssignment::query()
                ->where('user_id', $user->id)
                ->where('role_id', $role->id)
                ->where('scope_type', $scopeType)
                ->where('tenant_id', $tenantId)
                ->where('application_id', $applicationId)
                ->when(($attributes['scope_id'] ?? null) === null, fn ($q) => $q->whereNull('scope_id'), fn ($q) => $q->where('scope_id', $attributes['scope_id']))
                ->where('department_id', $attributes['department_id'] ?? null)
                ->where('financial_entity_id', $attributes['financial_entity_id'] ?? null)
                ->where('financial_account_id', $attributes['financial_account_id'] ?? null)
                ->where('financial_period_id', $attributes['financial_period_id'] ?? null)
                ->where('hr_unit_id', $attributes['hr_unit_id'] ?? null)
                ->where('governance_body_id', $attributes['governance_body_id'] ?? null)
                ->where('position_id', $attributes['position_id'] ?? null)
                ->where('committee_id', $attributes['committee_id'] ?? null)
                ->where('status', $status)
                ->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                return $existing;
            }

            $pivot = DB::table('user_has_roles')->where('user_id', $user->id)
                ->where('role_id', $role->id)->lockForUpdate()->first();
            $pivotValues = [
                'tenant_id' => $tenantId,
                'assigned_at' => $pivot->assigned_at ?? $now,
                'assigned_by' => $actor?->id ?? ($attributes['assigned_by'] ?? null),
                'starts_at' => $attributes['starts_at'] ?? null,
                'expires_at' => $attributes['expires_at'] ?? null,
                'revoked_at' => null,
                'revoked_by' => null,
                'reason' => $attributes['reason'] ?? null,
                'approval_reference' => $attributes['approval_reference'] ?? null,
            ];
            if ($pivot) {
                DB::table('user_has_roles')->where('user_id', $user->id)->where('role_id', $role->id)->update($pivotValues);
            } else {
                DB::table('user_has_roles')->insert([
                    'user_id' => $user->id, 'role_id' => $role->id, ...$pivotValues,
                ]);
            }

            $assignment = UserRoleAssignment::query()->create([
                'user_id' => $user->id,
                'role_id' => $role->id,
                'tenant_id' => $tenantId,
                'application_id' => $applicationId,
                'scope_type' => $scopeType,
                'scope_id' => $attributes['scope_id'] ?? null,
                'department_id' => $attributes['department_id'] ?? null,
                'financial_entity_id' => $attributes['financial_entity_id'] ?? null,
                'financial_account_id' => $attributes['financial_account_id'] ?? null,
                'financial_period_id' => $attributes['financial_period_id'] ?? null,
                'hr_unit_id' => $attributes['hr_unit_id'] ?? null,
                'governance_body_id' => $attributes['governance_body_id'] ?? null,
                'position_id' => $attributes['position_id'] ?? null,
                'committee_id' => $attributes['committee_id'] ?? null,
                'mandate' => $attributes['mandate'] ?? null,
                'status' => $status,
                'starts_at' => $attributes['starts_at'] ?? $now,
                'expires_at' => $attributes['expires_at'] ?? null,
                'assigned_by' => $actor?->id ?? ($attributes['assigned_by'] ?? null),
                'reason' => $attributes['reason'] ?? null,
                'approval_reference' => $attributes['approval_reference'] ?? null,
            ]);

            app(AuthorizationService::class)->clearUserCache($user);
            return $assignment;
        });
    }

    public function revoke(UserRoleAssignment $assignment, User $actor, string $reason): void
    {
        DB::transaction(function () use ($assignment, $actor, $reason): void {
            $assignment = UserRoleAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            if ($assignment->revoked_at !== null || $assignment->status === 'revoked') {
                return;
            }

            $assignment->forceFill([
                'status' => 'revoked',
                'revoked_at' => now(),
                'revoked_by' => $actor->id,
                'reason' => $reason,
            ])->save();

            $anotherEffective = UserRoleAssignment::query()
                ->where('user_id', $assignment->user_id)
                ->where('role_id', $assignment->role_id)
                ->where('status', 'active')
                ->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->exists();

            if (!$anotherEffective) {
                DB::table('user_has_roles')->where('user_id', $assignment->user_id)
                    ->where('role_id', $assignment->role_id)->update([
                        'revoked_at' => now(), 'revoked_by' => $actor->id, 'reason' => $reason,
                    ]);
            }

            app(AuthorizationService::class)->clearUserCache($assignment->user);
        });
    }
}
