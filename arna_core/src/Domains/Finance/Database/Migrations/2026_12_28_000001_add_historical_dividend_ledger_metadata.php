<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_dividend_distributions', function (Blueprint $table): void {
            $table->string('dividend_mode', 32)->nullable();
            $table->decimal('eligible_share_quantity', 20, 4)->nullable()->default(null)->change();
            $table->decimal('gross_total', 20, 4)->nullable()->default(null)->change();
            $table->decimal('withholding_total', 20, 4)->nullable()->default(null)->change();
            $table->decimal('net_total', 20, 4)->nullable()->default(null)->change();
        });

        DB::table('finance_dividend_distributions')
            ->where('is_historical', true)
            ->whereNull('dividend_mode')
            ->update(['dividend_mode' => 'historical_manual']);

        Schema::table('finance_dividend_distribution_items', function (Blueprint $table): void {
            $table->decimal('eligible_share_quantity', 20, 4)->nullable()->change();
            $table->decimal('weighted_share_quantity', 20, 4)->nullable()->default(null)->change();
            $table->decimal('historical_original_gross_amount', 20, 4)->nullable();
            $table->decimal('historical_dividend_per_share_rate', 20, 4)->nullable();
            $table->string('historical_source_reference', 200)->nullable();
            $table->foreignId('historical_entered_by')->nullable()->constrained('users', 'id', 'fddi_hist_entered_by_fk')->restrictOnDelete();
            $table->foreignId('historical_approved_by')->nullable()->constrained('users', 'id', 'fddi_hist_approved_by_fk')->restrictOnDelete();
            $table->dateTime('historical_approved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('finance_dividend_distribution_items', function (Blueprint $table): void {
            $table->dropForeign('fddi_hist_entered_by_fk');
            $table->dropForeign('fddi_hist_approved_by_fk');
            $table->dropColumn([
                'historical_original_gross_amount',
                'historical_dividend_per_share_rate',
                'historical_source_reference',
                'historical_approved_at',
            ]);
        });

        Schema::table('finance_dividend_distributions', function (Blueprint $table): void {
            $table->dropColumn('dividend_mode');
        });
    }
};
