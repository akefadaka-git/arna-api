<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\UserRoleAssignment;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

final class AccessControlManagementController extends Controller
{
    public function updateApplication(Request $request, int $applicationId): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.applications.manage');
        abort_unless($this->isSuperAdmin($request->user()), 403, 'Only a super administrator may change application readiness or activation.');
        $application = \MaaleArna\Arna\Core\Authorization\Models\PlatformApplication::query()->findOrFail($applicationId);
        $input = $request->validate([
            'is_active' => ['sometimes', 'boolean'],
            'is_frontend_ready' => ['sometimes', 'boolean'],
            'readiness_evidence' => ['required_if:is_frontend_ready,true', 'nullable', 'string', 'max:500'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $before = $application->only(['is_active', 'is_frontend_ready', 'readiness_evidence']);
        DB::transaction(function () use ($application, $input, $request, $before): void {
            if (array_key_exists('is_active', $input)) {
                $application->is_active = $input['is_active'];
            }
            if (array_key_exists('is_frontend_ready', $input)) {
                $application->is_frontend_ready = $input['is_frontend_ready'];
                if ($input['is_frontend_ready']) {
                    $application->setAttribute('readiness_evidence', $input['readiness_evidence']);
                    $application->setAttribute('readiness_verified_at', now());
                    $application->setAttribute('readiness_verified_by', $request->user()->id);
                } else {
                    $application->setAttribute('readiness_evidence', null);
                    $application->setAttribute('readiness_verified_at', null);
                    $application->setAttribute('readiness_verified_by', null);
                }
            }
            $application->save();
            $this->recordAudit($request, 'application.updated', 'application', (string) $application->id,
                $before, $application->only(['is_active', 'is_frontend_ready', 'readiness_evidence']),
                $input['reason']);
        });

        return $this->ok($application->fresh());
    }

    public function permissions(Request $request): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.permissions.read');
        $data = Permission::query()
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%' . trim((string) $request->string('search')) . '%';
                $query->where(fn ($q) => $q->where('slug', 'like', $term)
                    ->orWhere('name_en', 'like', $term)->orWhere('name_am', 'like', $term));
            })
            ->orderBy('category')->orderBy('slug')
            ->paginate(min(max((int) $request->input('per_page', 50), 1), 100));

