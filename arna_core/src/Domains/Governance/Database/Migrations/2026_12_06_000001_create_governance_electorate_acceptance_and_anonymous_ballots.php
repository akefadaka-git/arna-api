<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_election_electorate_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreign('tenant_id', 'ge_ea_tenant_fk')->references('id')->on('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('snapshot_id');
            $table->unsignedInteger('snapshot_version');
            $table->char('snapshot_source_digest', 64);
            $table->char('snapshot_manifest_digest', 64);
            $table->json('authority_evidence');
            $table->json('legal_evidence');
            $table->string('state', 24)->default('pending_review');
            $table->unsignedBigInteger('prepared_by');
            $table->foreign('prepared_by', 'ge_ea_prepared_fk')->references('id')->on('users')->restrictOnDelete();
            $table->dateTime('prepared_at_utc', 6);
            $table->unsignedBigInteger('accepted_by')->nullable();
            $table->foreign('accepted_by', 'ge_ea_accepted_fk')->references('id')->on('users')->restrictOnDelete();
            $table->dateTime('accepted_at_utc', 6)->nullable();
            $table->text('acceptance_reason')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'ge_electorate_accept_tenant_id_uq');
            $table->unique(['tenant_id', 'election_id', 'snapshot_id'], 'ge_electorate_accept_snapshot_uq');
            $table->foreign(['tenant_id', 'election_id'], 'ge_ea_election_fk')->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign(['tenant_id', 'snapshot_id'], 'ge_ea_snapshot_fk')->references(['tenant_id', 'id'])->on('governance_election_source_snapshots')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'state'], 'ge_electorate_accept_state_idx');
        });

        // Identity-side one-time credential ledger. No ballot or choice fields belong here.
        Schema::create('governance_election_ballot_credentials', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreign('tenant_id', 'ge_bc_tenant_fk')->references('id')->on('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('acceptance_id');
            $table->unsignedBigInteger('entitlement_claim_id');
            $table->char('credential_verifier', 64);
            $table->string('status', 20)->default('issued');
            $table->dateTime('issued_at_utc', 6);
            $table->dateTime('consumed_at_utc', 6)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'entitlement_claim_id'], 'ge_ballot_cred_entitlement_uq');
            $table->unique(['tenant_id', 'election_id', 'credential_verifier'], 'ge_ballot_cred_verifier_uq');
            $table->foreign(['tenant_id', 'election_id'], 'ge_bc_election_fk')->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign(['tenant_id', 'acceptance_id'], 'ge_bc_acceptance_fk')->references(['tenant_id', 'id'])->on('governance_election_electorate_acceptances')->restrictOnDelete();
            $table->foreign('entitlement_claim_id', 'ge_bc_claim_fk')->references('id')->on('governance_election_entitlement_claims')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'status'], 'ge_ballot_cred_status_idx');
        });

        // Anonymous ballot box. Deliberately no FK or column for credential, shareholder,
        // person, user, proxy, entitlement, session, IP, or request correlation.
        Schema::create('governance_election_anonymous_ballots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('election_id');
            $table->char('ballot_token', 64)->unique();
            $table->longText('encrypted_choice');
            $table->dateTime('cast_at_utc', 6);
            $table->string('ballot_state', 20)->default('cast');
            $table->timestamps();
            $table->index(['election_id', 'ballot_state'], 'ge_anon_ballot_election_state_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('governance_election_anonymous_ballots');
        Schema::dropIfExists('governance_election_ballot_credentials');
        Schema::dropIfExists('governance_election_electorate_acceptances');
    }
};
