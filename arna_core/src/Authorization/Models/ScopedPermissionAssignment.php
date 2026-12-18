<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Authorization\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant;

final class ScopedPermissionAssignment extends Model
{
    public const SUBJECT_USER = 'user';
    public const SUBJECT_GROUP = 'group';
    public const SUBJECT_TENANT = 'tenant';

    protected $table = 'scoped_permission_assignments';

    protected $fillable = [
        'tenant_id', 'subject_type', 'subject_id', 'permission_id', 'scope_type',
        'scope_id', 'application_id', 'granted_by', 'revoked_by', 'reason',
        'starts_at', 'ends_at', 'revoked_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'revoked_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function permission(): BelongsTo
    {
        return $this->belongsTo(Permission::class);
    }

    public function grantor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function isEffective(): bool
    {
        return $this->revoked_at === null
            && ($this->starts_at === null || $this->starts_at->lte(now()))
            && ($this->ends_at === null || $this->ends_at->gt(now()));
    }
}
