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
use MaaleArna\Arna\Core\Authorization\Policies\AccessControlPolicy;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

final class AccessControlManagementController extends Controller
{
    public function updateApplication(Request $request, int $applicationId): JsonResponse
    {
        $this->ensurePolicy($request, 'platform.access.applications.manage');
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
        $this->ensurePolicy($request, 'platform.access.permissions.read');
        $tenantId = arna_tenant_id();
        $data = Permission::query()
            ->when($tenantId === null, fn ($query) => $query->whereNull('tenant_id'),
                fn ($query) => $query->where(fn ($scope) => $scope->whereNull('tenant_id')
                    ->orWhere('tenant_id', $tenantId)))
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
        $this->ensurePolicy($request, 'platform.access.roles.read');
        $tenantId = arna_tenant_id();
        $data = Role::query()->withCount(['permissions', 'users'])
            ->when($tenantId === null,
                fn ($query) => $query->whereNull('tenant_id')->whereIn('scope', ['platform', 'application']),
                fn ($query) => $query->where(fn ($scope) => $scope
                    ->where(fn ($global) => $global->whereNull('tenant_id')
                        ->whereIn('scope', ['platform', 'application']))
                    ->orWhere(fn ($tenant) => $tenant->where('scope', 'tenant')
                        ->where('tenant_id', $tenantId))))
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
        $this->ensurePolicy($request, 'platform.access.roles.manage');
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
        abort_if($tenantId !== null && $scope !== 'tenant', 403,
            'Tenant administrators may create only tenant-scoped roles.');
        abort_if($tenantId === null && $scope === 'tenant', 422,
            'Tenant-scoped roles require a tenant context.');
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
        $this->ensurePolicy($request, 'platform.access.roles.manage');
        $input = $request->validate([
            'permission_ids' => ['required', 'array', 'max:500'],
            'permission_ids.*' => ['integer', 'distinct', 'exists:permissions,id'],
            'reason' => ['required', 'string', 'max:1000'],
            'approval_reference' => ['nullable', 'string', 'max:150'],
        ]);

        $tenantId = arna_tenant_id();
        $roleQuery = Role::query()->whereKey($roleId);
        if ($tenantId !== null) {
            $roleQuery->where('scope', 'tenant')->where('tenant_id', $tenantId);
        }
        $role = $roleQuery->firstOrFail();
        $before = $role->permissions()->pluck('permissions.id')->map(fn ($id) => (int) $id)->all();
        $permissions = Permission::query()->whereIn('id', $input['permission_ids'])->get();

        abort_if($permissions->count() !== count($input['permission_ids']), 422);
        abort_if($permissions->contains(fn (Permission $permission): bool => !$permission->is_active), 422,
            'Inactive permissions cannot be assigned.');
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
        $this->ensurePolicy($request, 'platform.access.assignments.manage');
        $input = $request->validate([
            'role_ids' => ['required', 'array', 'min:1', 'max:50'],
            'role_ids.*' => ['integer', 'distinct', 'exists:roles,id'],
            // Platform administrators are application-scoped. A single
            // role assignment may therefore produce one lifecycle record
            // per explicitly selected application.
            'application_ids' => ['nullable', 'array', 'min:1', 'max:50'],
            'application_ids.*' => ['integer', 'distinct', 'exists:platform_applications,id'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'scope_type' => ['nullable', Rule::in(['platform', 'tenant', 'application', 'department', 'financial_entity', 'hr_unit', 'governance_body', 'position', 'committee'])],
            'department_id' => ['nullable', 'integer'],
            'financial_entity_id' => ['nullable', 'integer'],
            'financial_account_id' => ['nullable', 'integer'],
            'financial_period_id' => ['nullable', 'integer'],
            'hr_unit_id' => ['nullable', 'integer'],
            'governance_body_id' => ['nullable', 'integer'],
            'position_id' => ['nullable', 'integer'],
            'committee_id' => ['nullable', 'integer'],
            'mandate' => ['nullable', 'array'],
            'reason' => ['required', 'string', 'max:1000'],
            'approval_reference' => ['nullable', 'string', 'max:150'],
        ]);

        $target = User::query()->findOrFail($userId);
        $tenantId = arna_tenant_id();
        $roles = Role::query()->whereIn('id', $input['role_ids'])->where('is_active', true)
            ->where(function ($query) use ($tenantId): void {
                if ($tenantId === null) {
                    $query->whereIn('scope', ['platform', 'application']);
                } else {
                    $query->where('scope', 'tenant')->where('tenant_id', $tenantId);
                }
            })->where(function ($query): void {
                $query->where('scope', '!=', 'application')
                    ->orWhereHas('application', fn ($app) => $app->where('is_active', true));
            })->get();
        abort_if($roles->count() !== count($input['role_ids']), 422, 'One or more roles are unavailable.');

        $applicationIds = array_values(array_unique(array_map('intval', $input['application_ids'] ?? [])));
        $hasPlatformAdmin = $roles->contains(static fn (Role $role): bool => $role->slug === 'platform_admin');
        if ($hasPlatformAdmin) {
            abort_if($applicationIds === [], 422, 'Platform administrator assignments require explicit application_ids.');
            $activeApplicationIds = \MaaleArna\Arna\Core\Authorization\Models\PlatformApplication::query()
                ->whereIn('id', $applicationIds)
                ->where('is_active', true)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            abort_if(count($activeApplicationIds) !== count($applicationIds), 422,
                'One or more selected applications are inactive or unavailable.');
        } else {
            abort_if($applicationIds !== [], 422, 'application_ids may only be supplied for platform_admin assignments.');
        }

        if ($tenantId !== null) {
            $this->assertTenantMember($target, (int) $tenantId);
        }

        $assignments = DB::transaction(function () use ($request, $target, $roles, $input, $tenantId, $applicationIds): array {
            $service = app(\MaaleArna\Arna\Core\Authorization\Services\RoleAssignmentLifecycleService::class);
            $assignmentInput = $input;
            unset($assignmentInput['application_ids']);
            $created = [];

            foreach ($roles as $role) {
                if ($role->slug === 'platform_admin') {
                    foreach ($applicationIds as $applicationId) {
                        $created[] = $service->assign($target, $role, [
                            ...$assignmentInput,
                            'tenant_id' => null,
                            'application_id' => $applicationId,
                            'scope_type' => 'application',
                            'status' => 'active',
                            'assigned_by' => $request->user()->id,
                        ], $request->user());
                    }
                    continue;
                }

                $scopeType = $role->slug === 'super_admin'
                    ? 'platform'
                    : ($input['scope_type'] ?? match ($role->slug) {
                        'manager' => 'department',
                        'finance_manager', 'cashier' => 'financial_entity',
                        'hr_manager' => 'hr_unit',
                        'committee' => 'committee',
                        default => $role->scope,
                    });
                $assignmentTenantId = $role->slug === 'super_admin'
                    ? null
                    : ($tenantId ?? $role->tenant_id ?? $target->default_tenant_id);

                $created[] = $service->assign($target, $role, [
                    ...$assignmentInput,
                    'tenant_id' => $assignmentTenantId,
                    'application_id' => $role->application_id,
                    'scope_type' => $scopeType,
                    'status' => 'active',
                    'assigned_by' => $request->user()->id,
                ], $request->user());
            }

            $auditTenantId = $roles->contains(
                static fn (Role $role): bool => !in_array($role->slug, ['super_admin', 'platform_admin'], true)
            ) ? $tenantId : null;
            $this->recordAudit($request, 'user.roles.assigned', 'user', (string) $target->id,
                null, [
                    'assignment_ids' => array_map(static fn ($assignment) => $assignment->id, $created),
                    'role_ids' => $roles->modelKeys(),
                    'application_ids' => $applicationIds,
                    'tenant_id' => $auditTenantId,
                ],
                $input['reason'], $input['approval_reference'] ?? null, $auditTenantId);

            return $created;
        });

        return $this->ok([
            'user_id' => $target->id,
            'role_ids' => $roles->modelKeys(),
            'assignment_ids' => array_map(static fn ($assignment) => $assignment->id, $assignments),
        ], 201);
    }

    public function createOverride(Request $request, int $userId): JsonResponse
    {
        $this->ensurePolicy($request, 'platform.access.overrides.manage');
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

        $permissionQuery = Permission::query()->whereKey($input['permission_id'])->where('is_active', true);
        if ($tenantId !== null) {
            $permissionQuery->where(fn ($scope) => $scope->whereNull('tenant_id')
                ->orWhere('tenant_id', $tenantId));
        }
        $permission = $permissionQuery->firstOrFail();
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
        $this->ensurePolicy($request, 'platform.access.overrides.manage');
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
        $this->ensurePolicy($request, 'platform.access.assignments.read');
        $target = User::query()->findOrFail($userId);
        $tenantId = arna_tenant_id();
        if ($tenantId !== null) {
            $this->assertTenantMember($target, (int) $tenantId);
        }

        $roles = DB::table('user_has_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_id', $target->id)->whereNull('ur.revoked_at')
            ->when($tenantId === null, fn ($query) => $query->whereNull('ur.tenant_id'),
                fn ($query) => $query->where('ur.tenant_id', $tenantId))
            ->select('r.id', 'r.slug', 'r.name_am', 'r.name_en', 'r.application_id', 'ur.starts_at', 'ur.expires_at', 'ur.tenant_id')
            ->get();

        $overrides = DB::table('user_permission_overrides as o')
            ->join('permissions as p', 'p.id', '=', 'o.permission_id')
            ->where('o.user_id', $target->id)->whereNull('o.revoked_at')
            ->when($tenantId === null, fn ($q) => $q->whereNull('o.tenant_id'),
                fn ($q) => $q->where('o.tenant_id', $tenantId))
            ->where(fn ($q) => $q->whereNull('o.starts_at')->orWhere('o.starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('o.expires_at')->orWhere('o.expires_at', '>', now()))
            ->select('o.id', 'p.slug', 'o.effect', 'o.reason', 'o.starts_at', 'o.expires_at', 'o.tenant_id')
            ->get();

        $effective = Permission::query()->where('is_active', true)
            ->when($tenantId === null, fn ($query) => $query->whereNull('tenant_id'),
                fn ($query) => $query->where(fn ($scope) => $scope->whereNull('tenant_id')
                    ->orWhere('tenant_id', $tenantId)))
            ->get()->filter(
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
        $this->ensurePolicy($request, 'platform.access.permissions.manage');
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
        $this->ensurePolicy($request, 'platform.access.roles.manage');
        $tenantId = arna_tenant_id();
        $roleQuery = Role::query()->whereKey($roleId);
        if ($tenantId !== null) {
            $roleQuery->where('scope', 'tenant')->where('tenant_id', $tenantId);
        }
        $role = $roleQuery->firstOrFail();
        abort_if(in_array($role->slug, ['super_admin', 'platform_admin'], true), 403,
            'Protected platform roles cannot be edited through this endpoint.');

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

    public function revokeRoleAssignment(Request $request, int $userId, int $roleId): JsonResponse
    {
        $this->ensurePolicy($request, 'platform.access.assignments.manage');
        $target = User::query()->findOrFail($userId);
        $tenantId = arna_tenant_id();
        if ($tenantId !== null) {
            $this->assertTenantMember($target, (int) $tenantId);
        }
        $input = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $role = Role::query()->findOrFail($roleId);
        $assignment = UserRoleAssignment::query()
            ->where('user_id', $target->id)->where('role_id', $role->id)
            ->whereNull('revoked_at')
            ->when($tenantId === null, fn ($q) => $q->whereNull('tenant_id'), fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderByDesc('id')->firstOrFail();

        DB::transaction(function () use ($request, $target, $assignment, $input, $tenantId): void {
            app(\MaaleArna\Arna\Core\Authorization\Services\RoleAssignmentLifecycleService::class)
                ->revoke($assignment, $request->user(), $input['reason']);
            $this->recordAudit($request, 'user.role.revoked', 'user', (string) $target->id,
                ['assignment_id' => $assignment->id, 'role_id' => $assignment->role_id],
                ['revoked' => true], $input['reason'], null, $tenantId);
        });

        return $this->ok(['user_id' => $target->id, 'role_id' => $roleId, 'assignment_id' => $assignment->id, 'revoked' => true]);
    }

    public function dataScopePolicies(Request $request): JsonResponse
    {
        $this->ensurePolicy($request, 'platform.access.read');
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
        $this->ensurePolicy($request, 'platform.access.assignments.manage');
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
        $this->ensurePolicy($request, 'platform.access.assignments.manage');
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
        $this->ensurePolicy($request, 'platform.access.audit.read');
        $tenantId = arna_tenant_id();
        $data = DB::table('access_control_audits')
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->when($request->filled('action'), fn ($query) => $query->where('action', $request->input('action')))
            ->when($request->filled('target_type'), fn ($query) => $query->where('target_type', $request->input('target_type')))
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->input('per_page', 50), 1), 100));

        return $this->ok($data);
    }

    private function ensurePolicy(Request $request, string $permission): void
    {
        $policy = app(AccessControlPolicy::class);
        $allowed = str_ends_with($permission, '.read')
            ? $policy->view($request->user(), $permission)
            : $policy->manage($request->user(), $permission);

        abort_unless($allowed, 403, 'You are not authorized to manage access control.');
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
