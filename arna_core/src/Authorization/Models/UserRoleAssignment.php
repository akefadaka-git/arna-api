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
        'user_id', 'role_id', 'tenant_id', 'application_id', 'scope_type', 'scope_id',
        'department_id', 'financial_entity_id', 'financial_account_id', 'financial_period_id', 'hr_unit_id', 'governance_body_id',
        'position_id', 'committee_id', 'mandate', 'status', 'starts_at', 'expires_at',
        'revoked_at', 'expired_at', 'revocation_reason', 'assigned_by', 'revoked_by', 'reason', 'approval_reference',
    ];

    protected $casts = [
        'mandate' => 'array',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'expired_at' => 'datetime',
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

    protected static function booted(): void
    {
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
            'super_admin' => $this->scope_type === 'platform' && $this->scope_id === null,
            'platform_admin' => $this->scope_type === 'platform' && $this->scope_id === null,
            'manager', 'department_head' => $this->scope_type === 'department' && $this->department_id !== null && $this->scope_id === $this->department_id,
            'cashier', 'cfo' => $this->scope_type === 'financial_entity' && $this->financial_entity_id !== null && $this->scope_id === $this->financial_entity_id,
            'committee', 'committee_chair' => $this->scope_type === 'committee' && $this->committee_id !== null && $this->scope_id === $this->committee_id && $this->mandate !== null,
            default => $this->scope_type === $role->scope
                && ($role->scope !== 'application' || ($this->application_id === $role->application_id && $this->scope_id === $role->application_id))
                && ($role->scope !== 'tenant' || $this->scope_id === $this->tenant_id),
        };

        if (!$roleScopeIsValid) {
            return false;
        }

        return match ($this->scope_type) {
            'platform' => $this->tenant_id === null && $this->application_id === null && $this->scope_id === null,
            'tenant' => $this->tenant_id !== null && $this->scope_id === $this->tenant_id,
            'application' => $this->application_id !== null && $this->scope_id === $this->application_id && $this->tenant_id !== null,
            'department' => $this->tenant_id !== null && $this->department_id !== null && $this->scope_id === $this->department_id,
            'financial_entity' => $this->tenant_id !== null && $this->financial_entity_id !== null && $this->scope_id === $this->financial_entity_id,
            'hr_unit' => $this->tenant_id !== null && $this->hr_unit_id !== null && $this->scope_id === $this->hr_unit_id,
            'governance_body' => $this->tenant_id !== null && $this->governance_body_id !== null && $this->scope_id === $this->governance_body_id,
            'position' => $this->tenant_id !== null && $this->position_id !== null && $this->scope_id === $this->position_id,
            'committee' => $this->tenant_id !== null && $this->committee_id !== null && $this->scope_id === $this->committee_id && $this->mandate !== null,
            default => false,
        };
    }
}
