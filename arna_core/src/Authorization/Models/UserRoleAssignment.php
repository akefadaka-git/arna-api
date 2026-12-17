<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Models;

use Illuminate\Database\Eloquent\Model;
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
        return $this->status === 'active'
            && $this->revoked_at === null
            && ($this->starts_at === null || $this->starts_at->lte(now()))
            && ($this->expires_at === null || $this->expires_at->gt(now()))
            && match ($this->scope_type) {
                'platform' => true,
                'tenant' => $this->tenant_id !== null,
                'application' => $this->application_id !== null && ($this->role?->slug === 'platform_admin' || $this->tenant_id !== null),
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
