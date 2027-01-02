<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only event in the shared Governance record ledger.
 *
 * The parent record remains authoritative; this model records attributable
 * lifecycle evidence and never serves as a replacement for that record.
 */
final class GovernanceRecordEvent extends Model
{
    protected $table = 'governance_record_events';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = [
        'tenant_id' => 'integer',
        'record_id' => 'integer',
        'meeting_id' => 'integer',
        'record_version' => 'integer',
        'actor_id' => 'integer',
        'event_data' => 'array',
        'occurred_at' => 'immutable_datetime',
    ];

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Governance record events are immutable.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Governance record events cannot be deleted.');
        });
    }
}
