<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Tenancy\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;

final class TenantGroupMembership extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';

    protected $table = 'tenant_group_memberships';

    protected $fillable = [
        'tenant_id', 'group_id', 'user_id', 'added_by', 'revoked_by',
        'status', 'joined_at', 'revoked_at', 'revocation_reason',
    ];

    protected $casts = ['joined_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(TenantGroup::class, 'group_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
