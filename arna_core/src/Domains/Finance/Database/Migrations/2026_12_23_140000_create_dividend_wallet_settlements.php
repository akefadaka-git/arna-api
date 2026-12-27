<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_shareholder_dividend_payables', function (Blueprint $table): void {
            $table->decimal('wallet_credited_amount', 20, 4)->default(0)->after('reinvested_amount');
        });

        Schema::create('finance_dividend_wallet_settlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', 'id', 'fdws_tenant_fk')->restrictOnDelete();
            $table->foreignId('legal_entity_id')->constrained('legal_entities', 'id', 'fdws_entity_fk')->restrictOnDelete();
            $table->foreignId('distribution_id')->constrained('finance_dividend_distributions', 'id', 'fdws_dist_fk')->restrictOnDelete();
            $table->foreignId('distribution_item_id')->constrained('finance_dividend_distribution_items', 'id', 'fdws_item_fk')->restrictOnDelete();
            $table->foreignId('payable_id')->constrained('finance_shareholder_dividend_payables', 'id', 'fdws_payable_fk')->restrictOnDelete();
            $table->foreignId('shareholder_id')->constrained('shareholders', 'id', 'fdws_holder_fk')->restrictOnDelete();
            $table->foreignId('wallet_id')->constrained('wallets', 'id', 'fdws_wallet_fk')->restrictOnDelete();
            $table->decimal('amount', 20, 4);
            $table->date('effective_date');
            $table->string('settlement_reference', 150);
            $table->string('evidence_reference', 500);
            $table->string('idempotency_key', 128);
            $table->string('status', 20)->default('processing');
            $table->foreignId('wallet_entry_id')->nullable()->constrained('wallet_entries', 'id', 'fdws_wallet_entry_fk')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries', 'id', 'fdws_journal_entry_fk')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users', 'id', 'fdws_created_by_fk')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users', 'id', 'fdws_posted_by_fk')->restrictOnDelete();
            $table->dateTime('posted_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users', 'id', 'fdws_reversed_by_fk')->restrictOnDelete();
            $table->dateTime('reversed_at')->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->foreignId('reversal_wallet_entry_id')->nullable()->constrained('wallet_entries', 'id', 'fdws_rev_wallet_entry_fk')->restrictOnDelete();
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries', 'id', 'fdws_rev_journal_entry_fk')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'idempotency_key'], 'fdws_idempotency_uq');
            $table->unique(['tenant_id', 'settlement_reference'], 'fdws_reference_uq');
            $table->unique('wallet_entry_id', 'fdws_wallet_entry_uq');
            $table->unique('journal_entry_id', 'fdws_journal_entry_uq');
            $table->index(['tenant_id', 'payable_id', 'status'], 'fdws_payable_status_ix');
            $table->index(['tenant_id', 'distribution_item_id', 'status'], 'fdws_item_status_ix');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_dividend_wallet_settlements');
        Schema::table('finance_shareholder_dividend_payables', function (Blueprint $table): void {
            $table->dropColumn('wallet_credited_amount');
        });
    }
};
