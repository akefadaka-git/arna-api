<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Finance\Services\LegalEntityService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class FinanceEntityProfileCanonicalContractTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function creating_a_legal_entity_atomically_creates_a_setup_required_profile_without_invented_policy(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create([
            'is_active' => true,
            'default_tenant_id' => $tenant->id,
        ]);

        $entity = app(LegalEntityService::class)->create((int) $tenant->id, [
            'code' => 'FIN01-CANONICAL',
            'name_en' => 'FIN-01 Canonical Entity',
            'base_currency' => 'ETB',
        ], (int) $actor->id);

        $this->assertDatabaseHas('finance_entity_profiles', [
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'accounting_basis' => null,
            'functional_currency_code' => 'ETB',
            'reporting_currency_code' => null,
            'transaction_currency_mode' => 'base_only',
            'profile_status' => 'setup_required',
            'fiscal_year_start_month' => null,
            'fiscal_year_start_day' => null,
            'fiscal_calendar_policy_version' => null,
            'tax_profile_status' => 'unconfigured',
            'tax_policy_version' => null,
            'document_numbering_policy_version' => null,
            'approval_status' => 'pending',
            'approved_by' => null,
            'approved_at' => null,
            'approval_authority_reference' => null,
            'approval_policy_version' => null,
        ]);

        $this->assertSame('ETB', $entity->profile->functional_currency_code);
        $this->assertFalse($entity->profile->isConfiguredForActivation());
    }

    #[Test]
    public function profile_identity_is_unique_per_tenant_and_legal_entity(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create([
            'is_active' => true,
            'default_tenant_id' => $tenant->id,
        ]);
        $entity = app(LegalEntityService::class)->create((int) $tenant->id, [
            'code' => 'FIN01-UNIQUE',
            'name_en' => 'FIN-01 Unique Entity',
            'base_currency' => 'ETB',
        ], (int) $actor->id);

        $this->expectException(QueryException::class);
        DB::table('finance_entity_profiles')->insert([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'functional_currency_code' => 'ETB',
            'transaction_currency_mode' => 'base_only',
            'profile_status' => 'setup_required',
            'tax_profile_status' => 'unconfigured',
            'approval_status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function activation_requires_explicit_policy_and_approval_provenance(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create([
            'is_active' => true,
            'default_tenant_id' => $tenant->id,
        ]);
        $entity = app(LegalEntityService::class)->create((int) $tenant->id, [
            'code' => 'FIN01-FAIL-CLOSED',
            'name_en' => 'FIN-01 Fail Closed Entity',
            'base_currency' => 'ETB',
        ], (int) $actor->id);

        $profile = $entity->profile;
        $this->assertNull($profile->accounting_basis);
        $this->assertNull($profile->reporting_currency_code);
        $this->assertNull($profile->fiscal_year_start_month);
        $this->assertSame('unconfigured', $profile->tax_profile_status);
        $this->assertSame('pending', $profile->approval_status);
        $this->assertSame('setup_required', $profile->profile_status);
        $this->assertFalse($profile->isConfiguredForActivation());
    }
}
