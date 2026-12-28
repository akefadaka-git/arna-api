<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Models;

use Illuminate\Database\Eloquent\Model;

final class GovernanceElectionHolderEligibilityCase extends Model
{
    protected $table = 'governance_election_holder_eligibility_cases';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'election_id' => 'integer',
            'voter_register_id' => 'integer',
            'source_snapshot_id' => 'integer',
            'shareholder_id' => 'integer',
        ];
    }
}
