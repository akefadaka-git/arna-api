<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MaaleArna\Arna\Core\Auth\Models\User;

final class TenantGroupMembership extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_EXPIRED = 'expired';

    protected $table = 'tenant_group_memberships';

    protected $fillable = [
        'tenant_id', 'group_id', 'user_id', 'status', 'assigned_at', 'assigned_by',
        'reason', 'joined_at', 'valid_from', 'valid_until', 'revoked_at', 'revoked_by',
        'revocation_reason', 'expired_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer', 'group_id' => 'integer', 'user_id' => 'integer',
        'assigned_by' => 'integer', 'revoked_by' => 'integer',
        'assigned_at' => 'datetime', 'joined_at' => 'datetime', 'valid_from' => 'datetime', 'valid_until' => 'datetime',
        'revoked_at' => 'datetime', 'expired_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(TenantGroup::class, 'group_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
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
