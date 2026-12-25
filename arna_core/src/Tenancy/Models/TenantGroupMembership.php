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
        'tenant_id', 'group_id', 'user_id', 'status', 'assigned_by',
        'reason', 'joined_at', 'revoked_at',
    ];

    protected $casts = [
        'joined_at' => 'datetime',
        'revoked_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function group(): BelongsTo
    {
        return $this->belongsTo(TenantGroup::class, 'group_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
