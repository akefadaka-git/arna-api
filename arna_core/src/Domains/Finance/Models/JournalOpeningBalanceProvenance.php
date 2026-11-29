<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class JournalOpeningBalanceProvenance extends Model
{
    protected $table = 'journal_opening_balance_provenance';

    protected $fillable = [
        'tenant_id', 'legal_entity_id', 'journal_entry_id', 'source_record_type',
        'source_reference', 'effective_date', 'currency', 'created_by',
        'evidence_reference', 'evidence_sha256',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'legal_entity_id' => 'integer',
        'journal_entry_id' => 'integer',
        'created_by' => 'integer',
        'effective_date' => 'date',
    ];

    public function journal(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class, 'legal_entity_id');
    }
}
