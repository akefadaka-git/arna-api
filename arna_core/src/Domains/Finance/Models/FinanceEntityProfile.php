<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class FinanceEntityProfile extends Model
{
    protected $table = 'finance_entity_profiles';

    protected $fillable = [
        'tenant_id', 'legal_entity_id', 'accounting_basis', 'functional_currency',
        'reporting_currency', 'fiscal_year_start_month', 'fiscal_year_start_day',
        'calendar_system', 'status',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'legal_entity_id' => 'integer',
        'fiscal_year_start_month' => 'integer',
        'fiscal_year_start_day' => 'integer',
    ];

    public function entity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class, 'legal_entity_id');
    }

    public function isFiscalYearConfigured(): bool
    {
        return $this->fiscal_year_start_month !== null && $this->fiscal_year_start_day !== null;
    }
}
