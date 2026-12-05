<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('governance_online_vote_credentials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('shareholder_id');
            $table->char('credential_hash', 64)->unique();
            $table->string('status', 16)->default('issued');
            $table->dateTime('issued_at');
            $table->dateTime('expires_at');
            $table->dateTime('consumed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'shareholder_id'], 'gov_ovc_elect_share_uq');
            $table->foreign(['tenant_id', 'election_id'], 'gov_ovc_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign('shareholder_id')->references('id')->on('shareholders')->restrictOnDelete();
        });

        Schema::create('governance_online_ballots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('election_id');
            // Deliberately no shareholder, user, credential or entitlement foreign key.
            $table->longText('encrypted_selections');
            $table->char('receipt_hash', 64)->unique();
            $table->char('idempotency_hash', 64);
            $table->dateTime('cast_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'idempotency_hash'], 'gov_ovb_idem_uq');
            $table->foreign(['tenant_id', 'election_id'], 'gov_ovb_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
        });

        Schema::create('governance_online_vote_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('election_id');
            $table->string('event_type', 32);
            $table->char('evidence_digest', 64);
            $table->dateTime('occurred_at');
            $table->index(['tenant_id', 'election_id', 'id'], 'gov_ove_election_event_ix');
            $table->foreign(['tenant_id', 'election_id'], 'gov_ove_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('governance_online_vote_events');
        Schema::dropIfExists('governance_online_ballots');
        Schema::dropIfExists('governance_online_vote_credentials');
    }
};
