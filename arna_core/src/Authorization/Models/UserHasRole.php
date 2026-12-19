<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

/**
 * UserHasRole Model
 *
 * Explicit pivot model for the `user_has_roles` table.
 * Compatibility relationship anchor for legacy Eloquent user-to-role reads.
 * It is not an authorization source; effective scope and lifecycle live in
 * UserRoleAssignment.
 *
 * The table has a composite primary key (user_id, role_id)
 * and additional columns:
 * - `assigned_at` – when the role was assigned
 * - `assigned_by` – user ID of the assigner (nullable)
 *
 * There are no `created_at` or `updated_at` columns in this pivot table.
 *
 * @property int $user_id            User ID (part of composite primary key)
 * @property int $role_id            Role ID (part of composite primary key)
 * @property \Carbon\Carbon $assigned_at  When the role was assigned
 * @property int|null $assigned_by   User ID of the assigner (nullable)
 *
 * @package MaaleArna\Arna\Core\Authorization\Models
 */
final class UserHasRole extends Pivot
{
    protected static function booted(): void
    {
        static::created(static function (self $pivot): void {
            if (!Schema::hasTable('user_role_assignments')) {
                return;
            }

            $user = User::query()->find($pivot->user_id);
            $role = Role::query()->find($pivot->role_id);
            if (!$user || !$role) {
                return;
            }

            $tenantId = $role->scope === 'platform'
                ? null
                : ($role->tenant_id ?? $user->default_tenant_id);
            $scopeType = match ($role->slug) {
                'super_admin' => 'platform',
                'platform_admin' => 'application',
                'manager' => 'department',
                'finance_manager', 'cashier' => 'financial_entity',
                'hr_manager' => 'hr_unit',
                'committee' => 'committee',
                default => $role->scope ?: 'tenant',
            };
            $status = match ($role->slug) {
                'platform_admin' => $role->application_id === null ? 'suspended' : 'active',
                'manager', 'finance_manager', 'cashier', 'hr_manager', 'committee' => 'suspended',
                default => ($scopeType === 'tenant' && $tenantId === null)
                    || ($scopeType === 'application' && ($role->application_id === null
                        || ($role->slug !== 'platform_admin' && $tenantId === null)))
                    ? 'suspended'
                    : 'active',
            };
            $attributes = [
                'user_id' => $user->id,
                'role_id' => $role->id,
                'tenant_id' => $tenantId,
                'application_id' => $role->application_id,
                'scope_type' => $scopeType,
                'scope_id' => match ($scopeType) {
                    'tenant' => $tenantId,
                    'application' => $role->application_id,
                    default => null,
                },
                'status' => $status,
                'starts_at' => $pivot->assigned_at ?? now(),
                'assigned_by' => $pivot->assigned_by,
                'reason' => 'Created through the compatibility role relation.',
            ];
            $assignmentKey = UserRoleAssignment::assignmentKey($attributes);
            UserRoleAssignment::query()->firstOrCreate(['assignment_key' => $assignmentKey], $attributes);
        });

        static::deleted(static function (self $pivot): void {
            $user = User::query()->find($pivot->user_id);
            if ($user !== null) {
                app(AuthorizationService::class)->clearUserCache($user);
            }
        });
    }
    /**
     * Indicates if the IDs are auto‑incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * The primary key for the model.
     * Composite key consisting of user_id and role_id.
     *
     * @var array<int, string>
     */
    protected $primaryKey = ['user_id', 'role_id'];

    /**
     * Indicates if the model should be timestamped.
     * This pivot table does not have created_at/updated_at columns.
     *
     * @var bool
     */
    public $timestamps = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'role_id',
        'assigned_at',
        'assigned_by',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'assigned_at' => 'datetime',
    ];

    /**
     * Get the user associated with this pivot entry.
     *
     * @return BelongsTo<User, self>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the role associated with this pivot entry.
     *
     * @return BelongsTo<Role, self>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    /**
     * Get the user who assigned this role (if any).
     *
     * @return BelongsTo<User, self>
     */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}