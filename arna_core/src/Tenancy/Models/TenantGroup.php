<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Events\TenantAccessAssignmentChanged;

final class TenantGroup extends Model
{
    use SoftDeletes;

    protected $table = 'tenant_groups';

    protected $fillable = [
        'tenant_id', 'name', 'slug', 'description', 'is_active', 'created_by', 'updated_by',
    ];

    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::deleted(function (self $group): void {
            TenantAccessAssignmentChanged::dispatch(
                (int) $group->tenant_id,
                'group',
                (int) $group->id,
            );
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantGroupMembership::class, 'group_id');
    }

    public function activeMemberships(): HasMany
    {
        return $this->memberships()
            ->where('tenant_group_memberships.status', TenantGroupMembership::STATUS_ACTIVE)
            ->whereHas('user', function ($query): void {
                $query->where('is_active', true)
                    ->whereHas('memberships', function ($membership): void {
                        $membership->whereColumn('tenant_memberships.tenant_id', 'tenant_groups.tenant_id')
                            ->where('tenant_memberships.status', 'active');
                    });
            });
    }

    public function roleAssignments(): HasMany
    {
        return $this->hasMany(TenantGroupRoleAssignment::class, 'group_id');
    }

    public function activeRoleAssignments(): HasMany
    {
        return $this->roleAssignments()->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'tenant_group_memberships', 'group_id', 'user_id')
            ->withPivot(['tenant_id', 'status', 'added_by', 'revoked_by', 'joined_at', 'revoked_at'])
            ->withTimestamps();
    }
}
