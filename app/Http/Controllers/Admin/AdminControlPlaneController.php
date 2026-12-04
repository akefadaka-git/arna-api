<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;

final class AdminControlPlaneController extends Controller
{
    private function pageSize(Request $request): int
    {
        $validated = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        return (int) ($validated['per_page'] ?? 25);
    }

    public function users(Request $request): JsonResponse
    {
        $filters = $request->validate(['search' => ['sometimes', 'string', 'max:120']]);
        $query = User::query()->with(['roles:id,slug,name_en,name_am', 'tenants:id,slug,name_en,name_am']);
        if ($search = trim((string) ($filters['search'] ?? ''))) {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $query->where(fn ($builder) => $builder
                ->where('email', 'like', $like)->orWhere('username', 'like', $like)
                ->orWhere('first_name_en', 'like', $like)->orWhere('first_name_am', 'like', $like)
                ->orWhere('father_name_en', 'like', $like)->orWhere('father_name_am', 'like', $like));
        }
        $users = $query->orderBy('id')->paginate($this->pageSize($request));
        $users->getCollection()->transform(static fn (User $user): array => [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'username' => $user->username, 'locale' => $user->locale, 'last_login_at' => $user->last_login_at,
            'tenants' => $user->tenants->map(static fn ($tenant): array => [
                'id' => $tenant->id, 'slug' => $tenant->slug, 'name' => $tenant->display_name,
            ])->values(),
            'roles' => $user->roles->pluck('slug')->values(),
        ]);
        return response()->json(['success' => true, 'data' => $users]);
    }

    public function roles(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'scope' => ['sometimes', 'in:global,tenant,application'],
            'tenant_id' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'string', 'max:120'],
        ]);
        $query = Role::query()->with('permissions:id,slug,name_en,name_am')
            ->when(isset($filters['scope']), fn ($q) => $q->where('scope', $filters['scope']))
            ->when(isset($filters['tenant_id']), fn ($q) => $q->where('tenant_id', $filters['tenant_id']))
            ->when(($filters['search'] ?? '') !== '', fn ($q) => $q->where(fn ($inner) =>
                $inner->where('slug', 'like', '%' . $filters['search'] . '%')
                    ->orWhere('name_en', 'like', '%' . $filters['search'] . '%')
                    ->orWhere('name_am', 'like', '%' . $filters['search'] . '%')));
        $roles = $query->orderBy('scope')->orderBy('slug')->paginate($this->pageSize($request));
        $roles->getCollection()->transform(static fn (Role $role): array => [
            'id' => $role->id, 'slug' => $role->slug, 'name' => $role->display_name,
            'scope' => $role->scope, 'tenant_id' => $role->tenant_id, 'application_id' => $role->application_id,
            'is_active' => $role->is_active, 'permissions' => $role->permissions->pluck('slug')->values(),
        ]);
        return response()->json(['success' => true, 'data' => $roles]);
    }

    public function permissions(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'scope' => ['sometimes', 'in:global,tenant,application'],
            'category' => ['sometimes', 'string', 'max:80'],
            'search' => ['sometimes', 'string', 'max:120'],
        ]);
        $query = Permission::query()
            ->when(isset($filters['scope']), fn ($q) => $q->where('scope', $filters['scope']))
            ->when(isset($filters['category']), fn ($q) => $q->where('category', $filters['category']))
            ->when(($filters['search'] ?? '') !== '', fn ($q) => $q->where(fn ($inner) =>
                $inner->where('slug', 'like', '%' . $filters['search'] . '%')
                    ->orWhere('name_en', 'like', '%' . $filters['search'] . '%')
                    ->orWhere('name_am', 'like', '%' . $filters['search'] . '%')));
        $permissions = $query->orderBy('category')->orderBy('slug')->paginate($this->pageSize($request));
        $permissions->getCollection()->transform(static fn (Permission $permission): array => [
            'id' => $permission->id, 'slug' => $permission->slug, 'name' => $permission->display_name,
            'category' => $permission->category, 'scope' => $permission->scope,
            'tenant_id' => $permission->tenant_id, 'application_id' => $permission->application_id,
            'is_active' => $permission->is_active, 'is_system' => $permission->is_system,
        ]);
        return response()->json(['success' => true, 'data' => $permissions]);
    }

    public function tenants(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', 'in:active,inactive'],
            'search' => ['sometimes', 'string', 'max:120'],
        ]);
        $query = Tenant::query()
            ->when(($filters['status'] ?? null) === 'active', fn ($q) => $q->where('is_active', true))
            ->when(($filters['status'] ?? null) === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when(($filters['search'] ?? '') !== '', fn ($q) => $q->where(fn ($inner) =>
                $inner->where('slug', 'like', '%' . $filters['search'] . '%')
                    ->orWhere('name_en', 'like', '%' . $filters['search'] . '%')
                    ->orWhere('name_am', 'like', '%' . $filters['search'] . '%')));
        $tenants = $query->withCount(['memberships as active_memberships_count' => fn ($q) =>
            $q->where('status', TenantMembership::STATUS_ACTIVE)])
            ->orderBy('slug')->paginate($this->pageSize($request));
        $tenants->getCollection()->transform(static fn (Tenant $tenant): array => [
            'id' => $tenant->id, 'slug' => $tenant->slug, 'name' => $tenant->display_name,
            'domain' => $tenant->domain, 'is_active' => $tenant->is_active,
            'active_memberships_count' => $tenant->active_memberships_count,
        ]);
        return response()->json(['success' => true, 'data' => $tenants]);
    }

    public function memberships(Request $request, Tenant $tenant): JsonResponse
    {
        $filters = $request->validate(['status' => ['sometimes', 'in:active,suspended,revoked']]);
        $memberships = TenantMembership::query()->where('tenant_id', $tenant->id)
            ->with(['user:id,email,username,first_name_en,first_name_am,father_name_en,father_name_am'])
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->orderBy('user_id')->paginate($this->pageSize($request));
        $memberships->getCollection()->transform(static fn (TenantMembership $membership): array => [
            'tenant_id' => $membership->tenant_id, 'user_id' => $membership->user_id,
            'name' => $membership->user?->name, 'email' => $membership->user?->email,
            'status' => $membership->status, 'joined_at' => $membership->joined_at,
        ]);
        return response()->json(['success' => true, 'data' => [
            'tenant' => ['id' => $tenant->id, 'slug' => $tenant->slug, 'name' => $tenant->display_name],
            'memberships' => $memberships,
        ]]);
    }
}