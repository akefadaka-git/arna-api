<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Finance\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;

final class FinanceEntityProfile extends Model
{
    protected $table = 'finance_entity_profiles';

    protected $fillable = [
        'tenant_id',
        'legal_entity_id',
        'accounting_basis',
        'functional_currency_code',
        'reporting_currency_code',
        'transaction_currency_mode',
        'profile_status',
        'fiscal_year_start_month',
        'fiscal_year_start_day',
        'fiscal_calendar_policy_version',
        'tax_profile_status',
        'tax_policy_version',
        'document_numbering_policy_version',
        'approval_status',
        'approved_by',
        'approved_at',
        'approval_authority_reference',
        'approval_policy_version',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'legal_entity_id' => 'integer',
        'fiscal_year_start_month' => 'integer',
        'fiscal_year_start_day' => 'integer',
        'approved_by' => 'integer',
        'approved_at' => 'immutable_datetime',
    ];

    public function entity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class, 'legal_entity_id');
    }

    public function isConfiguredForActivation(): bool
    {
        return $this->accounting_basis !== null
            && $this->functional_currency_code !== null
            && $this->reporting_currency_code !== null
            && $this->fiscal_year_start_month !== null
            && $this->fiscal_year_start_day !== null
            && $this->approval_status === 'approved'
            && $this->approved_by !== null
            && $this->approved_at !== null
            && $this->approval_authority_reference !== null
            && $this->approval_policy_version !== null;
    }
}
