<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class HistoricalDividendAmountSchemaTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function dividend_item_amounts_allow_unknown_historical_values_without_coercing_them_to_zero(): void
    {
        $columns = collect(DB::getSchemaBuilder()->getColumns('finance_dividend_distribution_items'))
            ->keyBy('name');

        foreach (['gross_amount', 'withholding_amount', 'net_amount'] as $column) {
            $this->assertTrue($columns->has($column), "Missing dividend item column: {$column}");
            $this->assertTrue(
                (bool) $columns->get($column)['nullable'],
                "Historical dividend item {$column} must allow NULL so unknown evidence is not represented as zero."
            );
        }

        foreach (['eligible_share_quantity', 'weighted_share_quantity'] as $column) {
            $this->assertTrue($columns->has($column));
            $this->assertTrue(
                (bool) $columns->get($column)['nullable'],
                "Historical shareholder quantity {$column} must allow NULL when the source does not establish it."
            );
        }

        foreach ([
            'historical_evidence_reference',
            'historical_import_reason',
            'historical_original_gross_amount',
            'historical_dividend_per_share_rate',
            'historical_source_reference',
            'historical_entered_by',
            'historical_approved_by',
            'historical_approved_at',
        ] as $column) {
            $this->assertTrue($columns->has($column), "Missing historical dividend provenance column: {$column}");
        }

        $distributionColumns = collect(DB::getSchemaBuilder()->getColumns('finance_dividend_distributions'))->keyBy('name');
        $this->assertTrue($distributionColumns->has('dividend_mode'));
        $this->assertTrue((bool) $distributionColumns->get('gross_total')['nullable']);
        $this->assertTrue((bool) $distributionColumns->get('net_total')['nullable']);

        $this->assertTrue(DB::getSchemaBuilder()->hasTable('finance_historical_dividend_payments'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('finance_historical_dividend_entitlement_adjustments'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('finance_historical_dividend_lifecycle_events'));
    }
}
