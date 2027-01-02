<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use MaaleArna\Arna\Core\Tenancy\Services\TenantAccessManagementService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantMembershipService;

final class TenantAccessManagementController extends Controller
{
    public function __construct(
        private readonly TenantAccessManagementService $service,
        private readonly TenantContextService $tenantContext,
        private readonly TenantMembershipService $memberships,
    ) {}

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    public function groups(): JsonResponse
    {
        return $this->ok($this->service->groups());
    }

    public function showGroup(int $group): JsonResponse
    {
        return $this->ok($this->service->showGroup($group));
    }

    public function storeGroup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'description' => ['nullable', 'string', 'max:5000'],
        ]);

        return $this->ok($this->service->createGroup($data, (int) $request->user()->id), 201);
    }

    public function updateGroup(Request $request, int $group): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'slug' => ['sometimes', 'required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return $this->ok($this->service->updateGroup($group, $data));
    }

    public function addMember(Request $request, int $group): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'min:1'],
        ]);

        return $this->ok($this->service->addMember($group, (int) $data['user_id'], (int) $request->user()->id), 201);
    }

    public function removeMember(Request $request, int $group, int $user): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->service->revokeMember($group, $user, (int) $request->user()->id, $data['reason'] ?? null);

        return $this->ok(['revoked' => true]);
    }

    public function addGroupRole(Request $request, int $group): JsonResponse
    {
        $data = $request->validate([
            'role_id' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        return $this->ok($this->service->assignGroupRole($group, (int) $data['role_id'], (int) $request->user()->id, $data), 201);
    }

    public function revokeGroupRole(Request $request, int $assignment): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->service->revokeGroupRole($assignment, (int) $request->user()->id, $data['reason'] ?? null);

        return $this->ok(['revoked' => true]);
    }

    public function addGroupPermission(Request $request, int $group): JsonResponse
    {
        $data = $request->validate([
            'permission_id' => ['required', 'integer', 'min:1'],
            'scope_type' => ['nullable', 'string', 'in:tenant'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        return $this->ok($this->service->assignPermission('group', $group, (int) $data['permission_id'], (int) $request->user()->id, $data), 201);
    }

    public function memberships(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', 'in:all,active,suspended,revoked'],
        ]);

        return $this->ok($this->service->memberships($data['search'] ?? null, $data['status'] ?? 'all'));
    }

    public function users(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return $this->ok($this->service->users($data['search'] ?? null));
    }

    public function showUser(int $user): JsonResponse
    {
        return $this->ok($this->service->user($user));
    }

    public function assignments(int $user): JsonResponse
    {
        return $this->ok($this->service->assignments($user));
    }

    public function addUserRole(Request $request, int $user): JsonResponse
    {
        $data = $request->validate([
            'role_id' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        return $this->ok($this->service->assignUserRole($user, (int) $data['role_id'], (int) $request->user()->id, $data), 201);
    }

    public function revokeUserRoleAssignment(Request $request, int $user, int $assignment): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $this->service->revokeUserRoleAssignment($user, $assignment, (int) $request->user()->id, $data['reason']);

        return $this->ok(['revoked' => true]);
    }

    public function revokeUserPermissionAssignment(Request $request, int $user, int $assignment): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $this->service->revokeUserPermissionAssignment($user, $assignment, (int) $request->user()->id, $data['reason']);

        return $this->ok(['revoked' => true]);
    }

    public function addUserPermission(Request $request, int $user): JsonResponse
    {
        $data = $request->validate([
            'permission_id' => ['required', 'integer', 'min:1'],
            'scope_type' => ['nullable', 'string', 'in:tenant'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        return $this->ok($this->service->assignPermission('user', $user, (int) $data['permission_id'], (int) $request->user()->id, $data), 201);
    }

    public function policyRole(Request $request): JsonResponse
    {
        $data = $request->validate([
            'role_id' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        return $this->ok($this->service->assignPolicy('role', (int) $data['role_id'], (int) $request->user()->id, $data), 201);
    }

    public function policyPermission(Request $request): JsonResponse
    {
        $data = $request->validate([
            'permission_id' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        return $this->ok($this->service->assignPolicy('permission', (int) $data['permission_id'], (int) $request->user()->id, $data), 201);
    }

    public function roles(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return $this->ok($this->service->roles($data['search'] ?? null));
    }

    public function showRole(int $role): JsonResponse
    {
        return $this->ok($this->service->roleDetail($role));
    }

    public function storeRole(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name_en' => ['required', 'string', 'max:150'],
            'name_am' => ['nullable', 'string', 'max:150'],
            'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('roles', 'slug')],
            'description_en' => ['nullable', 'string', 'max:2000'],
            'description_am' => ['nullable', 'string', 'max:2000'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        return $this->ok($this->service->createRole($data, (int) $request->user()->id), 201);
    }

    public function updateRole(Request $request, int $role): JsonResponse
    {
        $data = $request->validate([
            'name_en' => ['sometimes', 'required', 'string', 'max:150'],
            'name_am' => ['sometimes', 'nullable', 'string', 'max:150'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'description_am' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        return $this->ok($this->service->updateRole($role, $data, (int) $request->user()->id));
    }

    public function syncRolePermissions(Request $request, int $role): JsonResponse
    {
        $data = $request->validate([
            'permission_ids' => ['present', 'array', 'max:500'],
            'permission_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        return $this->ok($this->service->syncRolePermissions(
            $role,
            $data['permission_ids'],
            (int) $request->user()->id,
            $data['reason'],
        ));
    }

    public function effectiveAccess(int $user): JsonResponse
    {
        return $this->ok($this->service->effectiveAccess($user));
    }

    private function transitionMembership(Request $request, int $user, string $transition): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $tenantId = (int) $this->tenantContext->requireTenant()->id;
        $actorId = (int) $request->user()->id;
        $reason = $data['reason'];

        switch ($transition) {
            case 'suspend':
                $this->memberships->suspend($tenantId, $user, $actorId, $reason);
                break;
            case 'reactivate':
                $this->memberships->reactivate($tenantId, $user, $actorId, $reason);
                break;
            case 'revoke':
                $this->memberships->revoke($tenantId, $user, $actorId, $reason);
                break;
            default:
                abort(404);
        }

        return $this->ok(['user_id' => $user, 'status' => $transition === 'reactivate' ? 'active' : ($transition === 'suspend' ? 'suspended' : 'revoked')]);
    }

    public function suspendMembership(Request $request, int $user): JsonResponse
    {
        return $this->transitionMembership($request, $user, 'suspend');
    }

    public function reactivateMembership(Request $request, int $user): JsonResponse
    {
        return $this->transitionMembership($request, $user, 'reactivate');
    }

    public function revokeMembership(Request $request, int $user): JsonResponse
    {
        return $this->transitionMembership($request, $user, 'revoke');
    }

    public function permissions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return $this->ok($this->service->permissions($data['search'] ?? null));
    }
}
