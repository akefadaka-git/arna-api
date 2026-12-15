<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_dividend_distributions', function (Blueprint $table): void {
            $table->decimal('eligible_share_quantity', 20, 4)->nullable()->default(null)->change();
            $table->decimal('withholding_total', 20, 4)->nullable()->default(null)->change();
            $table->decimal('net_total', 20, 4)->nullable()->default(null)->change();
            // Nullable for pre-A3.1 distributions: null explicitly identifies
            // legacy pro-rata records without inferring a mode from is_historical.
            $table->string('dividend_mode', 32)->nullable();
            $table->decimal('dividend_per_share_amount', 20, 4)->nullable();
            $table->string('dividend_per_share_evidence_reference', 500)->nullable();
            $table->string('eligibility_date_evidence_reference', 500)->nullable();
            $table->foreignId('dividend_per_share_approved_by')->nullable()->constrained('users', 'id', 'fdd_rate_approver_fk')->restrictOnDelete();
            $table->dateTime('dividend_per_share_approved_at')->nullable();
            $table->foreignId('eligibility_date_approved_by')->nullable()->constrained('users', 'id', 'fdd_eligibility_approver_fk')->restrictOnDelete();
            $table->dateTime('eligibility_date_approved_at')->nullable();
        });

        Schema::table('finance_dividend_distribution_items', function (Blueprint $table): void {
            $table->decimal('eligible_share_quantity', 20, 4)->nullable()->change();
            $table->decimal('weighted_share_quantity', 20, 4)->nullable()->default(null)->change();
            $table->decimal('withholding_amount', 20, 4)->nullable()->change();
            $table->decimal('net_amount', 20, 4)->nullable()->change();
            $table->decimal('historical_original_gross_amount', 20, 4)->nullable();
            $table->decimal('historical_dividend_per_share_rate', 20, 4)->nullable();
            $table->string('historical_source_reference', 150)->nullable();
            $table->string('historical_evidence_reference', 500)->nullable();
            $table->foreignId('historical_entered_by')->nullable()->constrained('users', 'id', 'fddi_hist_entered_fk')->restrictOnDelete();
            $table->foreignId('historical_approved_by')->nullable()->constrained('users', 'id', 'fddi_hist_approved_fk')->restrictOnDelete();
            $table->dateTime('historical_approved_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('finance_dividend_distribution_items')->whereNull('eligible_share_quantity')
            ->orWhereNull('withholding_amount')->orWhereNull('net_amount')->exists()
            || DB::table('finance_dividend_distributions')->whereNull('eligible_share_quantity')
                ->orWhereNull('withholding_total')->orWhereNull('net_total')->exists()) {
            throw new RuntimeException('Cannot roll back dividend-mode schema while manual historical records contain intentionally unknown values.');
        }
        Schema::table('finance_dividend_distributions', function (Blueprint $table): void {
            $table->decimal('eligible_share_quantity', 20, 4)->nullable(false)->default(0)->change();
            $table->decimal('withholding_total', 20, 4)->nullable(false)->default(0)->change();
            $table->decimal('net_total', 20, 4)->nullable(false)->default(0)->change();
        });

        Schema::table('finance_dividend_distribution_items', function (Blueprint $table): void {
            $table->dropForeign('fddi_hist_entered_fk');
            $table->dropForeign('fddi_hist_approved_fk');
            $table->dropColumn(['historical_entered_by', 'historical_approved_by']);
            $table->dropColumn([
                'historical_original_gross_amount', 'historical_dividend_per_share_rate',
                'historical_source_reference', 'historical_evidence_reference', 'historical_approved_at',
            ]);
            $table->decimal('eligible_share_quantity', 20, 4)->nullable(false)->change();
            $table->decimal('weighted_share_quantity', 20, 4)->nullable(false)->default(0)->change();
            $table->decimal('withholding_amount', 20, 4)->nullable(false)->change();
            $table->decimal('net_amount', 20, 4)->nullable(false)->change();
        });

        Schema::table('finance_dividend_distributions', function (Blueprint $table): void {
            $table->dropForeign('fdd_rate_approver_fk');
            $table->dropForeign('fdd_eligibility_approver_fk');
            $table->dropColumn(['dividend_per_share_approved_by', 'eligibility_date_approved_by']);
            $table->dropColumn([
                'dividend_mode', 'dividend_per_share_amount', 'dividend_per_share_evidence_reference',
                'eligibility_date_evidence_reference', 'dividend_per_share_approved_at',
                'eligibility_date_approved_at',
            ]);
        });
    }
};
