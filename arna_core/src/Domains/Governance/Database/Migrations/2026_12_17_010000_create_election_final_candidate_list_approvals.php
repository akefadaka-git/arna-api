<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_election_final_candidate_list_approvals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedInteger('version');
            $table->string('decision', 16);
            $table->date('meeting_date');
            $table->string('minutes_reference', 160);
            $table->string('resolution_number', 120);
            $table->string('authority_reference', 200);
            $table->string('nomination_closure_reference', 200);
            $table->string('eligibility_reference', 200);
            $table->string('cases_reference', 200);
            $table->json('candidate_ids');
            $table->json('candidate_snapshot');
            $table->char('candidate_snapshot_digest', 64);
            $table->json('attestations');
            $table->string('rationale', 2000);
            $table->unsignedBigInteger('recorded_by_user_id');
            $table->dateTime('recorded_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'election_id', 'version'], 'gov_final_list_approval_version_uq');
            $table->unique(['tenant_id', 'election_id', 'id'], 'gov_final_list_approval_tenant_id_uq');
            $table->foreign(['tenant_id', 'election_id'], 'gov_final_list_approval_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign('recorded_by_user_id', 'gov_final_list_approval_actor_fk')
                ->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'decision'], 'gov_final_list_approval_decision_idx');
        });
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            Schema::dropIfExists('governance_election_final_candidate_list_approvals');
            return;
        }

        throw new LogicException('Form 04 final candidate-list approval is forward-only in production; recover through a verified database backup.');
    }
};
