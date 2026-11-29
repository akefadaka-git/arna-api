<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_entity_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('legal_entity_id');
            $table->string('accounting_basis', 16)->default('accrual');
            $table->char('functional_currency', 3);
            $table->char('reporting_currency', 3);
            $table->unsignedTinyInteger('fiscal_year_start_month')->nullable();
            $table->unsignedTinyInteger('fiscal_year_start_day')->nullable();
            $table->string('calendar_system', 16)->default('gregorian');
            $table->string('status', 20)->default('setup_required');
            $table->timestamps();
            $table->unique(['tenant_id', 'legal_entity_id'], 'finance_entity_profiles_entity_unique');
            $table->foreign(['tenant_id', 'legal_entity_id'], 'finance_entity_profiles_entity_fk')
                ->references(['tenant_id', 'id'])->on('legal_entities')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_entity_profiles');
    }
};