        return $this->ok($data);
    }

    public function roles(Request $request): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.roles.read');
        $data = Role::query()->withCount(['permissions', 'users'])
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%' . trim((string) $request->input('search')) . '%';
                $query->where(fn ($q) => $q->where('slug', 'like', $term)
                    ->orWhere('name_en', 'like', $term)->orWhere('name_am', 'like', $term));
            })
            ->orderBy('scope')->orderBy('slug')
            ->paginate(min(max((int) $request->input('per_page', 50), 1), 100));

        return $this->ok($data);
    }

    public function storeRole(Request $request): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.roles.manage');
        $input = $request->validate([
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9][a-z0-9._-]*$/', 'unique:roles,slug'],
            'name_am' => ['nullable', 'string', 'max:150'],
            'name_en' => ['required', 'string', 'max:150'],
            'description_am' => ['nullable', 'string', 'max:255'],
            'description_en' => ['nullable', 'string', 'max:255'],
            'scope' => ['sometimes', Rule::in(['platform', 'tenant', 'application'])],
            'application_id' => ['nullable', 'integer', 'exists:platform_applications,id'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $tenantId = arna_tenant_id();
        $scope = $input['scope'] ?? ($tenantId !== null ? 'tenant' : 'platform');
        abort_if($scope === 'platform' && !$this->isSuperAdmin($request->user()), 403,
            'Only a super administrator may create platform-scoped roles.');
        abort_if($scope === 'tenant' && $tenantId === null, 422, 'Tenant-scoped roles require a tenant context.');
        abort_if($scope === 'application' && empty($input['application_id']), 422,
            'Application-scoped roles require an application.');

        $role = DB::transaction(function () use ($input, $request, $scope, $tenantId): Role {
            $role = Role::query()->create([
                'slug' => $input['slug'],
                'name_am' => $input['name_am'] ?? null,
                'name_en' => $input['name_en'],
                'description_am' => $input['description_am'] ?? null,
                'description_en' => $input['description_en'] ?? null,
                'scope' => $scope,
                'tenant_id' => $scope === 'tenant' ? $tenantId : null,
                'application_id' => $scope === 'application' ? $input['application_id'] : null,
                'is_active' => true,
            ]);
            $this->recordAudit($request, 'role.created', 'role', (string) $role->id, null, $role->only([
                'slug', 'name_am', 'name_en', 'scope', 'is_active',
            ]), $input['reason']);
            return $role;
        });

        return $this->ok($role, 201);
    }

    public function updateRolePermissions(Request $request, int $roleId): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.roles.manage');
        $input = $request->validate([
            'permission_ids' => ['required', 'array', 'max:500'],
            'permission_ids.*' => ['integer', 'distinct', 'exists:permissions,id'],
            'reason' => ['required', 'string', 'max:1000'],
            'approval_reference' => ['nullable', 'string', 'max:150'],
        ]);

        $role = Role::query()->findOrFail($roleId);
        $actorIsSuperAdmin = $this->isSuperAdmin($request->user());
        abort_if($role->scope === 'platform' && !$actorIsSuperAdmin, 403,
            'Only a super administrator may change permissions on a platform role.');
        $before = $role->permissions()->pluck('permissions.id')->map(fn ($id) => (int) $id)->all();
        $permissions = Permission::query()->whereIn('id', $input['permission_ids'])->get();

        abort_if($permissions->count() !== count($input['permission_ids']), 422);
        abort_if($permissions->contains(fn (Permission $permission): bool => !$permission->is_active), 422,
            'Inactive permissions cannot be assigned.');
        abort_if(!$actorIsSuperAdmin && $permissions->contains(
            fn (Permission $permission): bool => $permission->is_system
        ), 403, 'System-critical permissions may only be delegated by a super administrator.');
        abort_if($role->scope === 'platform' && $permissions->contains(
            fn (Permission $permission): bool => $permission->tenant_id !== null
        ), 422, 'Tenant-scoped permissions cannot be assigned to a platform role.');
        if ($role->scope === 'tenant') {
            abort_if($permissions->contains(fn (Permission $permission): bool =>
                $permission->tenant_id !== null && (int) $permission->tenant_id !== (int) $role->tenant_id
            ), 422, 'A role cannot receive permissions from another tenant.');
        }
        if ($role->scope === 'application') {
            abort_if($permissions->contains(fn (Permission $permission): bool =>
                $permission->application_id !== null && (int) $permission->application_id !== (int) $role->application_id
            ), 422, 'An application role cannot receive permissions from another application.');
        }

        DB::transaction(function () use ($role, $input, $request, $before): void {
            $role->syncPermissions($input['permission_ids']);
            $this->recordAudit($request, 'role.permissions.updated', 'role', (string) $role->id,
                ['permission_ids' => $before],
                ['permission_ids' => array_values(array_map('intval', $input['permission_ids']))],
                $input['reason'], $input['approval_reference'] ?? null);
        });

        return $this->ok(['role_id' => $role->id, 'permission_ids' => $input['permission_ids']]);
    }

    public function assignRoles(Request $request, int $userId): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.assignments.manage');
        $input = $request->validate([
            'role_ids' => ['required_without:assignments', 'array', 'min:1', 'max:50'],
            'role_ids.*' => ['integer', 'distinct', 'exists:roles,id'],
            'assignments' => ['required_without:role_ids', 'array', 'min:1', 'max:50'],
            'assignments.*.role_id' => ['required', 'integer', 'exists:roles,id'],
            'assignments.*.starts_at' => ['nullable', 'date'],
            'assignments.*.expires_at' => ['nullable', 'date'],
            'assignments.*.application_id' => ['nullable', 'integer', 'exists:platform_applications,id'],
            'assignments.*.department_id' => ['nullable', 'integer', 'min:1'],
            'assignments.*.financial_entity_id' => ['nullable', 'integer', 'min:1'],
            'assignments.*.financial_account_id' => ['nullable', 'integer', 'min:1'],
            'assignments.*.financial_period_id' => ['nullable', 'integer', 'min:1'],
            'assignments.*.hr_unit_id' => ['nullable', 'integer', 'min:1'],
            'assignments.*.committee_id' => ['nullable', 'integer', 'min:1'],
            'assignments.*.mandate' => ['nullable', 'array'],
            'assignments.*.mandate.authority' => ['nullable', 'string', 'max:255'],
            'assignments.*.mandate.starts_at' => ['nullable', 'date'],
            'assignments.*.mandate.ends_at' => ['nullable', 'date'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'reason' => ['required', 'string', 'max:1000'],
            'approval_reference' => ['nullable', 'string', 'max:150'],
        ]);

        $target = User::query()->findOrFail($userId);
        $tenantId = arna_tenant_id();
        $actorIsSuperAdmin = $this->isSuperAdmin($request->user());
        $assignmentInputs = collect($input['assignments'] ?? []);
        $roleIds = collect($input['role_ids'] ?? [])
            ->merge($assignmentInputs->pluck('role_id'))
            ->map(fn ($id): int => (int) $id)
            ->unique()->values()->all();

        $roles = Role::query()->whereIn('id', $roleIds)->where('is_active', true)
            ->where(function ($query) use ($tenantId): void {
                $query->where('scope', 'platform');
                if ($tenantId !== null) {
                    $query->orWhere(fn ($tenant) => $tenant->where('scope', 'tenant')->where('tenant_id', $tenantId));
                }
                $query->orWhere(fn ($application) => $application->where('scope', 'application')
                    ->whereHas('application', fn ($app) => $app->where('is_active', true)));
            })->get();
        abort_if($roles->count() !== count($roleIds), 422, 'One or more roles are unavailable.');

        abort_if(!$actorIsSuperAdmin && $roles->contains(
            fn (Role $role): bool => $role->scope === 'platform'
                || in_array($role->slug, ['super_admin', 'platform_admin'], true)
        ), 403, 'Platform roles may only be delegated by a super administrator.');
        abort_if(!$actorIsSuperAdmin && $roles->contains(
            fn (Role $role): bool => $role->permissions()->where('permissions.is_system', true)->exists()
        ), 403, 'Roles containing system-critical permissions may only be delegated by a super administrator.');

        if ($tenantId !== null) {
            $this->assertTenantMember($target, (int) $tenantId);
        }

        $assignmentIds = DB::transaction(function () use (
            $request, $target, $roles, $assignmentInputs, $input, $tenantId, $roleIds
        ): array {
            $assignmentIds = [];
            $assignmentKeys = [];

            foreach ($roles as $role) {
                Role::query()->whereKey($role->id)->lockForUpdate()->firstOrFail();
                $payloads = $assignmentInputs->where('role_id', $role->id)->values();
                if ($payloads->isEmpty()) {
                    $payloads = collect([[]]);
                }

                foreach ($payloads as $payload) {
                    $payload = (array) $payload;
                    $assignmentTenantId = $role->scope === 'platform' ? null : $tenantId;
                    $applicationId = isset($payload['application_id'])
                        ? (int) $payload['application_id']
                        : ($role->application_id === null ? null : (int) $role->application_id);
                    if ($role->application_id !== null && $applicationId !== (int) $role->application_id) {
                        abort(422, 'The requested application does not match the role catalogue scope.');
                    }

                    $scopeType = match ($role->slug) {
                        'super_admin' => 'platform',
                        'platform_admin' => 'application',
                        'manager' => 'department',
                        'finance_manager', 'cashier' => 'financial_entity',
                        'hr_manager' => 'hr_unit',
                        'committee' => 'committee',
                        default => $role->scope ?: 'tenant',
                    };

                    $dimensions = [
                        'department_id' => null,
                        'financial_entity_id' => null,
                        'financial_account_id' => null,
                        'financial_period_id' => null,
                        'hr_unit_id' => null,
                        'governance_body_id' => null,
                        'position_id' => null,
                        'committee_id' => null,
                        'mandate' => null,
                    ];
                    $scopeId = match ($scopeType) {
                        'platform' => null,
                        'application' => $applicationId,
                        'tenant' => $assignmentTenantId,
                        default => null,
                    };
                    $hasExplicitScope = $payload !== [];

                    if ($role->slug === 'manager') {
                        $departmentId = isset($payload['department_id']) ? (int) $payload['department_id'] : null;
                        if ($hasExplicitScope) {
                            abort_if($tenantId === null || $departmentId === null, 422,
                                'Manager assignments require an active department in the current tenant.');
                            abort_unless(DB::table('organization_units')->where('id', $departmentId)
                                ->where('tenant_id', $tenantId)->where('status', 'active')
                                ->whereNull('deleted_at')->exists(), 422,
                                'The selected department is not active in the current tenant.');
                            $dimensions['department_id'] = $departmentId;
                            $scopeId = $departmentId;
                        }
                    } elseif (in_array($role->slug, ['finance_manager', 'cashier'], true)) {
                        $entityId = isset($payload['financial_entity_id']) ? (int) $payload['financial_entity_id'] : null;
                        if ($hasExplicitScope) {
                            abort_if($tenantId === null || $entityId === null, 422,
                                'Finance assignments require an active financial entity in the current tenant.');
                            abort_unless(DB::table('legal_entities')->where('id', $entityId)
                                ->where('tenant_id', $tenantId)->where('status', 'active')->exists(), 422,
                                'The selected financial entity is not active in the current tenant.');
                            $dimensions['financial_entity_id'] = $entityId;
                            $scopeId = $entityId;
                            if (!empty($payload['financial_account_id'])) {
                                $accountId = (int) $payload['financial_account_id'];
                                abort_unless(DB::table('ledger_accounts')->where('id', $accountId)
                                    ->where('legal_entity_id', $entityId)->exists(), 422,
                                    'The selected ledger account does not belong to the financial entity.');
                                $dimensions['financial_account_id'] = $accountId;
                            }
                            if (!empty($payload['financial_period_id'])) {
                                $periodId = (int) $payload['financial_period_id'];
                                abort_unless(DB::table('accounting_periods')->where('id', $periodId)
                                    ->where('legal_entity_id', $entityId)->exists(), 422,
                                    'The selected accounting period does not belong to the financial entity.');
                                $dimensions['financial_period_id'] = $periodId;
                            }
                        }
                    } elseif ($role->slug === 'hr_manager') {
                        $unitId = isset($payload['hr_unit_id']) ? (int) $payload['hr_unit_id'] : null;
                        if ($hasExplicitScope) {
                            abort_if($tenantId === null || $unitId === null, 422,
                                'HR assignments require an active organizational unit in the current tenant.');
                            abort_unless(DB::table('organization_units')->where('id', $unitId)
                                ->where('tenant_id', $tenantId)->where('status', 'active')
                                ->whereNull('deleted_at')->exists(), 422,
                                'The selected HR unit is not active in the current tenant.');
                            $dimensions['hr_unit_id'] = $unitId;
                            $scopeId = $unitId;
                        }
                    } elseif ($role->slug === 'committee') {
                        $committeeId = isset($payload['committee_id']) ? (int) $payload['committee_id'] : null;
                        $mandate = $payload['mandate'] ?? null;
                        if ($hasExplicitScope) {
                            abort_if($tenantId === null || $committeeId === null || !is_array($mandate), 422,
                                'Committee assignments require a committee and a complete mandate.');
                            abort_unless(DB::table('governance_bodies')->where('id', $committeeId)
                                ->where('tenant_id', $tenantId)->whereIn('body_type', ['committee', 'subcommittee', 'ad_hoc'])
                                ->where('is_active', true)->whereNull('deleted_at')->exists(), 422,
                                'The selected committee is not active in the current tenant.');
                            $authority = trim((string) ($mandate['authority'] ?? ''));
                            $mandateStart = $mandate['starts_at'] ?? null;
                            $mandateEnd = $mandate['ends_at'] ?? null;
                            abort_if($authority === '' || $mandateStart === null || $mandateEnd === null, 422,
                                'Committee mandates require authority, start and end dates.');
                            abort_if(\Carbon\CarbonImmutable::parse($mandateEnd)
                                ->lessThanOrEqualTo(\Carbon\CarbonImmutable::parse($mandateStart)), 422,
                                'The committee mandate end must be after its start.');
                            $dimensions['committee_id'] = $committeeId;
                            $dimensions['governance_body_id'] = $committeeId;
                            $dimensions['mandate'] = $mandate;
                            $scopeId = $committeeId;
                        }
                    }

                    if ($scopeType === 'application') {
                        abort_if($applicationId === null, 422, 'Application-scoped assignments require an application.');
                        abort_unless(DB::table('platform_applications')->where('id', $applicationId)
                            ->where('is_active', true)->exists(), 422, 'The selected application is inactive.');
                        if ($role->slug !== 'platform_admin') {
                            abort_if($assignmentTenantId === null, 422,
                                'Tenant application roles require a tenant context.');
                        }
                    } elseif ($scopeType === 'tenant') {
                        abort_if($assignmentTenantId === null, 422, 'Tenant-scoped assignments require a tenant context.');
                    } elseif ($scopeType === 'platform') {
                        abort_if(!$this->isSuperAdmin($request->user()), 403,
                            'Only a super administrator may create platform-scoped assignments.');
                    }

                    $isSpecial = in_array($role->slug, [
                        'manager', 'finance_manager', 'cashier', 'hr_manager', 'committee',
                    ], true);
                    $status = $isSpecial && !$hasExplicitScope ? 'suspended' : 'active';
                    if ($scopeType === 'application' && $role->slug !== 'platform_admin'
                        && $assignmentTenantId === null) {
                        $status = 'suspended';
                    }

                    // The legacy pivot remains a relationship anchor. Insert it
                    // without pivot model hooks so the explicit scoped child row
                    // below is the only assignment created for this request.
                    if (!DB::table('user_has_roles')->where('user_id', $target->id)
                        ->where('role_id', $role->id)->exists()) {
                        DB::table('user_has_roles')->insert([
                            'user_id' => $target->id,
                            'role_id' => $role->id,
                            'assigned_at' => now(),
                            'assigned_by' => $request->user()->id,
                        ]);
                    }

                    $assignmentStartsAt = $payload['starts_at'] ?? ($input['starts_at'] ?? null);
                    $assignmentExpiresAt = $payload['expires_at'] ?? ($input['expires_at'] ?? null);
                    abort_if($assignmentStartsAt !== null && $assignmentExpiresAt !== null
                        && \Carbon\CarbonImmutable::parse($assignmentExpiresAt)
                            ->lessThanOrEqualTo(\Carbon\CarbonImmutable::parse($assignmentStartsAt)), 422,
                        'An assignment expiry must be after its effective start.');

                    $attributes = [
                        'user_id' => $target->id,
                        'role_id' => $role->id,
                        'tenant_id' => $assignmentTenantId,
                        'application_id' => $applicationId,
                        'scope_type' => $scopeType,
                        'scope_id' => $scopeId,
                        ...$dimensions,
                        'status' => $status,
                        'starts_at' => $assignmentStartsAt,
                        'expires_at' => $assignmentExpiresAt,
                        'assigned_by' => $request->user()->id,
                        'revoked_at' => null,
                        'revoked_by' => null,
                        'reason' => $input['reason'],
                        'approval_reference' => $input['approval_reference'] ?? null,
                    ];
                    $assignmentKey = UserRoleAssignment::assignmentKey($attributes);
                    $assignment = UserRoleAssignment::query()->updateOrCreate(
                        ['assignment_key' => $assignmentKey],
                        $attributes,
                    );
                    $assignmentIds[] = (int) $assignment->id;
                    $assignmentKeys[] = $assignmentKey;
                }
            }

            $this->recordAudit($request, 'user.roles.assigned', 'user', (string) $target->id,
                null, [
                    'role_ids' => $roleIds,
                    'assignment_ids' => $assignmentIds,
                    'assignment_keys' => $assignmentKeys,
                    'tenant_id' => $tenantId,
                ],
                $input['reason'], $input['approval_reference'] ?? null, $tenantId);

            return $assignmentIds;
        });

        app(AuthorizationService::class)->clearUserCache($target);
        return $this->ok([
            'user_id' => $target->id,
            'role_ids' => $roleIds,
            'assignment_ids' => $assignmentIds,
        ]);
    }

    public function createOverride(Request $request, int $userId): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.overrides.manage');
        abort_unless(Schema::hasTable('user_permission_overrides'), 503, 'Access override storage is unavailable.');

        $input = $request->validate([
            'permission_id' => ['required', 'integer', 'exists:permissions,id'],
            'effect' => ['required', Rule::in(['allow', 'deny'])],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'reason' => ['required', 'string', 'max:1000'],
            'approval_reference' => ['nullable', 'string', 'max:150'],
        ]);

        $target = User::query()->findOrFail($userId);
        $tenantId = arna_tenant_id();
        if ($tenantId !== null) {
            $this->assertTenantMember($target, (int) $tenantId);
        }

        $permission = Permission::query()->whereKey($input['permission_id'])->where('is_active', true)->firstOrFail();
        abort_if($permission->is_system && $input['effect'] === 'allow', 403,
            'System-critical permissions cannot be granted as a user override.');

        $id = DB::transaction(function () use ($request, $target, $permission, $input, $tenantId): int {
            $id = DB::table('user_permission_overrides')->insertGetId([
                'user_id' => $target->id,
                'permission_id' => $permission->id,
                'tenant_id' => $tenantId,
                'effect' => $input['effect'],
                'reason' => $input['reason'],
                'starts_at' => $input['starts_at'] ?? null,
                'expires_at' => $input['expires_at'] ?? null,
                'assigned_by' => $request->user()->id,
                'approval_reference' => $input['approval_reference'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->recordAudit($request, 'user.permission.override.created', 'user_permission_override', (string) $id,
                null, ['user_id' => $target->id, 'permission_id' => $permission->id, 'effect' => $input['effect']],
                $input['reason'], $input['approval_reference'] ?? null, $tenantId);
            return $id;
        });

        app(AuthorizationService::class)->clearUserCache($target);
        return $this->ok(['override_id' => $id], 201);
    }

    public function revokeOverride(Request $request, int $overrideId): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.overrides.manage');
        $override = DB::table('user_permission_overrides')->where('id', $overrideId)->whereNull('revoked_at')->first();
        abort_unless($override, 404);
        $tenantId = arna_tenant_id();
        abort_if($tenantId !== null && ($override->tenant_id === null || (int) $override->tenant_id !== (int) $tenantId), 404);

        $input = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        DB::transaction(function () use ($request, $override, $input): void {
            DB::table('user_permission_overrides')->where('id', $override->id)->update([
                'revoked_at' => now(), 'revoked_by' => $request->user()->id, 'updated_at' => now(),
            ]);
            $this->recordAudit($request, 'user.permission.override.revoked', 'user_permission_override',
                (string) $override->id, ['effect' => $override->effect], ['revoked' => true], $input['reason'],
                null, $override->tenant_id);
        });

        $target = User::query()->find($override->user_id);
        if ($target) {
            app(AuthorizationService::class)->clearUserCache($target);
        }

        return $this->ok(['override_id' => $overrideId, 'revoked' => true]);
    }

    public function userAccess(Request $request, int $userId): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.assignments.read');
        $target = User::query()->findOrFail($userId);
        $tenantId = arna_tenant_id();
        if ($tenantId !== null) {
            $this->assertTenantMember($target, (int) $tenantId);
        }

        $roles = UserRoleAssignment::query()->with('role')
            ->where('user_id', $target->id)
            ->when($tenantId === null, fn ($query) => $query->whereNull('tenant_id'),
                fn ($query) => $query->where(fn ($scope) => $scope->whereNull('tenant_id')->orWhere('tenant_id', $tenantId)))
            ->orderBy('id')
            ->get()
            ->map(static function (UserRoleAssignment $assignment): array {
                return [
                    'assignment_id' => $assignment->id,
                    'role_id' => $assignment->role_id,
                    'slug' => $assignment->role?->slug,
                    'name_am' => $assignment->role?->name_am,
                    'name_en' => $assignment->role?->name_en,
                    'application_id' => $assignment->application_id,
                    'tenant_id' => $assignment->tenant_id,
                    'scope_type' => $assignment->scope_type,
                    'scope_id' => $assignment->scope_id,
                    'status' => $assignment->status,
                    'starts_at' => $assignment->starts_at,
                    'expires_at' => $assignment->expires_at,
                    'revoked_at' => $assignment->revoked_at,
                    'effective' => $assignment->isEffective(),
                ];
            });

        $overrides = DB::table('user_permission_overrides as o')
            ->join('permissions as p', 'p.id', '=', 'o.permission_id')
            ->where('o.user_id', $target->id)->whereNull('o.revoked_at')
            ->when($tenantId === null, fn ($q) => $q->whereNull('o.tenant_id'),
                fn ($q) => $q->where(fn ($scope) => $scope->whereNull('o.tenant_id')->orWhere('o.tenant_id', $tenantId)))
            ->where(fn ($q) => $q->whereNull('o.starts_at')->orWhere('o.starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('o.expires_at')->orWhere('o.expires_at', '>', now()))
            ->select('o.id', 'p.slug', 'o.effect', 'o.reason', 'o.starts_at', 'o.expires_at', 'o.tenant_id')
            ->get();

        $effective = Permission::query()->where('is_active', true)->get()->filter(
            fn (Permission $permission): bool => app(AuthorizationService::class)->hasPermission(
                $permission->slug, $target, $tenantId
            )
        )->pluck('slug')->values();

        return $this->ok(['user' => [
            'id' => $target->id, 'name' => $target->display_name, 'email' => $target->email,
        ], 'roles' => $roles, 'overrides' => $overrides, 'effective_permissions' => $effective]);
    }

    public function createPermission(Request $request): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.permissions.manage');
        $tenantId = arna_tenant_id();
        abort_unless($tenantId !== null, 422, 'Custom permissions must be created inside a tenant context.');

        $input = $request->validate([
            'slug' => ['required', 'string', 'max:150', 'regex:/^custom\\.[a-z0-9][a-z0-9._-]*$/', 'unique:permissions,slug'],
            'name_en' => ['required', 'string', 'max:150'],
            'name_am' => ['nullable', 'string', 'max:150'],
            'description_en' => ['nullable', 'string', 'max:255'],
            'description_am' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'scope' => ['required', Rule::in(['tenant', 'application'])],
            'application_id' => ['nullable', 'integer', 'exists:platform_applications,id'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        abort_if($input['scope'] === 'application' && empty($input['application_id']), 422,
            'Application-scoped permissions require an application.');
        abort_unless(str_starts_with($input['slug'], 'custom.' . $tenantId . '.'), 422,
            'Custom permission slugs must be namespaced to the current tenant.');

        $permission = DB::transaction(function () use ($input, $tenantId, $request): Permission {
            $permission = Permission::query()->create([
                'slug' => $input['slug'],
                'name_en' => $input['name_en'],
                'name_am' => $input['name_am'] ?? null,
                'description_en' => $input['description_en'] ?? null,
                'description_am' => $input['description_am'] ?? null,
                'category' => $input['category'] ?? 'custom',
                'scope' => $input['scope'],
                'tenant_id' => $tenantId,
                'application_id' => $input['application_id'] ?? null,
                'is_active' => true,
                'is_system' => false,
            ]);
            $this->recordAudit($request, 'permission.created', 'permission', (string) $permission->id,
                null, $permission->only(['slug', 'scope', 'tenant_id', 'application_id']),
                $input['reason'], null, $tenantId);
            return $permission;
        });

        return $this->ok($permission, 201);
    }

    public function updateRole(Request $request, int $roleId): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.roles.manage');
        $role = Role::query()->findOrFail($roleId);
        abort_if(in_array($role->slug, ['super_admin', 'platform_admin'], true), 403,
            'Protected platform roles cannot be edited through this endpoint.');
        abort_if($role->scope === 'platform' && !$this->isSuperAdmin($request->user()), 403,
            'Only a super administrator may edit platform-scoped roles.');

        $input = $request->validate([
            'name_en' => ['sometimes', 'required', 'string', 'max:150'],
            'name_am' => ['nullable', 'string', 'max:150'],
            'description_en' => ['nullable', 'string', 'max:255'],
            'description_am' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $before = $role->only(['name_en', 'name_am', 'description_en', 'description_am', 'is_active']);
        DB::transaction(function () use ($role, $input, $request, $before): void {
            $role->fill(collect($input)->except(['reason'])->all());
            $role->save();
            $this->recordAudit($request, 'role.updated', 'role', (string) $role->id, $before,
                $role->only(['name_en', 'name_am', 'description_en', 'description_am', 'is_active']),
                $input['reason']);
        });

        return $this->ok($role->fresh());
    }

    public function revokeRoleAssignment(Request $request, int $userId, int $assignmentId): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.assignments.manage');
        $target = User::query()->findOrFail($userId);
        $tenantId = arna_tenant_id();
        $input = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        $assignment = UserRoleAssignment::query()->with('role')
            ->whereKey($assignmentId)->where('user_id', $target->id)->firstOrFail();
        $role = $assignment->role;
        abort_if($role === null, 404);
        if ($assignment->tenant_id !== null) {
            abort_if($tenantId === null || (int) $assignment->tenant_id !== (int) $tenantId, 404);
            $this->assertTenantMember($target, (int) $tenantId);
        }
        $actorIsSuperAdmin = $this->isSuperAdmin($request->user());
        abort_if(($role->scope === 'platform'
            || in_array($role->slug, ['super_admin', 'platform_admin'], true)) && !$actorIsSuperAdmin, 403,
            'Only a super administrator may revoke platform-scoped assignments.');
        abort_unless($assignment->status === 'active' && $assignment->revoked_at === null, 404);

        DB::transaction(function () use ($request, $target, $assignmentId, $assignment, $role, $input, $tenantId): void {
            $locked = UserRoleAssignment::query()->whereKey($assignmentId)->lockForUpdate()->firstOrFail();

            if ($locked->isEffective() && in_array($role->slug, ['super_admin', 'platform_admin'], true)) {
                $administrators = DB::table('user_role_assignments as ura')
                    ->join('roles as r', 'r.id', '=', 'ura.role_id')
                    ->where('r.slug', $role->slug)
                    ->where('ura.status', 'active')
                    ->whereNull('ura.revoked_at')
                    ->where(function ($effective): void {
                        $effective->whereNull('ura.starts_at')->orWhere('ura.starts_at', '<=', now());
                    })
                    ->where(function ($effective): void {
                        $effective->whereNull('ura.expires_at')->orWhere('ura.expires_at', '>', now());
                    })
                    ->when($role->slug === 'super_admin', function ($q): void {
                        $q->where('ura.scope_type', 'platform')->whereNull('ura.tenant_id')->whereNull('ura.application_id');
                    })
                    ->when($role->slug === 'platform_admin', function ($q) use ($assignment): void {
                        $q->where('ura.scope_type', 'application')
                            ->where('ura.application_id', $assignment->application_id);
                    })
                    ->orderBy('ura.id')->lockForUpdate()->pluck('ura.id');
                abort_if($administrators->count() <= 1, 409,
                    'The last active platform administrator assignment cannot be revoked.');
            }

            $before = $locked->only([
                'user_id', 'role_id', 'tenant_id', 'application_id', 'scope_type',
                'scope_id', 'status', 'starts_at', 'expires_at',
            ]);
            $locked->update([
                'status' => 'revoked',
                'revoked_at' => now(),
                'revoked_by' => $request->user()->id,
                'reason' => $input['reason'],
            ]);
            $this->recordAudit($request, 'user.role.assignment.revoked', 'user_role_assignment', (string) $locked->id,
                $before, ['status' => 'revoked', 'revoked_at' => now()->toISOString()],
                $input['reason'], $locked->approval_reference, $tenantId);
        });

        app(AuthorizationService::class)->clearUserCache($target);
        return $this->ok([
            'user_id' => $target->id,
            'assignment_id' => $assignmentId,
            'role_id' => $assignment->role_id,
            'revoked' => true,
        ]);
    }

    public function dataScopePolicies(Request $request): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.data_scopes.read');
        $tenantId = arna_tenant_id();
        abort_unless($tenantId !== null, 422, 'A tenant context is required.');
        $data = DB::table('access_data_scope_policies as p')
            ->join('permissions as permission', 'permission.id', '=', 'p.permission_id')
            ->where('p.tenant_id', $tenantId)
            ->whereNull('p.revoked_at')
            ->select('p.*', 'permission.slug as permission_slug')
            ->orderByDesc('p.id')
            ->paginate(min(max((int) $request->input('per_page', 50), 1), 100));
        return $this->ok($data);
    }

    public function createDataScopePolicy(Request $request): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.data_scopes.manage');
        $tenantId = arna_tenant_id();
        abort_unless($tenantId !== null, 422, 'A tenant context is required.');

        $input = $request->validate([
            'permission_id' => ['required', 'integer', 'exists:permissions,id'],
            'subject_type' => ['required', Rule::in(['user', 'role'])],
            'subject_id' => ['required', 'integer'],
            'scope' => ['required', Rule::in(['own', 'assigned', 'department', 'tenant', 'organization'])],
            'effect' => ['sometimes', Rule::in(['allow', 'deny'])],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $permission = Permission::query()->findOrFail($input['permission_id']);
        abort_if($permission->tenant_id !== null && (int) $permission->tenant_id !== (int) $tenantId, 404);
        if ($input['subject_type'] === 'user') {
            $subject = User::query()->findOrFail($input['subject_id']);
            $this->assertTenantMember($subject, (int) $tenantId);
        } else {
            $role = Role::query()->whereKey($input['subject_id'])->where('is_active', true)->firstOrFail();
            abort_if($role->scope === 'tenant' && (int) $role->tenant_id !== (int) $tenantId, 404);
            abort_if($role->scope === 'application' && $permission->application_id !== null
                && (int) $permission->application_id !== (int) $role->application_id, 404);
        }

        $id = DB::transaction(function () use ($request, $input, $tenantId): int {
            $id = DB::table('access_data_scope_policies')->insertGetId([
                'permission_id' => $input['permission_id'],
                'tenant_id' => $tenantId,
                'subject_type' => $input['subject_type'],
                'subject_id' => $input['subject_id'],
                'scope' => $input['scope'],
                'effect' => $input['effect'] ?? 'allow',
                'reason' => $input['reason'],
                'expires_at' => $input['expires_at'] ?? null,
                'created_by' => $request->user()->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->recordAudit($request, 'data_scope.created', 'access_data_scope_policy', (string) $id,
                null, ['permission_id' => $input['permission_id'], 'subject_type' => $input['subject_type'],
                    'subject_id' => $input['subject_id'], 'scope' => $input['scope'], 'effect' => $input['effect'] ?? 'allow'],
                $input['reason'], null, $tenantId);
            return $id;
        });

        return $this->ok(['data_scope_policy_id' => $id], 201);
    }

    public function revokeDataScopePolicy(Request $request, int $policyId): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.data_scopes.manage');
        $tenantId = arna_tenant_id();
        abort_unless($tenantId !== null, 422, 'A tenant context is required.');
        $policy = DB::table('access_data_scope_policies')->where('id', $policyId)
            ->where('tenant_id', $tenantId)->whereNull('revoked_at')->first();
        abort_unless($policy, 404);
        $input = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        DB::transaction(function () use ($request, $policy, $input, $tenantId): void {
            DB::table('access_data_scope_policies')->where('id', $policy->id)->update([
                'revoked_at' => now(), 'revoked_by' => $request->user()->id, 'updated_at' => now(),
            ]);
            $this->recordAudit($request, 'data_scope.revoked', 'access_data_scope_policy', (string) $policy->id,
                ['scope' => $policy->scope, 'effect' => $policy->effect], ['revoked' => true],
                $input['reason'], null, $tenantId);
        });

        return $this->ok(['data_scope_policy_id' => $policyId, 'revoked' => true]);
    }

    public function audit(Request $request): JsonResponse
    {
        $this->ensurePermission($request, 'platform.access.audit.read');
        $tenantId = arna_tenant_id();
        $data = DB::table('access_control_audits')
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->when($request->filled('action'), fn ($query) => $query->where('action', $request->input('action')))
            ->when($request->filled('target_type'), fn ($query) => $query->where('target_type', $request->input('target_type')))
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->input('per_page', 50), 1), 100));

        return $this->ok($data);
    }

    private function isSuperAdmin(User $actor): bool
    {
        return app(AuthorizationService::class)->hasRole('super_admin', $actor, null);
    }

    private function ensurePermission(Request $request, string $permissionSlug): void
    {
        abort_unless(
            app(AuthorizationService::class)->hasPermission($permissionSlug, $request->user()),
            403,
            'The required access-control permission is not granted.',
        );
    }

    private function assertTenantMember(User $target, int $tenantId): void
    {
        abort_unless(DB::table('tenant_memberships')->where('user_id', $target->id)
            ->where('tenant_id', $tenantId)->where('status', 'active')->exists(), 404);
    }

    private function recordAudit(
        Request $request,
        string $action,
        string $targetType,
        string $targetId,
        ?array $before,
        ?array $after,
        ?string $reason,
        ?string $approvalReference = null,
        int|string|null $tenantId = null
    ): void {
        DB::table('access_control_audits')->insert([
            'actor_id' => $request->user()->id,
            'tenant_id' => $tenantId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'before_state' => $before ? json_encode($before, JSON_THROW_ON_ERROR) : null,
            'after_state' => $after ? json_encode($after, JSON_THROW_ON_ERROR) : null,
            'reason' => $reason,
            'approval_reference' => $approvalReference,
            'request_id' => $request->header('X-Request-ID'),
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 500),
            'created_at' => now(),
        ]);
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'private, no-store');
    }
}
