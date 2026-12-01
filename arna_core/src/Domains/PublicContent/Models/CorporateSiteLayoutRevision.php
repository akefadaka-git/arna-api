<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\PublicContent\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CorporateSiteLayoutRevision extends Model
{
    protected $table = 'corporate_site_layout_revisions';

    protected $fillable = ['layout_id', 'version', 'config', 'published_by', 'published_at'];

    protected $casts = [
        'version' => 'integer',
        'config' => 'array',
        'published_at' => 'datetime',
    ];

    public function layout(): BelongsTo
    {
        return $this->belongsTo(CorporateSiteLayout::class, 'layout_id');
    }
}
