<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Stable API representation for a Finance legal entity.
 *
 * @mixin \MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity
 */
final class LegalEntityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'code' => $this->code,
            'name_am' => $this->name_am,
            'name_en' => $this->name_en,
            'base_currency' => $this->base_currency,
            'status' => $this->status,
            'accounting_profile' => $this->whenLoaded('profile', fn () => $this->profile === null ? null : [
                'accounting_basis' => $this->profile->accounting_basis,
                'functional_currency_code' => $this->profile->functional_currency_code,
                'reporting_currency_code' => $this->profile->reporting_currency_code,
                'transaction_currency_mode' => $this->profile->transaction_currency_mode,
                'profile_status' => $this->profile->profile_status,
                'fiscal_year_start_month' => $this->profile->fiscal_year_start_month,
                'fiscal_year_start_day' => $this->profile->fiscal_year_start_day,
                'fiscal_calendar_policy_version' => $this->profile->fiscal_calendar_policy_version,
                'tax_profile_status' => $this->profile->tax_profile_status,
                'tax_policy_version' => $this->profile->tax_policy_version,
                'document_numbering_policy_version' => $this->profile->document_numbering_policy_version,
                'approval_status' => $this->profile->approval_status,
                'approved_at' => $this->profile->approved_at,
                'approval_authority_reference' => $this->profile->approval_authority_reference,
                'approval_policy_version' => $this->profile->approval_policy_version,
            ]),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
