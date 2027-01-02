<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;

/**
 * Returns active, frontend-ready applications accessible to the current user.
 * Tenant membership is enforced by route middleware; access includes direct
 * and role-derived permissions. The response is the launcher API envelope.
 */
final class ApplicationController extends Controller
{
    /** Returns the user's authorized launcher catalog. */
    public function index(Request $request): JsonResponse
    {

        $user = $request->user();
        $tenantId = app(TenantContextService::class)->getTenantId();

        // Resolve only direct grants valid in this tenant plus active global
        // or current-tenant roles. Never use the unfiltered roles relation:
        // a role assigned in another tenant must not leak platform entry.
        $directPermissions = $user->permissions()
            ->where('permissions.is_active', true)
            ->whereNull('permissions.deleted_at')
            ->where(function ($query) use ($tenantId): void {
                $query->whereNull('permissions.tenant_id');
                if ($tenantId !== null) {
                    $query->orWhere('permissions.tenant_id', $tenantId);
                }
            })
            ->get();

        $roles = $user->roles()
            ->where('roles.is_active', true)
            ->whereNull('roles.deleted_at')
            ->where(function ($query) use ($tenantId): void {
                $query->where(function ($global): void {
                    $global->whereNull('roles.tenant_id')
                        ->where('roles.scope', '!=', 'tenant');
                });
                if ($tenantId !== null) {
                    $query->orWhere('roles.tenant_id', $tenantId);
                }
            })
            ->with(['permissions' => static function ($query): void {
                $query->where('permissions.is_active', true)
                    ->whereNull('permissions.deleted_at');
            }])
            ->get();

        $canDiscoverCatalogue = $this->hasEffectivePermission(
            'platform.catalogue.discover',
            null,
            $tenantId,
            $directPermissions,
            $roles,
        );

        $applications = PlatformApplication::query()
            ->orderBy('display_order')
            ->get();

        $catalogue = $applications
            ->map(function (PlatformApplication $application) use ($tenantId, $directPermissions, $roles): array {
                $canAccess = (bool) $application->is_active
                    && (bool) $application->is_frontend_ready
                    && $this->hasEffectivePermission(
                        'app.' . $application->slug . '.access',
                        $application,
                        $tenantId,
                        $directPermissions,
                        $roles,
                    );

                return [
                    'slug'              => $application->slug,
                    'name_am'           => $application->name_am,
                    'name_en'           => $application->name_en,
                    'description_am'    => $application->description_am,
                    'description_en'    => $application->description_en,
                    'domain'            => $application->domain,
                    'is_active'         => (bool) $application->is_active,
                    'is_frontend_ready' => (bool) $application->is_frontend_ready,
                    'icon_key'          => $application->icon_key,
                    'category'          => $application->category,
                    'display_order'     => (int) $application->display_order,
                    'can_access'        => $canAccess,
                ];
            })
            ->filter(static fn (array $application): bool => $canDiscoverCatalogue || $application['can_access'])
            ->values();

        return response()->json([
            'success' => true,
            'data'    => $catalogue->all(),
        ]);
    }

    /**
     * Resolve a permission only from active direct grants or active roles
     * belonging to the current tenant/global scope. Tenant and application
     * scoped permissions are checked against server-resolved context.
     *
     * @param Collection<int, Permission> $directPermissions
     * @param Collection<int, Role> $roles
     */
    private function hasEffectivePermission(
        string $slug,
        ?PlatformApplication $application,
        int|string|null $tenantId,
        Collection $directPermissions,
        Collection $roles,
    ): bool {
        $permissionMatches = static function (Permission $permission) use ($slug, $application, $tenantId): bool {
            if ($permission->slug !== $slug) {
                return false;
            }

            if ($permission->tenant_id !== null
                && ($tenantId === null || (int) $permission->tenant_id !== (int) $tenantId)) {
                return false;
            }

            if ($permission->scope === 'tenant' && $tenantId === null) {
                return false;
            }

            if ($permission->scope === 'application' && $application === null) {
                return false;
            }

            return $permission->application_id === null
                || ($application !== null && (int) $permission->application_id === (int) $application->id);
        };

        if ($directPermissions->contains($permissionMatches)) {
            return true;
        }

        return $roles->contains(static function (Role $role) use ($application, $permissionMatches): bool {
            if ($role->application_id !== null
                && ($application === null || (int) $role->application_id !== (int) $application->id)) {
                return false;
            }

            return $role->permissions->contains($permissionMatches);
        });
    }
}