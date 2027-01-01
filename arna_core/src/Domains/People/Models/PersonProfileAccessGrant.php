<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\People\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant;

final class PersonProfileAccessGrant extends Model
{
    protected $table = 'person_profile_access_grants';

    protected $fillable = [
        'tenant_id', 'person_id', 'grantee_user_id', 'field_key', 'action',
        'purpose', 'scope_type', 'scope_id', 'effect', 'starts_at', 'ends_at',
        'granted_by', 'reason', 'revoked_at', 'revoked_by', 'revocation_reason',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'person_id' => 'integer',
        'grantee_user_id' => 'integer',
        'granted_by' => 'integer',
        'revoked_by' => 'integer',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function grantee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'grantee_user_id');
    }

    public function grantor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}
