<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;

final class ShareholderRegisterEvidence extends Model
{
    protected $table = 'shareholder_register_evidence';

    protected $fillable = [
        'tenant_id',
        'evidence_type',
        'source_reference',
        'issuer_name',
        'source_document_reference',
        'source_sha256',
        'source_page_reference',
        'source_record_date',
        'received_at',
        'submitted_by',
        'status',
        'version',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'source_record_date' => 'date',
        'received_at' => 'datetime',
        'submitted_by' => 'integer',
        'version' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(static function (self $evidence): void {
            if ($evidence->isDirty([
                'tenant_id',
                'evidence_type',
                'source_reference',
                'issuer_name',
                'source_document_reference',
                'source_sha256',
                'source_page_reference',
                'source_record_date',
                'received_at',
                'submitted_by',
            ])) {
                throw new LogicException('Submitted shareholder register evidence provenance is immutable.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('Shareholder register evidence is retained and cannot be deleted.');
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(ShareholderRegisterEvidenceDecision::class, 'evidence_id')
            ->orderBy('sequence');
    }
}
