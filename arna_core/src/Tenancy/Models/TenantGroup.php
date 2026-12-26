<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Models;

use Database\Factories\TenantGroupFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use MaaleArna\Arna\Core\Auth\Models\User;

/**
 * Tenant-owned administrative group. Callers must constrain all lookups by tenant_id.
 */
final class TenantGroup extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'tenant_groups';

    protected $fillable = [
        'tenant_id',
        'name',
        'slug',
        'description',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'created_by' => 'integer',
        'is_active' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    protected static function newFactory(): TenantGroupFactory
    {
        return TenantGroupFactory::new();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantGroupMembership::class, 'group_id')
            ->where('tenant_id', $this->tenant_id);
    }

    public function activeMembers(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'tenant_group_memberships',
            'group_id',
            'user_id'
        )->withPivot(['tenant_id', 'status', 'joined_at'])
            ->wherePivot('tenant_id', '=', $this->tenant_id)
            ->wherePivot('status', '=', 'active')
            ->where('users.is_active', true)
            ->whereHas('activeTenants', fn ($query) => $query->where('tenants.id', $this->tenant_id));
    }
}
