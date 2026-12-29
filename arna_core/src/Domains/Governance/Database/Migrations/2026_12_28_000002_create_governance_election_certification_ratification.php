<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_election_certification_evidence', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->string('evidence_type', 40);
            $table->unsignedBigInteger('document_id');
            $table->char('content_sha256', 64);
            $table->string('source_reference', 200);
            $table->string('status', 24)->default('pending_verification');
            $table->unsignedBigInteger('recorded_by');
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->dateTime('verified_at')->nullable();
            $table->string('verification_reason', 2000)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'evidence_type', 'document_id'], 'gece_evidence_document_uq');
            $table->unique(['tenant_id', 'election_id', 'id'], 'gece_evidence_tenant_id_uq');
            $table->foreign(['tenant_id', 'election_id'], 'gece_evidence_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign('recorded_by', 'gece_evidence_recorder_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('verified_by', 'gece_evidence_verifier_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'evidence_type', 'status'], 'gece_evidence_status_idx');
        });

        Schema::create('governance_election_certifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedInteger('version');
            $table->string('status', 24)->default('prepared');
            $table->char('candidate_snapshot_digest', 64);
            $table->char('evidence_manifest_digest', 64);
            $table->json('evidence_manifest');
            $table->unsignedBigInteger('prepared_by');
            $table->dateTime('prepared_at');
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->string('decision', 24)->nullable();
            $table->string('decision_reason', 2000)->nullable();
            $table->unsignedInteger('quorum_required')->nullable();
            $table->json('approving_member_ids')->nullable();
            $table->string('quorum_reference', 200)->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->dateTime('verified_at')->nullable();
            $table->string('verification_reason', 2000)->nullable();
            $table->char('certification_digest', 64)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'version'], 'gec_version_uq');
            $table->unique(['tenant_id', 'election_id', 'id'], 'gec_tenant_id_uq');
            $table->foreign(['tenant_id', 'election_id'], 'gec_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign('prepared_by', 'gec_preparer_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('decided_by', 'gec_decider_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('verified_by', 'gec_verifier_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'status'], 'gec_status_idx');
        });

        Schema::create('governance_election_ratifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('certification_id');
            $table->unsignedInteger('version');
            $table->string('status', 24);
            $table->string('idempotency_key', 100);
            $table->char('request_digest', 64);
            $table->unsignedBigInteger('resolution_evidence_id');
            $table->string('resolution_reference', 200);
            $table->unsignedInteger('quorum_required');
            $table->json('approving_member_ids');
            $table->unsignedBigInteger('decided_by');
            $table->string('decision_reason', 2000);
            $table->dateTime('decided_at');
            $table->char('ratification_digest', 64);
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'version'], 'ger_version_uq');
            $table->unique(['tenant_id', 'election_id', 'id'], 'ger_tenant_id_uq');
            $table->unique(['tenant_id', 'election_id', 'idempotency_key'], 'ger_idempotency_uq');
            $table->foreign(['tenant_id', 'election_id'], 'ger_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign(['tenant_id', 'election_id', 'certification_id'], 'ger_certification_fk')
                ->references(['tenant_id', 'election_id', 'id'])->on('governance_election_certifications')->restrictOnDelete();
            $table->foreign(['tenant_id', 'election_id', 'resolution_evidence_id'], 'ger_resolution_evidence_fk')
                ->references(['tenant_id', 'election_id', 'id'])->on('governance_election_certification_evidence')->restrictOnDelete();
            $table->foreign('decided_by', 'ger_decider_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'status'], 'ger_status_idx');
        });

        Schema::create('governance_election_certification_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->string('aggregate_type', 24);
            $table->unsignedBigInteger('aggregate_id');
            $table->unsignedInteger('sequence');
            $table->string('event_type', 40);
            $table->unsignedBigInteger('actor_user_id');
            $table->json('payload');
            $table->char('previous_event_digest', 64)->nullable();
            $table->char('event_digest', 64);
            $table->dateTime('occurred_at');
            $table->unique(['tenant_id', 'election_id', 'aggregate_type', 'aggregate_id', 'sequence'], 'gece_event_sequence_uq');
            $table->foreign(['tenant_id', 'election_id'], 'gece_event_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign('actor_user_id', 'gece_event_actor_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'aggregate_type', 'aggregate_id'], 'gece_event_aggregate_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('governance_election_certification_events');
        Schema::dropIfExists('governance_election_ratifications');
        Schema::dropIfExists('governance_election_certifications');
        Schema::dropIfExists('governance_election_certification_evidence');
    }
};
