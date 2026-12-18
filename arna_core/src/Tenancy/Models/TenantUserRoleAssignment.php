<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Tenancy\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\Role;

final class TenantUserRoleAssignment extends Model
{
    protected $table = 'tenant_user_role_assignments';

    protected $fillable = [
        'tenant_id', 'user_id', 'role_id', 'assigned_by', 'revoked_by', 'status',
        'reason', 'starts_at', 'ends_at', 'revoked_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'revoked_at' => 'datetime',
    ];

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function role(): BelongsTo { return $this->belongsTo(Role::class); }
    public function grantor(): BelongsTo { return $this->belongsTo(User::class, 'assigned_by'); }
}
