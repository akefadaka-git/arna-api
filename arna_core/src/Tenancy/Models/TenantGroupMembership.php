<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MaaleArna\Arna\Core\Auth\Models\User;

final class TenantGroupMembership extends Model
{
    protected $table = 'tenant_group_memberships';

    protected $fillable = [
        'tenant_id',
        'group_id',
        'user_id',
        'status',
        'assigned_by',
        'revoked_by',
        'reason',
        'joined_at',
        'revoked_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'group_id' => 'integer',
        'user_id' => 'integer',
        'assigned_by' => 'integer',
        'revoked_by' => 'integer',
        'joined_at' => 'datetime',
        'revoked_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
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

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}
