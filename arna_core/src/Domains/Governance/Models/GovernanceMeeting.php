<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MaaleArna\Arna\Core\Auth\Models\User;

/**
 * Canonical tenant-owned Governance meeting aggregate.
 *
 * Scheduled timestamps (starts_at / ends_at) remain distinct from
 * actual lifecycle timestamps (actual_started_at / actual_ended_at).
 * Voting entitlement is deliberately not represented by this model.
 */
final class GovernanceMeeting extends Model
{
    protected $table = 'governance_meetings';

    protected $fillable = [
        'tenant_id',
        'governance_body_id',
        'meeting_code',
        'title_am',
        'title_en',
        'meeting_kind',
        'starts_at',
        'ends_at',
        'status',
        'created_by',
        'actual_started_at',
        'actual_ended_at',
        'adjourned_at',
        'cancelled_at',
        'cancelled_by',
        'cancellation_reason',
        'version',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'governance_body_id' => 'integer',
        'created_by' => 'integer',
        'cancelled_by' => 'integer',
        'version' => 'integer',
        'starts_at' => 'immutable_datetime',
        'ends_at' => 'immutable_datetime',
        'actual_started_at' => 'immutable_datetime',
        'actual_ended_at' => 'immutable_datetime',
        'adjourned_at' => 'immutable_datetime',
        'cancelled_at' => 'immutable_datetime',
    ];

    public function body(): BelongsTo
    {
        return $this->belongsTo(GovernanceBody::class, 'governance_body_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeForTenant(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, ['completed', 'cancelled'], true);
    }
}
