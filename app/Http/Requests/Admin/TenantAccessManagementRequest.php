<?php

declare(strict_types=1);

namespace App\\Http\\Requests\\Admin;

use Illuminate\\Foundation\\Http\\FormRequest;\nuse Illuminate\\Validation\\Rule;

final class TenantAccessManagementRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authentication, tenant membership and operation permissions are enforced by route middleware.
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'api.admin.tenant-access.groups.store' => [
                'name' => ['required', 'string', 'min:2', 'max:160'],
                'slug' => ['required', 'string', 'min:2', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('tenant_groups', 'slug')->where(fn ($query) => $query->where('tenant_id', arna_tenant()?->id))],
                'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ],
            'api.admin.tenant-access.groups.members.store' => [
                'user_id' => ['required', 'integer', 'min:1'],
            ],
            'api.admin.tenant-access.groups.destroy', 'api.admin.tenant-access.groups.members.destroy',
            'api.admin.tenant-access.group-role-assignments.destroy' => [
                'reason' => ['required', 'string', 'min:10', 'max:1000'],
            ],
            'api.admin.tenant-access.groups.roles.store' => [
                'role_id' => ['required', 'integer', 'min:1'],
                'reason' => ['required', 'string', 'min:10', 'max:1000'],
                'starts_at' => ['sometimes', 'nullable', 'date'],
                'ends_at' => ['sometimes', 'nullable', 'date', 'after:starts_at'],
            ],
            'api.admin.tenant-access.users.roles.store', 'api.admin.tenant-access.policies.roles.store' => [
                'role_id' => ['required', 'integer', 'min:1'],
                'reason' => ['required', 'string', 'min:10', 'max:1000'],
            ],
            'api.admin.tenant-access.groups.permissions.store', 'api.admin.tenant-access.users.permissions.store' => [
                'permission_id' => ['required', 'integer', 'min:1'],
                'scope_type' => ['required', 'in:tenant,resource'],
                'scope_id' => ['required_if:scope_type,resource', 'nullable', 'integer', 'min:1'],
                'reason' => ['required', 'string', 'min:10', 'max:1000'],
            ],
            'api.admin.tenant-access.policies.permissions.store' => [
                'permission_id' => ['required', 'integer', 'min:1'],
                'reason' => ['required', 'string', 'min:10', 'max:1000'],
            ],
            'api.admin.tenant-access.users.index', 'api.admin.tenant-access.groups.index',
            'api.admin.tenant-access.roles.index', 'api.admin.tenant-access.permissions.index',
            'api.admin.tenant-access.audit-events.index' => [
                'search' => ['sometimes', 'string', 'max:160'],
                'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            ],
            default => [],
        };
    }

    protected function validationData(): array
    {
        // Explicit allow-list: tenant, actor, grantor and audit fields are never accepted.
        return $this->all();
    }
}
