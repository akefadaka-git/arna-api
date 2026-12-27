<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;

final class TenantPolicyAssignment extends Model
{
    public const TYPE_ROLE = 'role';
    public const TYPE_PERMISSION = 'permission';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_EXPIRED = 'expired';

    protected $table = 'tenant_policy_assignments';

    protected $fillable = [
        'tenant_id', 'assignment_type', 'role_id', 'permission_id', 'status',
        'assigned_at', 'assigned_by', 'reason', 'valid_from', 'valid_until',
        'revoked_at', 'revoked_by', 'revocation_reason', 'expired_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer', 'role_id' => 'integer', 'permission_id' => 'integer',
        'assigned_by' => 'integer', 'revoked_by' => 'integer',
        'assigned_at' => 'datetime', 'valid_from' => 'datetime', 'valid_until' => 'datetime',
        'revoked_at' => 'datetime', 'expired_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function permission(): BelongsTo
    {
        return $this->belongsTo(Permission::class, 'permission_id');
    }

    public function scopeEffective($query)
    {
        return $query->where('status', self::STATUS_ACTIVE)
            ->where('valid_from', '<=', now())
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()));
    }

    public function scopeForTenant($query, int $tenantId)
    {
        return $query->where($this->qualifyColumn('tenant_id'), $tenantId);
    }
}
