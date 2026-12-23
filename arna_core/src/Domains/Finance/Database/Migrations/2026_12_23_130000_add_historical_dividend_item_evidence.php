<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_dividend_distribution_items', function (Blueprint $table): void {
            $table->string('historical_evidence_reference', 500)->nullable();
            $table->string('historical_import_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('finance_dividend_distribution_items', function (Blueprint $table): void {
            $table->dropColumn(['historical_evidence_reference', 'historical_import_reason']);
        });
    }
};
