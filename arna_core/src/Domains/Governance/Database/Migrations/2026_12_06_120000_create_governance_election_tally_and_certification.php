<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_election_tally_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedInteger('revision');
            $table->string('record_type', 16);
            $table->unsignedBigInteger('parent_record_id')->nullable();
            $table->string('state', 20)->default('pending_review');
            $table->json('reconciliation');
            $table->json('candidate_tallies');
            $table->char('ballot_set_digest', 64);
            $table->string('tally_sheet_reference', 200);
            $table->string('teller_signature_reference', 200);
            $table->unsignedBigInteger('prepared_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->text('preparation_reason');
            $table->char('record_digest', 64);
            $table->dateTime('prepared_at', 6);
            $table->dateTime('approved_at', 6)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'id'], 'ge_tally_tenant_id_uq');
            $table->unique(['tenant_id', 'election_id', 'revision'], 'ge_tally_revision_uq');
            $table->foreign(['tenant_id', 'election_id'], 'ge_tally_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign(['tenant_id', 'election_id', 'parent_record_id'], 'ge_tally_parent_fk')
                ->references(['tenant_id', 'election_id', 'id'])->on('governance_election_tally_records')->restrictOnDelete();
            $table->foreign('prepared_by', 'ge_tally_prepared_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('approved_by', 'ge_tally_approved_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'state'], 'ge_tally_state_idx');
        });

        Schema::create('governance_election_certifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('tally_record_id');
            $table->string('state', 20)->default('certified');
            $table->unsignedBigInteger('certified_by');
            $table->string('evidence_reference', 200);
            $table->text('certification_reason');
            $table->char('tally_digest', 64);
            $table->char('certificate_digest', 64);
            $table->dateTime('certified_at', 6);
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id'], 'ge_cert_election_uq');
            $table->foreign(['tenant_id', 'election_id', 'tally_record_id'], 'ge_cert_tally_fk')
                ->references(['tenant_id', 'election_id', 'id'])->on('governance_election_tally_records')->restrictOnDelete();
            $table->foreign('certified_by', 'ge_cert_actor_fk')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            throw new \LogicException('Tally and certification schema is forward-only; recover through a verified database backup.');
        }
        Schema::dropIfExists('governance_election_certifications');
        Schema::dropIfExists('governance_election_tally_records');
    }
};
