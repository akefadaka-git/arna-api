<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Authorization\Events\RolePermissionsChanged;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Auth\Models\User;

/** RBAC role with platform, tenant, and application scopes. */
final class Role extends Model
{
    use SoftDeletes;
    use HasFactory;

    /** @var string */
    protected $table = 'roles';

    /** @var list<string> */
    protected $fillable = [
        'name_am',
        'name_en',
        'slug',
        'description_am',
        'description_en',
        'scope',
        'tenant_id',
        'application_id',
        'is_active',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'is_active'  => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /**
     * Get the tenant that this role belongs to (if scope is 'tenant').
     *
     * @return BelongsTo<Tenant, self>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * Get the application that this role belongs to (if scope is 'application').
     *
     * @return BelongsTo<PlatformApplication, self>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(PlatformApplication::class, 'application_id');
    }

    /**
     * Get all permissions assigned to this role.
     *
     * Note: The pivot table role_has_permissions has only an `assigned_at`
     * column and no created_at/updated_at, so withTimestamps() is not used.
     *
     * @return BelongsToMany<Permission>
     */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(
            Permission::class,
            'role_has_permissions',
            'role_id',
            'permission_id'
        )->withPivot('assigned_at');
    }

    /**
     * Get all users assigned to this role.
     *
     * Note: The pivot table user_has_roles has `assigned_at` and `assigned_by`,
     * but no created_at/updated_at, so withTimestamps() is not used.
     *
     * @return BelongsToMany<User>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'user_has_roles',
            'role_id',
            'user_id'
        )->withPivot('assigned_at', 'assigned_by');
    }

    /** Assign a permission by slug or model instance. */
    public function givePermissionTo(string|Permission $permission): self
    {
        $permissionId = $permission instanceof Permission
            ? $permission->id
            : Permission::where('slug', $permission)->value('id');

        if ($permissionId && !$this->permissions()->where('permission_id', $permissionId)->exists()) {
            $this->permissions()->attach($permissionId, ['assigned_at' => now()]);
        }

        return $this;
    }

    /** Revoke a permission by slug or model instance. */
    public function revokePermissionTo(string|Permission $permission): self
    {
        $permissionId = $permission instanceof Permission
            ? $permission->id
            : Permission::where('slug', $permission)->value('id');

        if ($permissionId) {
            $this->permissions()->detach($permissionId);
        }

        return $this;
    }

    /** Check whether this role has the given permission slug. */
    public function hasPermission(string $permissionSlug): bool
    {
        return $this->permissions()->where('slug', $permissionSlug)->exists();
    }

    /**
     * Normalize permission IDs, slugs, and models before syncing the pivot.
     * Dispatch RolePermissionsChanged after every successful sync, even when
     * the set is unchanged; do not dispatch when sync throws.
     *
     * @param array<int|string> $permissions
     */
    public function syncPermissions(array $permissions): self
    {
        $permissionIds = collect($permissions)->map(function ($permission) {
            if ($permission instanceof Permission) {
                return $permission->id;
            }
            if (is_string($permission)) {
                return Permission::where('slug', $permission)->value('id');
            }
            return $permission;
        })->filter()->unique()->values()->all();

        $this->permissions()->sync($permissionIds);

        // Notify listeners to invalidate authorization caches for role holders.
        RolePermissionsChanged::dispatch(
            roleId: $this->id,
            roleSlug: $this->slug,
            permissionIds: $permissionIds,
        );

        return $this;
    }

    /**
     * Determine if the role is active.
     *
     * @return bool
     */
    public function isActive(): bool
    {
        return $this->is_active === true;
    }

    /**
     * Scope a query to only include active roles.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope a query to only include roles of a given scope.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string $scope
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeOfScope($query, string $scope)
    {
        return $query->where('scope', $scope);
    }

    /**
     * Scope a query to only include roles for a specific tenant.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param int $tenantId
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeForTenant($query, int $tenantId)
    {
        return $query->where('tenant_id', $tenantId);
    }

    /**
     * Scope a query to only include roles for a specific application.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param int $applicationId
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeForApplication($query, int $applicationId)
    {
        return $query->where('application_id', $applicationId);
    }

    /**
     * Get the role display name based on current locale.
     *
     * @return string
     */
    public function getDisplayNameAttribute(): string
    {
        $locale = app()->getLocale();

        if ($locale === 'am' && $this->name_am) {
            return $this->name_am;
        }

        if ($this->name_en) {
            return $this->name_en;
        }

        if ($this->name_am) {
            return $this->name_am;
        }

        return $this->slug;
    }

    /**
     * Get the role description based on current locale.
     *
     * @return string|null
     */
    public function getDisplayDescriptionAttribute(): ?string
    {
        $locale = app()->getLocale();

        if ($locale === 'am' && $this->description_am) {
            return $this->description_am;
        }

        if ($this->description_en) {
            return $this->description_en;
        }

        return $this->description_am;
    }
}