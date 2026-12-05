<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('governance_election_manual_ballots', function (Blueprint $t): void {
   $t->id(); $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
   $t->unsignedBigInteger('election_id'); $t->string('serial_prefix',16); $t->unsignedInteger('serial_sequence');
   $t->string('ballot_serial',40); $t->string('status',24)->default('available');
   $t->string('polling_station_code',40)->nullable();
   $t->foreignId('current_custodian_id')->nullable()->constrained('users')->restrictOnDelete();
   $t->dateTime('issued_at')->nullable(); $t->dateTime('returned_at')->nullable();
   $t->dateTime('spoiled_at')->nullable(); $t->text('spoiled_reason')->nullable();
   $t->unsignedBigInteger('replacement_for_ballot_id')->nullable();
   $t->foreignId('created_by')->constrained('users')->restrictOnDelete(); $t->timestamps();
   $t->unique(['tenant_id','election_id','ballot_serial'],'gema_tenant_election_serial_uq');
   $t->unique(['tenant_id','election_id','serial_prefix','serial_sequence'],'gema_serial_sequence_uq');
   $t->unique('replacement_for_ballot_id','gema_replacement_source_uq');
   $t->unique(['tenant_id','election_id','id'],'gema_tenant_election_id_uq');
   $t->index(['tenant_id','election_id','status'],'gema_election_status_ix');
   $t->foreign(['tenant_id','election_id'],'gema_election_fk')->references(['tenant_id','id'])->on('governance_elections')->restrictOnDelete();
   $t->foreign(['tenant_id','election_id','replacement_for_ballot_id'],'gema_replacement_fk')->references(['tenant_id','election_id','id'])->on('governance_election_manual_ballots')->restrictOnDelete();
  });
  Schema::create('governance_election_manual_ballot_custody_events', function (Blueprint $t): void {
   $t->id(); $t->unsignedBigInteger('tenant_id');
   $t->unsignedBigInteger('election_id'); $t->unsignedBigInteger('ballot_id');
   $t->string('event_type',32); $t->string('from_status',24)->nullable(); $t->string('to_status',24)->nullable();
   $t->string('polling_station_code',40)->nullable();
   $t->unsignedBigInteger('from_custodian_id')->nullable();
   $t->unsignedBigInteger('to_custodian_id')->nullable();
   $t->unsignedBigInteger('actor_id'); $t->text('reason')->nullable();
   $t->unsignedBigInteger('replacement_ballot_id')->nullable(); $t->json('metadata')->nullable();
   $t->dateTime('occurred_at'); $t->timestamp('created_at')->useCurrent();
   $t->foreign('tenant_id','gemace_tenant_fk')->references('id')->on('tenants')->restrictOnDelete();
   $t->foreign('from_custodian_id','gemace_from_custodian_fk')->references('id')->on('users')->restrictOnDelete();
   $t->foreign('to_custodian_id','gemace_to_custodian_fk')->references('id')->on('users')->restrictOnDelete();
   $t->foreign('actor_id','gemace_actor_fk')->references('id')->on('users')->restrictOnDelete();
   $t->foreign(['tenant_id','election_id'],'gemace_election_fk')->references(['tenant_id','id'])->on('governance_elections')->restrictOnDelete();
   $t->foreign(['tenant_id','election_id','ballot_id'],'gemace_ballot_fk')->references(['tenant_id','election_id','id'])->on('governance_election_manual_ballots')->restrictOnDelete();
   $t->foreign(['tenant_id','election_id','replacement_ballot_id'],'gemace_replacement_fk')->references(['tenant_id','election_id','id'])->on('governance_election_manual_ballots')->restrictOnDelete();
   $t->index(['tenant_id','election_id','occurred_at'],'gemace_election_time_ix');
   $t->index(['tenant_id','ballot_id','id'],'gemace_ballot_event_ix');
  });
 }
 public function down(): void {
  Schema::dropIfExists('governance_election_manual_ballot_custody_events');
  Schema::dropIfExists('governance_election_manual_ballots');
 }
};