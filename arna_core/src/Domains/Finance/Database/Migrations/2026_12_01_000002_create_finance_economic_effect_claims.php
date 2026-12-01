<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_economic_effect_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('economic_effect_key', 191);
            $table->string('owner_source_type', 64);
            $table->string('owner_source_transaction_id', 128);
            $table->string('owner_source_event_id', 128);
            $table->string('effect_kind', 100);
            $table->char('payload_sha256', 64);
            $table->timestamp('claimed_at');
            $table->timestamps();
            $table->unique(
                ['tenant_id', 'economic_effect_key'],
                'finance_economic_effect_claim_unique'
            );
            $table->index(
                ['tenant_id', 'owner_source_type', 'owner_source_transaction_id'],
                'finance_economic_effect_owner_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_economic_effect_claims');
    }
};
