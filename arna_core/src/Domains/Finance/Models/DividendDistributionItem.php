<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DividendDistributionItem extends Model
{
    protected $table = 'finance_dividend_distribution_items';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $casts = [
        'tenant_id' => 'integer',
        'distribution_id' => 'integer',
        'shareholder_id' => 'integer',
        'eligible_share_quantity' => 'decimal:4',
        'weighted_share_quantity' => 'decimal:4',
        'gross_amount' => 'decimal:4',
        'withholding_amount' => 'decimal:4',
        'net_amount' => 'decimal:4',
        'payable_id' => 'integer',
        'tax_assessment_id' => 'integer',
        'tax_rate_bps' => 'integer',
        'historical_original_gross_amount' => 'decimal:4',
        'historical_dividend_per_share_rate' => 'decimal:4',
        'historical_entered_by' => 'integer',
        'historical_approved_by' => 'integer',
        'historical_approved_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $item): void {
            if ($item->isDirty('historical_original_gross_amount')) {
                throw new \\LogicException('The original historical gross amount is immutable after entry.');
            }
            if ($item->historical_approved_at !== null && $item->isDirty('gross_amount')) {
                throw new \\LogicException('An approved historical gross entitlement is immutable; use a separately approved adjustment event.');
            }
        });
    }

    public function distribution(): BelongsTo
    {
        return $this->belongsTo(DividendDistribution::class, 'distribution_id');
    }
}
