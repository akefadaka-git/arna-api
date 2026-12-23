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

        $this->assertTrue($columns->has('historical_evidence_reference'));
        $this->assertTrue($columns->has('historical_import_reason'));
    }
}
