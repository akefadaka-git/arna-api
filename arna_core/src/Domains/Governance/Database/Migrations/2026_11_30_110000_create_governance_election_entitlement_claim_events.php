<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The canonical entitlement claims table and appointment target scope
        // are already installed by the 2026_11_30_100000 and 100001 migrations.
        // This migration adds only the append-only state-transition evidence.
        if (!Schema::hasTable('governance_election_entitlement_claim_events')) {
            Schema::create('governance_election_entitlement_claim_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')
                    ->constrained('tenants', 'id', 'geece_tenant_fk')
                    ->restrictOnDelete();
                $table->unsignedBigInteger('election_id');
                $table->unsignedBigInteger('claim_id');
                $table->foreignId('actor_id')->nullable()
                    ->constrained('users', 'id', 'geece_actor_fk')
                    ->nullOnDelete();
                $table->string('event_type', 32);
                $table->string('from_status', 16)->nullable();
                $table->string('to_status', 16)->nullable();
                $table->text('reason')->nullable();
                $table->dateTime('occurred_at');
                $table->foreign(['tenant_id', 'election_id'], 'geece_election_fk')
                    ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
                $table->foreign('claim_id', 'geece_claim_fk')
                    ->references('id')->on('governance_election_entitlement_claims')->restrictOnDelete();
                $table->index(['tenant_id', 'claim_id', 'occurred_at'], 'geece_claim_time_ix');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('governance_election_entitlement_claim_events');
    }
};
