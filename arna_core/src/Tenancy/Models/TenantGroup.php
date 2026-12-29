<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class TenantGroup extends Model
{
    use SoftDeletes;
    protected $table = 'tenant_groups';

    protected $fillable = ['tenant_id', 'name', 'slug', 'is_active', 'created_by', 'updated_by'];

    protected $casts = [
        'tenant_id' => 'integer',
        'is_active' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
        'deleted_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantGroupMembership::class, 'group_id');
    }

    public function roleAssignments(): HasMany
    {
        return $this->hasMany(TenantGroupRoleAssignment::class, 'group_id');
    }

    public function scopeForTenant($query, int $tenantId)
    {
        return $query->where($this->qualifyColumn('tenant_id'), $tenantId);
    }

    public function scopeActive($query)
    {
        return $query->where($this->qualifyColumn('is_active'), true)->whereNull($this->qualifyColumn('deleted_at'));
    }
}
