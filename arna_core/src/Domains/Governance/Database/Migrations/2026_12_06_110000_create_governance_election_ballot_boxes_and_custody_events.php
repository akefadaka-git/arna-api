<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_election_ballot_boxes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->string('state', 24)->default('open');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('current_custodian_user_id');
            $table->string('seal_reference', 160);
            $table->json('closure_counts')->nullable();
            $table->char('closure_digest', 64)->nullable();
            $table->unsignedBigInteger('closure_proposed_by')->nullable();
            $table->dateTime('closure_proposed_at', 6)->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->dateTime('closed_at', 6)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id'], 'ge_box_tenant_election_uq');
            $table->unique(['tenant_id', 'id'], 'ge_box_tenant_id_uq');
            $table->foreign(['tenant_id', 'election_id'], 'ge_box_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign('current_custodian_user_id', 'ge_box_custodian_fk')
                ->references('id')->on('users')->restrictOnDelete();
            $table->foreign('closure_proposed_by', 'ge_box_proposed_fk')
                ->references('id')->on('users')->restrictOnDelete();
            $table->foreign('closed_by', 'ge_box_closed_fk')
                ->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'state'], 'ge_box_state_idx');
        });

        Schema::create('governance_election_custody_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('ballot_box_id');
            $table->unsignedInteger('sequence');
            $table->string('event_type', 32);
            $table->unsignedBigInteger('actor_user_id');
            $table->unsignedBigInteger('from_custodian_user_id')->nullable();
            $table->unsignedBigInteger('to_custodian_user_id')->nullable();
            $table->string('seal_reference', 160)->nullable();
            $table->json('count_snapshot')->nullable();
            $table->char('previous_hash', 64)->nullable();
            $table->char('event_hash', 64);
            $table->dateTime('occurred_at', 6);
            $table->timestamps();
            $table->unique(['tenant_id', 'ballot_box_id', 'sequence'], 'ge_custody_seq_uq');
            $table->foreign(['tenant_id', 'election_id'], 'ge_custody_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign(['tenant_id', 'ballot_box_id'], 'ge_custody_box_fk')
                ->references(['tenant_id', 'id'])->on('governance_election_ballot_boxes')->restrictOnDelete();
            $table->foreign('actor_user_id', 'ge_custody_actor_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('from_custodian_user_id', 'ge_custody_from_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('to_custodian_user_id', 'ge_custody_to_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'occurred_at'], 'ge_custody_time_idx');
        });
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            throw new \\LogicException('Ballot-box custody schema is forward-only; recover through a verified database backup.');
        }
        Schema::dropIfExists('governance_election_custody_events');
        Schema::dropIfExists('governance_election_ballot_boxes');
    }
};
