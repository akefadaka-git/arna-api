<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

/**
 * Scope/effectivity extension for the canonical user_has_roles assignment.
 * The pivot remains the source of role membership; this record constrains it.
 */
final class UserRoleAssignment extends Model
{
    protected $table = 'user_role_assignments';

    protected $fillable = [
        'assignment_key', 'user_id', 'role_id', 'tenant_id', 'application_id', 'scope_type', 'scope_id',
        'department_id', 'financial_entity_id', 'financial_account_id', 'financial_period_id', 'hr_unit_id', 'governance_body_id',
        'position_id', 'committee_id', 'mandate', 'status', 'starts_at', 'expires_at',
        'revoked_at', 'assigned_by', 'revoked_by', 'reason', 'approval_reference',
    ];

    protected $casts = [
        'mandate' => 'array',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    /**
     * Stable identity for one user/role/scope assignment. Lifecycle changes
     * update the same row; distinct department/entity/committee scopes remain
     * independently assignable.
     *
     * @param array<string, mixed> $attributes
     */
    public static function assignmentKey(array $attributes): string
    {
        $dimensions = [
            'user_id' => (int) ($attributes['user_id'] ?? 0),
            'role_id' => (int) ($attributes['role_id'] ?? 0),
            'tenant_id' => isset($attributes['tenant_id']) ? (int) $attributes['tenant_id'] : null,
            'application_id' => isset($attributes['application_id']) ? (int) $attributes['application_id'] : null,
            'scope_type' => (string) ($attributes['scope_type'] ?? 'tenant'),
            'scope_id' => isset($attributes['scope_id']) ? (int) $attributes['scope_id'] : null,
            'department_id' => isset($attributes['department_id']) ? (int) $attributes['department_id'] : null,
            'financial_entity_id' => isset($attributes['financial_entity_id']) ? (int) $attributes['financial_entity_id'] : null,
            'financial_account_id' => isset($attributes['financial_account_id']) ? (int) $attributes['financial_account_id'] : null,
            'financial_period_id' => isset($attributes['financial_period_id']) ? (int) $attributes['financial_period_id'] : null,
            'hr_unit_id' => isset($attributes['hr_unit_id']) ? (int) $attributes['hr_unit_id'] : null,
            'governance_body_id' => isset($attributes['governance_body_id']) ? (int) $attributes['governance_body_id'] : null,
            'position_id' => isset($attributes['position_id']) ? (int) $attributes['position_id'] : null,
            'committee_id' => isset($attributes['committee_id']) ? (int) $attributes['committee_id'] : null,
        ];

        return hash('sha256', json_encode($dimensions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    protected static function booted(): void
    {
        static::saving(static function (self $assignment): void {
            $assignment->assignment_key = self::assignmentKey($assignment->getAttributes());
        });

        $invalidate = static function (self $assignment): void {
            $user = $assignment->user()->first();
            if ($user !== null) {
                app(AuthorizationService::class)->clearUserCache($user);
            }
        };

        static::saved($invalidate);
        static::deleted($invalidate);
    }

    public function isEffective(): bool
    {
        $role = $this->role;
        if ($role === null || $this->status !== 'active' || $this->revoked_at !== null) {
            return false;
        }

        if (($this->starts_at !== null && $this->starts_at->gt(now()))
            || ($this->expires_at !== null && $this->expires_at->lte(now()))) {
            return false;
        }

        if ($this->scope_type === 'committee') {
            $mandate = $this->mandate;
            if (!is_array($mandate)
                || !is_string($mandate['authority'] ?? null)
                || trim($mandate['authority']) === ''
                || !is_string($mandate['starts_at'] ?? null)
                || !is_string($mandate['ends_at'] ?? null)) {
                return false;
            }

            try {
                if (Carbon::parse($mandate['starts_at'])->gt(now())
                    || Carbon::parse($mandate['ends_at'])->lte(now())) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        $roleScopeIsValid = match ($role->slug) {
            'super_admin' => $this->scope_type === 'platform',
            'platform_admin' => $this->scope_type === 'application' && $this->application_id !== null,
            'manager' => $this->scope_type === 'department' && $this->department_id !== null,
            'finance_manager', 'cashier' => $this->scope_type === 'financial_entity' && $this->financial_entity_id !== null,
            'hr_manager' => $this->scope_type === 'hr_unit' && $this->hr_unit_id !== null,
            'committee' => $this->scope_type === 'committee' && $this->committee_id !== null && $this->mandate !== null,
            default => $this->scope_type === $role->scope,
        };

        if (!$roleScopeIsValid) {
            return false;
        }

        return match ($this->scope_type) {
            'platform' => $this->tenant_id === null && $this->application_id === null,
            'tenant' => $this->tenant_id !== null,
            'application' => $this->application_id !== null
                && ($role->slug === 'platform_admin' || $this->tenant_id !== null),
            'department' => $this->tenant_id !== null && $this->department_id !== null,
            'financial_entity' => $this->tenant_id !== null && $this->financial_entity_id !== null,
            'hr_unit' => $this->tenant_id !== null && $this->hr_unit_id !== null,
            'governance_body' => $this->tenant_id !== null && $this->governance_body_id !== null,
            'position' => $this->tenant_id !== null && $this->position_id !== null,
            'committee' => $this->tenant_id !== null && $this->committee_id !== null && $this->mandate !== null,
            default => false,
        };
    }
}
