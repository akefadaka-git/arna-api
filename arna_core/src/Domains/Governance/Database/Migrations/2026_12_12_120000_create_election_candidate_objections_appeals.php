<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_election_candidate_case_windows', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->string('case_type', 16);
            $table->string('status', 16)->default('draft');
            $table->dateTime('opens_at');
            $table->dateTime('closes_at');
            $table->string('rule_set_version', 80);
            $table->string('rule_set_digest', 64);
            $table->string('authority_reference', 200);
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('opened_by')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->dateTime('opened_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->string('closure_reason', 2000)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'case_type'], 'gov_candidate_case_window_uq');
            $table->unique(['tenant_id', 'election_id', 'id'], 'gov_candidate_case_window_tenant_id_uq');
            $table->foreign(['tenant_id', 'election_id'], 'gov_candidate_case_window_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign('created_by', 'gov_candidate_case_window_creator_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'case_type', 'status', 'opens_at', 'closes_at'], 'gov_candidate_case_window_status_idx');
        });

        Schema::create('governance_election_candidate_case_window_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('window_id');
            $table->unsignedInteger('sequence');
            $table->string('event_type', 32);
            $table->unsignedBigInteger('actor_user_id');
            $table->json('payload')->nullable();
            $table->dateTime('occurred_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'window_id', 'sequence'], 'gov_candidate_case_window_event_seq_uq');
            $table->foreign(['tenant_id', 'election_id'], 'gov_candidate_case_window_event_election_fk')
                ->references(['tenant_id', 'election_id'])->on('governance_election_candidate_case_windows')->restrictOnDelete();
            $table->foreign('actor_user_id', 'gov_candidate_case_window_event_actor_fk')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('governance_election_candidate_cases', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('candidate_id');
            $table->unsignedBigInteger('filer_person_id');
            $table->unsignedBigInteger('filed_by_user_id');
            $table->string('case_type', 16);
            $table->string('status', 24)->default('submitted');
            $table->string('idempotency_key', 100);
            $table->string('payload_digest', 64);
            $table->string('rule_set_version', 80);
            $table->string('rule_set_digest', 64);
            $table->string('authority_reference', 200);
            $table->text('grounds');
            $table->dateTime('filed_at');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'case_type', 'filed_by_user_id', 'idempotency_key'], 'gov_candidate_case_idempotency_uq');
            $table->unique(['tenant_id', 'election_id', 'id'], 'gov_candidate_case_tenant_id_uq');
            $table->foreign(['tenant_id', 'election_id', 'candidate_id'], 'gov_candidate_case_candidate_fk')
                ->references(['tenant_id', 'election_id', 'id'])->on('governance_election_candidates')->restrictOnDelete();
            $table->foreign('filer_person_id', 'gov_candidate_case_person_fk')->references('id')->on('people')->restrictOnDelete();
            $table->foreign('filed_by_user_id', 'gov_candidate_case_filer_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'case_type', 'status'], 'gov_candidate_case_status_idx');
            $table->index(['tenant_id', 'election_id', 'candidate_id'], 'gov_candidate_case_candidate_idx');
        });

        Schema::create('governance_election_candidate_case_evidence', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('case_id');
            $table->unsignedBigInteger('file_id');
            $table->string('evidence_type', 32);
            $table->string('metadata_digest', 64);
            $table->unsignedBigInteger('attached_by_user_id');
            $table->dateTime('attached_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'case_id', 'file_id'], 'gov_candidate_case_evidence_uq');
            $table->foreign(['tenant_id', 'election_id', 'case_id'], 'gov_candidate_case_evidence_case_fk')
                ->references(['tenant_id', 'election_id', 'id'])->on('governance_election_candidate_cases')->restrictOnDelete();
            $table->foreign('attached_by_user_id', 'gov_candidate_case_evidence_actor_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'case_id'], 'gov_candidate_case_evidence_idx');
        });

        Schema::create('governance_election_candidate_case_decisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('case_id');
            $table->string('outcome', 16);
            $table->string('rationale', 2000);
            $table->json('evidence_references');
            $table->unsignedBigInteger('decided_by_user_id');
            $table->unsignedInteger('aggregate_version');
            $table->dateTime('decided_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'case_id', 'aggregate_version'], 'gov_candidate_case_decision_version_uq');
            $table->foreign(['tenant_id', 'election_id', 'case_id'], 'gov_candidate_case_decision_case_fk')
                ->references(['tenant_id', 'election_id', 'id'])->on('governance_election_candidate_cases')->restrictOnDelete();
            $table->foreign('decided_by_user_id', 'gov_candidate_case_decision_actor_fk')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('governance_election_candidate_case_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('case_id');
            $table->unsignedInteger('sequence');
            $table->string('event_type', 48);
            $table->unsignedBigInteger('actor_user_id');
            $table->json('payload')->nullable();
            $table->dateTime('occurred_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'case_id', 'sequence'], 'gov_candidate_case_event_seq_uq');
            $table->foreign(['tenant_id', 'election_id', 'case_id'], 'gov_candidate_case_event_case_fk')
                ->references(['tenant_id', 'election_id', 'id'])->on('governance_election_candidate_cases')->restrictOnDelete();
            $table->foreign('actor_user_id', 'gov_candidate_case_event_actor_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'case_id', 'occurred_at'], 'gov_candidate_case_event_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('governance_election_candidate_case_events');
        Schema::dropIfExists('governance_election_candidate_case_window_events');
        Schema::dropIfExists('governance_election_candidate_case_decisions');
        Schema::dropIfExists('governance_election_candidate_case_evidence');
        Schema::dropIfExists('governance_election_candidate_cases');
        Schema::dropIfExists('governance_election_candidate_case_windows');
    }
};
