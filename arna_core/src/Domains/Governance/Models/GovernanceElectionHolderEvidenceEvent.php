<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Models;

use Illuminate\Database\Eloquent\Model;

final class GovernanceElectionHolderEvidenceEvent extends Model
{
    protected $table = 'governance_election_holder_evidence_events';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'evidence_item_id' => 'integer',
            'sequence' => 'integer',
            'actor_id' => 'integer',
            'occurred_at_utc' => 'immutable_datetime',
        ];
    }
}
