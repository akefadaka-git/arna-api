<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MaaleArna\Arna\Core\Auth\Models\User;

final class GovernanceElectionVoterRegister extends Model
{
    protected $table = 'governance_election_voter_registers';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'election_id' => 'integer',
            'source_snapshot_id' => 'integer',
            'version' => 'integer',
            'prepared_by' => 'integer',
            'reconciled_by' => 'integer',
            'approved_by' => 'integer',
            'frozen_by' => 'integer',
            'prepared_at_utc' => 'immutable_datetime',
            'reconciled_at_utc' => 'immutable_datetime',
            'approved_at_utc' => 'immutable_datetime',
            'frozen_at_utc' => 'immutable_datetime',
        ];
    }

    public function sourceSnapshot(): BelongsTo
    {
        return $this->belongsTo(GovernanceElectionSourceSnapshot::class, 'source_snapshot_id');
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function reconciler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(GovernanceElectionVoterRegisterEvent::class, 'voter_register_id');
    }
}
