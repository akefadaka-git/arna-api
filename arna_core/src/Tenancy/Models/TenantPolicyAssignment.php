<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Tenancy\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\Permission;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\Role;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;

final class TenantPolicyAssignment extends Model
{
    protected $table = 'tenant_policy_assignments';

    protected $fillable = [
        'tenant_id', 'assignment_type', 'role_id', 'permission_id', 'application_id',
        'assigned_by', 'revoked_by', 'status', 'reason', 'starts_at', 'ends_at', 'revoked_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'revoked_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function permission(): BelongsTo
    {
        return $this->belongsTo(Permission::class);
    }

    public function grantor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
