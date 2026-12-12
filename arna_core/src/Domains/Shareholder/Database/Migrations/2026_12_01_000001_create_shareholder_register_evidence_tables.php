<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preserve provenance for source material used to reconcile the statutory
 * shareholder register. This stores references and attestations, not files,
 * legal conclusions, shareholder balances, or election eligibility.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shareholder_register_evidence', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('evidence_type', 48);
            $table->string('source_reference', 160);
            $table->string('issuer_name', 255);
            $table->string('source_document_reference', 160)->nullable();
            $table->char('source_sha256', 64)->nullable();
            $table->string('source_page_reference', 160)->nullable();
            $table->date('source_record_date')->nullable();
            $table->dateTime('received_at');
            $table->unsignedBigInteger('submitted_by');
            $table->string('status', 32)->default('pending_verification');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['tenant_id', 'source_reference'], 'shareholder_register_evidence_source_uq');
            $table->index(['tenant_id', 'status', 'id'], 'shareholder_register_evidence_status_idx');
            $table->index(['tenant_id', 'evidence_type', 'source_record_date'], 'shareholder_register_evidence_type_date_idx');
        });

        Schema::create('shareholder_register_evidence_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('evidence_id')
                ->constrained('shareholder_register_evidence')
                ->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('decision_type', 24);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->unsignedBigInteger('actor_user_id');
            $table->text('note');
            $table->char('source_sha256', 64)->nullable();
            $table->dateTime('created_at');

            $table->unique(['evidence_id', 'sequence'], 'shareholder_register_evidence_decision_seq_uq');
            $table->index(['tenant_id', 'evidence_id'], 'shareholder_register_evidence_decision_tenant_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shareholder_register_evidence_decisions');
        Schema::dropIfExists('shareholder_register_evidence');
    }
};
