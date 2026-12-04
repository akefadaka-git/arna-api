<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ShareSubscription extends Model
{
    protected $table = 'share_subscriptions';

    protected $fillable = [
        'tenant_id', 'shareholder_id', 'share_class_id', 'public_id',
        'idempotency_key', 'request_hash', 'requested_quantity',
        'nominal_value', 'currency', 'capital_amount', 'service_fee_rate',
        'service_fee_amount', 'registration_fee_amount', 'total_amount',
        'pricing_policy_version', 'pricing_snapshot', 'status',
        'submitted_at', 'submitted_by', 'reviewed_at', 'withdrawn_at', 'withdrawn_by', 'reviewed_by', 'review_reason', 'created_by',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'shareholder_id' => 'integer',
        'share_class_id' => 'integer',
        'requested_quantity' => 'integer',
        'nominal_value' => 'decimal:4',
        'capital_amount' => 'decimal:4',
        'service_fee_rate' => 'decimal:4',
        'service_fee_amount' => 'decimal:4',
        'registration_fee_amount' => 'decimal:4',
        'total_amount' => 'decimal:4',
        'pricing_snapshot' => 'array',
        'submitted_at' => 'datetime',
        'submitted_by' => 'integer',
        'reviewed_at' => 'datetime',
        'withdrawn_at' => 'datetime',
        'withdrawn_by' => 'integer',
        'reviewed_by' => 'integer',
        'created_by' => 'integer',
    ];

    public function shareholder(): BelongsTo
    {
        return $this->belongsTo(Shareholder::class);
    }

    public function shareClass(): BelongsTo
    {
        return $this->belongsTo(ShareClass::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(\MaaleArna\Arna\Core\Auth\Models\User::class, 'reviewed_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ShareSubscriptionEvent::class, 'share_subscription_id')
            ->orderBy('sequence');
    }
}
