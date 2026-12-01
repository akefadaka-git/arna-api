<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\PublicContent\Models;

use Illuminate\Database\Eloquent\Model;

final class CorporateSiteLayout extends Model
{
    protected $table = 'corporate_site_layouts';

    protected $fillable = [
        'site_key', 'draft_config', 'published_config', 'version',
        'approved_version', 'published_version', 'status', 'created_by',
        'updated_by', 'reviewed_by', 'published_by', 'published_at',
    ];

    protected $casts = [
        'draft_config' => 'array',
        'published_config' => 'array',
        'version' => 'integer',
        'approved_version' => 'integer',
        'published_version' => 'integer',
        'published_at' => 'datetime',
    ];
}
