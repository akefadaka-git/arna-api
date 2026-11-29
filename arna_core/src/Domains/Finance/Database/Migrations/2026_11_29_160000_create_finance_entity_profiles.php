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
        if (Schema::hasTable('finance_entity_profiles')) {
            throw new RuntimeException('FIN-01 preflight failed: finance_entity_profiles already exists; reconcile its schema before migrating.');
        }

        $invalidEntities = DB::table('legal_entities')
            ->whereNull('base_currency')
            ->orWhereNotIn('base_currency', ['ETB'])
            ->orderBy('id')
            ->limit(25)
            ->pluck('id')
            ->all();

        if ($invalidEntities !== []) {
            throw new RuntimeException(
                'FIN-01 preflight failed: legal entities have missing or unsupported base_currency values; entity IDs: '
                . implode(',', $invalidEntities)
            );
        }

        Schema::create('finance_entity_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('legal_entity_id');
            $table->string('accounting_basis', 24)->nullable();
            $table->char('functional_currency_code', 3)->nullable();
            $table->char('reporting_currency_code', 3)->nullable();
            $table->string('transaction_currency_mode', 24)->default('base_only');
            $table->string('profile_status', 24)->default('setup_required');
            $table->unsignedTinyInteger('fiscal_year_start_month')->nullable();
            $table->unsignedTinyInteger('fiscal_year_start_day')->nullable();
            $table->string('fiscal_calendar_policy_version', 64)->nullable();
            $table->string('tax_profile_status', 24)->default('unconfigured');
            $table->string('tax_policy_version', 64)->nullable();
            $table->string('document_numbering_policy_version', 64)->nullable();
            $table->string('approval_status', 24)->default('pending');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('approval_authority_reference', 128)->nullable();
            $table->string('approval_policy_version', 64)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'legal_entity_id'], 'finance_entity_profiles_entity_unique');
            $table->foreign(['tenant_id', 'legal_entity_id'], 'finance_entity_profiles_entity_fk')
                ->references(['tenant_id', 'id'])->on('legal_entities')->restrictOnDelete();
            $table->index(['tenant_id', 'profile_status'], 'finance_entity_profiles_status_idx');
        });

        DB::table('legal_entities')->orderBy('id')->chunkById(500, function ($entities): void {
            foreach ($entities as $entity) {
                DB::table('finance_entity_profiles')->insert([
                    'tenant_id' => $entity->tenant_id,
                    'legal_entity_id' => $entity->id,
                    'accounting_basis' => null,
                    'functional_currency_code' => $entity->base_currency,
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
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_entity_profiles');
    }
};
