<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalEntryType;
use MaaleArna\Arna\Core\Domains\Finance\Support\FinanceCalendarDateAdapter;

final class JournalEntry extends Model
{
    public const DRAFT = 'draft';
    public const POSTED = 'posted';
    public const REVERSED = 'reversed';
    public const CANCELLED = 'cancelled';

    protected $table = 'journal_entries';

    protected $appends = ['effective_date_ec'];

    protected $fillable = [
        'tenant_id', 'legal_entity_id', 'accounting_period_id', 'journal_number',
        'journal_type', 'effective_date', 'status', 'currency', 'description', 'source_type',
        'source_id', 'idempotency_key', 'request_hash', 'created_by', 'posted_by', 'posted_at',
        'reversal_of_id', 'reversed_at', 'cancelled_by', 'cancelled_at', 'cancellation_reason',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'legal_entity_id' => 'integer',
        'accounting_period_id' => 'integer',
        'journal_type' => JournalEntryType::class,
        'effective_date' => 'date',
        'created_by' => 'integer',
        'posted_by' => 'integer',
        'posted_at' => 'datetime',
        'reversal_of_id' => 'integer',
        'reversed_at' => 'datetime',
        'cancelled_by' => 'integer',
        'cancelled_at' => 'datetime',
    ];

    public function getEffectiveDateEcAttribute(): ?string
    {
        return app(FinanceCalendarDateAdapter::class)->toEthiopianDate($this->effective_date);
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class, 'legal_entity_id');
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class, 'accounting_period_id');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function openingBalanceProvenance(): HasOne
    {
        return $this->hasOne(JournalOpeningBalanceProvenance::class, 'journal_entry_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'journal_entry_id');
    }

    public function scopeForEntity($query, int $tenantId, int $entityId)
    {
        return $query->where('tenant_id', $tenantId)->where('legal_entity_id', $entityId);
    }
}
