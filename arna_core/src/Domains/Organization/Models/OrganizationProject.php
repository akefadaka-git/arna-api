<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Organization\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use Illuminate\\Database\\Eloquent\\Relations\\HasMany;
use Illuminate\\Database\\Eloquent\\SoftDeletes;

final class OrganizationProject extends Model
{
    use SoftDeletes;

    protected $table = 'organization_projects';

    protected $fillable = [
        'tenant_id', 'owning_department_id', 'code', 'title', 'purpose',
        'sponsor_person_id', 'manager_person_id', 'coordinator_person_id',
        'starts_on', 'ends_on', 'status', 'budget_amount', 'currency_code',
        'lifecycle_reason', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'tenant_id' => 'integer', 'owning_department_id' => 'integer',
        'sponsor_person_id' => 'integer', 'manager_person_id' => 'integer',
        'coordinator_person_id' => 'integer', 'starts_on' => 'date', 'ends_on' => 'date',
        'budget_amount' => 'decimal:2', 'created_by' => 'integer', 'updated_by' => 'integer',
    ];

    public function department(): BelongsTo
    {
        return $this->belongsTo(OrganizationUnit::class, 'owning_department_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(OrganizationProjectMember::class, 'project_id');
    }
}
