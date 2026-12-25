<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;

final class ScopedPermissionAssignment extends Model
{
    public const SUBJECT_USER = 'user';
    public const SUBJECT_GROUP = 'group';
    public const SCOPE_TENANT = 'tenant';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_EXPIRED = 'expired';

    protected $table = 'scoped_permission_assignments';

    protected $fillable = [
        'tenant_id', 'subject_type', 'subject_id', 'permission_id', 'scope_type',
        'status', 'assigned_at', 'assigned_by', 'reason', 'valid_from', 'valid_until',
        'revoked_at', 'revoked_by', 'revocation_reason', 'expired_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer', 'subject_id' => 'integer', 'permission_id' => 'integer',
        'assigned_by' => 'integer', 'revoked_by' => 'integer',
        'assigned_at' => 'datetime', 'valid_from' => 'datetime', 'valid_until' => 'datetime',
        'revoked_at' => 'datetime', 'expired_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function permission(): BelongsTo
    {
        return $this->belongsTo(Permission::class, 'permission_id');
    }

    public function userSubject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_id')->where('scoped_permission_assignments.subject_type', self::SUBJECT_USER);
    }

    public function groupSubject(): BelongsTo
    {
        return $this->belongsTo(TenantGroup::class, 'subject_id')->where('scoped_permission_assignments.subject_type', self::SUBJECT_GROUP);
    }

    public function scopeEffective($query)
    {
        return $query->where('status', self::STATUS_ACTIVE)
            ->where('scope_type', self::SCOPE_TENANT)
            ->where('valid_from', '<=', now())
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()));
    }

    public function scopeForTenant($query, int $tenantId)
    {
        return $query->where($this->qualifyColumn('tenant_id'), $tenantId);
    }
}
