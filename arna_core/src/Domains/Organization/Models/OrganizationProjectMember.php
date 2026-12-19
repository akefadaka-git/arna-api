<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Organization\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use Illuminate\\Database\\Eloquent\\SoftDeletes;
use MaaleArna\\Arna\\Core\\Domains\\People\\Models\\Person;

final class OrganizationProjectMember extends Model
{
    use SoftDeletes;

    protected $table = 'organization_project_members';

    protected $fillable = [
        'tenant_id', 'project_id', 'person_id', 'member_role', 'permission_slugs',
        'starts_on', 'ends_on', 'status', 'lifecycle_reason', 'created_by',
    ];

    protected $casts = [
        'tenant_id' => 'integer', 'project_id' => 'integer', 'person_id' => 'integer',
        'permission_slugs' => 'array', 'starts_on' => 'date', 'ends_on' => 'date',
        'created_by' => 'integer',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(OrganizationProject::class, 'project_id');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }
}
