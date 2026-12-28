<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MaaleArna\Arna\Core\Auth\Models\User;

final class GovernanceElectionVoterRegisterEvent extends Model
{
    public $timestamps = false;

    protected $table = 'governance_election_voter_register_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'election_id' => 'integer',
            'voter_register_id' => 'integer',
            'sequence' => 'integer',
            'actor_user_id' => 'integer',
            'occurred_at_utc' => 'immutable_datetime',
        ];
    }

    public function voterRegister(): BelongsTo
    {
        return $this->belongsTo(GovernanceElectionVoterRegister::class, 'voter_register_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
