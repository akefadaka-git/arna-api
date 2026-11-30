<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MaaleArna\Arna\Core\Auth\Models\User;

final class JournalOpeningBalanceProvenance extends Model
{
    protected $table = 'journal_opening_balance_provenance';

    protected $fillable = [
        'tenant_id',
        'legal_entity_id',
        'journal_entry_id',
        'source_record_type',
        'source_reference',
        'effective_date',
        'currency',
        'created_by',
        'evidence_reference',
        'evidence_sha256',
        'evidence_version_id',
        'capture_intent_id',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'legal_entity_id' => 'integer',
        'journal_entry_id' => 'integer',
        'effective_date' => 'date',
        'created_by' => 'integer',
        'evidence_version_id' => 'integer',
        'capture_intent_id' => 'integer',
    ];

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class, 'legal_entity_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
