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
use MaaleArna\Arna\Core\Authorization\Policies\AccessControlPolicy;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

final class AccessControlManagementController extends Controller
{
    public function permissions(Request $request): JsonResponse
    {
        $this->ensurePolicy($request, 'view');
        $data = Permission::query()
            ->when($request->string('search')->isNotEmpty(), function ($query) use ($request): void {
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
        $this->ensurePolicy($request, 'view');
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
        $this->ensurePolicy($request, 'manage');
        $input = $request->validate([
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9][a-z0-9._-]*$/', 'unique:roles,slug'],
            'name_am' => ['nullable', 'string', 'max:150'],
            'name_en' => ['required', 'string', 'max:150'],
            'description_am' => ['nullable', 'string', 'max:255'],
            'description_en' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $role = DB::transaction(function () use ($input, $request): Role {
            $role = Role::query()->create([
                'slug' => $input['slug'],
                'name_am' => $input['name_am'] ?? null,
                'name_en' => $input['name_en'],
                'description_am' => $input['description_am'] ?? null,
                'description_en' => $input['description_en'] ?? null,
                'scope' => 'platform',
                'is_active' => true,
            ]);
            $this->audit($request, 'role.created', 'role', (string) $role->id, null, $role->only([
                'slug', 'name_am', 'name_en', 'scope', 'is_active',
            ]), $input['reason']);
            return $role;
        });

        return $this->ok($role, 201);
    }

    public function updateRolePermissions(Request $request, int $roleId): JsonResponse
    {
        $this->ensurePolicy($request, 'manage');
        $input = $request->validate([
            'permission_ids' => ['required', 'array', 'max:500'],
            'permission_ids.*' => ['integer', 'distinct', 'exists:permissions,id'],
            'reason' => ['required', 'string', 'max:1000'],
            'approval_reference' => ['nullable', 'string', 'max:150'],
        ]);

        $role = Role::query()->findOrFail($roleId);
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
            $this->audit($request, 'role.permissions.updated', 'role', (string) $role->id,
                ['permission_ids' => $before],
                ['permission_ids' => array_values(array_map('intval', $input['permission_ids']))],
                $input['reason'], $input['approval_reference'] ?? null);
        });

        return $this->ok(['role_id' => $role->id, 'permission_ids' => $input['permission_ids']]);
    }

    public function assignRoles(Request $request, int $userId): JsonResponse
    {
        $this->ensurePolicy($request, 'manage');
        $input = $request->validate([
            'role_ids' => ['required', 'array', 'min:1', 'max:50'],
            'role_ids.*' => ['integer', 'distinct', 'exists:roles,id'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'reason' => ['required', 'string', 'max:1000'],
            'approval_reference' => ['nullable', 'string', 'max:150'],
        ]);

        $target = User::query()->findOrFail($userId);
        $roles = Role::query()->whereIn('id', $input['role_ids'])->where('is_active', true)
            ->where(function ($query) use ($tenantId): void {
                $query->where('scope', 'platform');
                if ($tenantId !== null) {
                    $query->orWhere(fn ($tenant) => $tenant->where('scope', 'tenant')->where('tenant_id', $tenantId));
                }
            })->get();
        abort_if($roles->count() !== count($input['role_ids']), 422, 'One or more roles are unavailable.');

        $tenantId = arna_tenant_id();
        if ($tenantId !== null) {
            $this->assertTenantMember($target, (int) $tenantId);
        }

        DB::transaction(function () use ($request, $target, $roles, $input, $tenantId): void {
            foreach ($roles as $role) {
                DB::table('user_has_roles')->updateOrInsert(
                    ['user_id' => $target->id, 'role_id' => $role->id],
                    [
                        'tenant_id' => $tenantId,
                        'assigned_at' => now(),
                        'assigned_by' => $request->user()->id,
                        'starts_at' => $input['starts_at'] ?? null,
                        'expires_at' => $input['expires_at'] ?? null,
                        'revoked_at' => null,
                        'revoked_by' => null,
                        'reason' => $input['reason'],
                        'approval_reference' => $input['approval_reference'] ?? null,
                    ],
                );
            }
            $this->audit($request, 'user.roles.assigned', 'user', (string) $target->id,
                null, ['role_ids' => $roles->modelKeys(), 'tenant_id' => $tenantId],
                $input['reason'], $input['approval_reference'] ?? null, $tenantId);
        });

        app(AuthorizationService::class)->clearUserCache($target);
        return $this->ok(['user_id' => $target->id, 'role_ids' => $roles->modelKeys()]);
    }

    public function createOverride(Request $request, int $userId): JsonResponse
    {
        $this->ensurePolicy($request, 'manage');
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
            $this->audit($request, 'user.permission.override.created', 'user_permission_override', (string) $id,
                null, ['user_id' => $target->id, 'permission_id' => $permission->id, 'effect' => $input['effect']],
                $input['reason'], $input['approval_reference'] ?? null, $tenantId);
            return $id;
        });

        app(AuthorizationService::class)->clearUserCache($target);
        return $this->ok(['override_id' => $id], 201);
    }

    public function revokeOverride(Request $request, int $overrideId): JsonResponse
    {
        $this->ensurePolicy($request, 'manage');
        $override = DB::table('user_permission_overrides')->where('id', $overrideId)->whereNull('revoked_at')->first();
        abort_unless($override, 404);
        $tenantId = arna_tenant_id();
        abort_if($tenantId !== null && $override->tenant_id !== null && (int) $override->tenant_id !== (int) $tenantId, 404);

        $input = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        DB::transaction(function () use ($request, $override, $input): void {
            DB::table('user_permission_overrides')->where('id', $override->id)->update([
                'revoked_at' => now(), 'revoked_by' => $request->user()->id, 'updated_at' => now(),
            ]);
            $this->audit($request, 'user.permission.override.revoked', 'user_permission_override',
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
        $this->ensurePolicy($request, 'view');
        $target = User::query()->findOrFail($userId);
        $tenantId = arna_tenant_id();
        if ($tenantId !== null) {
            $this->assertTenantMember($target, (int) $tenantId);
        }

        $roles = DB::table('user_has_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_id', $target->id)->whereNull('ur.revoked_at')
            ->select('r.id', 'r.slug', 'r.name_am', 'r.name_en', 'ur.starts_at', 'ur.expires_at', 'ur.tenant_id')
            ->get();

        $overrides = DB::table('user_permission_overrides as o')
            ->join('permissions as p', 'p.id', '=', 'o.permission_id')
            ->where('o.user_id', $target->id)->whereNull('o.revoked_at')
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

    private function ensurePolicy(Request $request, string $ability): void
    {
        $policy = app(AccessControlPolicy::class);
        $allowed = $ability === 'manage'
            ? $policy->manage($request->user())
            : $policy->view($request->user());

        abort_unless($allowed, 403, 'You are not authorized to manage access control.');
    }

    private function assertTenantMember(User $target, int $tenantId): void
    {
        abort_unless(DB::table('tenant_memberships')->where('user_id', $target->id)
            ->where('tenant_id', $tenantId)->where('status', 'active')->exists(), 404);
    }

    private function audit(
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
