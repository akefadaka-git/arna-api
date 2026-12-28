<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class GovernanceElectionHolderEvidenceItem extends Model
{
    protected $table = 'governance_election_holder_evidence_items';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'election_id' => 'integer',
            'voter_register_id' => 'integer',
            'source_snapshot_id' => 'integer',
            'holder_case_id' => 'integer',
            'shareholder_id' => 'integer',
            'original_byte_length' => 'integer',
            'retention_basis_date' => 'date',
            'retain_until' => 'date',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(GovernanceElectionHolderEvidenceEvent::class, 'evidence_item_id')
            ->where('tenant_id', $this->tenant_id)
            ->orderBy('sequence');
    }
}
