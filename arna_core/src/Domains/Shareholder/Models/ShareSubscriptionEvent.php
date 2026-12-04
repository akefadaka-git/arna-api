<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

final class ShareSubscriptionEvent extends Model
{
    protected $table = 'share_subscription_events';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'tenant_id' => 'integer',
        'share_subscription_id' => 'integer',
        'sequence' => 'integer',
        'actor_user_id' => 'integer',
        'metadata' => 'array',
        'occurred_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Share subscription events are append-only.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Share subscription events are append-only.');
        });
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(ShareSubscription::class, 'share_subscription_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(\MaaleArna\Arna\Core\Auth\Models\User::class, 'actor_user_id');
    }
}
