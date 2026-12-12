<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;

final class ShareholderRegisterEvidenceDecision extends Model
{
    protected $table = 'shareholder_register_evidence_decisions';

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'evidence_id',
        'sequence',
        'decision_type',
        'from_status',
        'to_status',
        'actor_user_id',
        'note',
        'source_sha256',
        'created_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'evidence_id' => 'integer',
        'sequence' => 'integer',
        'actor_user_id' => 'integer',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Shareholder register evidence decisions are immutable.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Shareholder register evidence decisions are immutable.');
        });
    }

    public function evidence(): BelongsTo
    {
        return $this->belongsTo(ShareholderRegisterEvidence::class, 'evidence_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
