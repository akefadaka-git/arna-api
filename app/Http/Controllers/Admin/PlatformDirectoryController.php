<?php

declare(strict_types=1);

namespace App\\Http\\Controllers\\Admin;

use App\\Http\\Controllers\\Controller;
use Illuminate\\Database\\Eloquent\\Builder;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Validation\\Rule;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\Permission;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\Role;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\TenantMembership;

final class PlatformDirectoryController extends Controller
{
    public function users(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['all', 'active', 'inactive'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = User::query()
            ->select([
                'id', 'first_name_am', 'first_name_en', 'father_name_am', 'father_name_en',
                'grandfather_name_am', 'grandfather_name_en', 'username', 'email',
                'is_active', 'last_login_at', 'created_at',
            ])
            ->withCount([
                'memberships as membership_count',
                'memberships as active_memberships_count' => static fn (Builder $memberships) =>
                    $memberships->where('status', TenantMembership::STATUS_ACTIVE),
                'roles as role_count',
            ])
            ->when(($filters['status'] ?? 'all') !== 'all', static function (Builder $users) use ($filters): void {
                $users->where('is_active', ($filters['status'] ?? '') === 'active');
            })
            ->when(!empty($filters['search']), static function (Builder $users) use ($filters): void {
                $term = '%' . trim((string) $filters['search']) . '%';
                $users->where(static function (Builder $search) use ($term): void {
                    $search->where('first_name_am', 'like', $term)
                        ->orWhere('first_name_en', 'like', $term)
                        ->orWhere('father_name_am', 'like', $term)
                        ->orWhere('father_name_en', 'like', $term)
                        ->orWhere('grandfather_name_am', 'like', $term)
                        ->orWhere('grandfather_name_en', 'like', $term)
                        ->orWhere('username', 'like', $term)
                        ->orWhere('email', 'like', $term);
                });
            })
            ->orderBy('id');

        return $this->paginated($query, $request, $filters['per_page'] ?? 25);
    }

    public function tenants(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['all', 'active', 'inactive'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Tenant::query()
            ->select(['id', 'name_am', 'name_en', 'slug', 'domain', 'is_active', 'created_at'])
            ->withCount([
                'memberships as membership_count',
                'memberships as active_memberships_count' => static fn (Builder $memberships) =>
                    $memberships->where('status', TenantMembership::STATUS_ACTIVE),
            ])
            ->when(($filters['status'] ?? 'all') !== 'all', static function (Builder $tenants) use ($filters): void {
                $tenants->where('is_active', ($filters['status'] ?? '') === 'active');
            })
            ->when(!empty($filters['search']), static function (Builder $tenants) use ($filters): void {
                $term = '%' . trim((string) $filters['search']) . '%';
                $tenants->where(static fn (Builder $search) => $search
                    ->where('name_am', 'like', $term)
                    ->orWhere('name_en', 'like', $term)
                    ->orWhere('slug', 'like', $term)
                    ->orWhere('domain', 'like', $term));
            })
            ->orderBy('id');

        return $this->paginated($query, $request, $filters['per_page'] ?? 25);
    }

    public function roles(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Role::query()
            ->select(['id', 'slug', 'name_am', 'name_en', 'scope', 'tenant_id', 'application_id', 'is_active'])
            ->whereNull('tenant_id')
            ->whereIn('scope', ['platform', 'application'])
            ->withCount(['permissions', 'users'])
            ->when(!empty($filters['search']), static function (Builder $roles) use ($filters): void {
                $term = '%' . trim((string) $filters['search']) . '%';
                $roles->where(static fn (Builder $search) => $search
                    ->where('slug', 'like', $term)
                    ->orWhere('name_am', 'like', $term)
                    ->orWhere('name_en', 'like', $term));
            })
            ->orderBy('scope')
            ->orderBy('slug');

        return $this->paginated($query, $request, $filters['per_page'] ?? 50);
    }

    public function permissions(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'category' => ['sometimes', 'nullable', 'string', 'max:80'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Permission::query()
            ->select(['id', 'slug', 'name_am', 'name_en', 'category', 'scope', 'tenant_id', 'is_system'])
            ->whereNull('tenant_id')
            ->whereIn('scope', ['global', 'application'])
            ->when(!empty($filters['category']), static fn (Builder $permissions) =>
                $permissions->where('category', $filters['category']))
            ->when(!empty($filters['search']), static function (Builder $permissions) use ($filters): void {
                $term = '%' . trim((string) $filters['search']) . '%';
                $permissions->where(static fn (Builder $search) => $search
                    ->where('slug', 'like', $term)
                    ->orWhere('name_am', 'like', $term)
                    ->orWhere('name_en', 'like', $term));
            })
            ->orderBy('category')
            ->orderBy('slug');

        return $this->paginated($query, $request, $filters['per_page'] ?? 50);
    }

    /**
     * @param Builder<\\Illuminate\\Database\\Eloquent\\Model> $query
     */
    private function paginated(Builder $query, Request $request, int $perPage): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $query->paginate($perPage)->appends($request->query()),
        ])->header('Cache-Control', 'private, no-store');
    }
}
