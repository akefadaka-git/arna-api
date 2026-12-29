<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Domains\Finance\Services\AnnualDividendDistributionService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class HistoricalDividendAmountServiceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function historical_item_can_preserve_all_unknown_amounts_with_individual_evidence(): void
    {
        [$service, $tenant, $actor, $shareholderId, $distributionId] = $this->fixture();

        $item = $service->recordHistoricalItem(
            (int) $tenant->id,
            $distributionId,
            $shareholderId,
            (int) $actor->id,
            [
                'eligible_share_quantity' => '25.0000',
                'gross_amount' => null,
                'withholding_amount' => null,
                'net_amount' => null,
                'source_reference' => 'ARCHIVE-REGISTER-2018-001',
                'evidence_reference' => 'ARCHIVE-DIV-2018-001',
                'import_reason' => 'Original shareholder statement does not state the monetary breakdown.',
            ],
        );

        $this->assertNull($item->gross_amount);
        $this->assertNull($item->withholding_amount);
        $this->assertNull($item->net_amount);
        $this->assertSame('ARCHIVE-DIV-2018-001', $item->historical_evidence_reference);
    }

    #[Test]
    public function historical_item_preserves_known_amounts_independently_without_deriving_unknown_values(): void
    {
        [$service, $tenant, $actor, $shareholderId, $distributionId] = $this->fixture();

        $item = $service->recordHistoricalItem(
            (int) $tenant->id,
            $distributionId,
            $shareholderId,
            (int) $actor->id,
            [
                'eligible_share_quantity' => null,
                'gross_amount' => '100.0000',
                'withholding_amount' => null,
                'net_amount' => '90.0000',
                'source_reference' => 'ARCHIVE-REGISTER-2018-002',
                'evidence_reference' => 'ARCHIVE-DIV-2018-002',
                'import_reason' => 'Gross and net are legible; withholding is not stated in the source.',
            ],
        );

        $this->assertNull($item->eligible_share_quantity);
        $this->assertSame('100.0000', (string) $item->gross_amount);
        $this->assertNull($item->withholding_amount);
        $this->assertSame('90.0000', (string) $item->net_amount);
        $this->assertNull($item->weighted_share_quantity);
        $this->assertSame('ARCHIVE-REGISTER-2018-002', $item->historical_source_reference);
    }

    #[Test]
    public function historical_distribution_cannot_use_automatic_pro_rata_snapshotting(): void
    {
        [$service, $tenant, $actor, , $distributionId] = $this->fixture();

        $this->expectException(ConflictHttpException::class);
        $service->snapshotAndCalculate((int) $tenant->id, $distributionId, (int) $actor->id);
    }

    private function fixture(): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create();
        $entity = LegalEntity::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'HIST-DIV',
            'name_en' => 'Historical Dividend Test Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
        ]);
        $shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_number' => 'SH-HIST-001',
            'shareholder_type' => 'individual',
            'first_name_en' => 'Historical Test Shareholder',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(AnnualDividendDistributionService::class);
        $distribution = $service->create((int) $tenant->id, (int) $actor->id, [
            'legal_entity_id' => (int) $entity->id,
            'distribution_reference' => 'HIST-DIV-2018-001',
            'financial_year' => '2018 E.C.',
            'resolution_reference' => 'GA-HIST-2018-001',
            'resolution_date' => '2026-12-01',
            'declared_on' => '2026-12-01',
            'record_date' => '2026-12-01',
            'payment_due_on' => '2026-12-01',
            'declared_amount' => '1000.0000',
            'approved_balance_sheet_reference' => 'ARCHIVE-BS-2018',
            'distributable_profit_amount' => '1000.0000',
            'resolution_evidence_reference' => 'ARCHIVE-GA-2018',
            'payment_method' => 'reinvestment_only',
            'is_historical' => true,
            'historical_source_category' => 'other',
            'historical_evidence_reference' => 'ARCHIVE-REGISTER-2018',
            'historical_import_reason' => 'Historical record reconstruction test.',
            'accounting_framework' => 'historical-approved-record',
        ]);

        return [$service, $tenant, $actor, $shareholderId, (int) $distribution->id];
    }
}
