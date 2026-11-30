<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_election_entitlement_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('election_id')->constrained('governance_elections')->restrictOnDelete();
            $table->foreignId('shareholder_id')->constrained('shareholders')->restrictOnDelete();
            $table->string('channel', 16);
            $table->foreignId('proxy_authorization_id')->nullable()
                ->constrained('governance_proxy_authorizations')->restrictOnDelete();
            $table->foreignId('source_snapshot_id')->nullable()
                ->constrained('governance_election_source_snapshots')->restrictOnDelete();
            $table->string('status', 16)->default('reserved');
            $table->foreignId('reserved_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('reserved_at');
            $table->foreignId('consumed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('consumed_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('revoked_at')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->timestamps();

            // One principal gets one channel claim per election. A revoked
            // reservation may be re-used for a replacement claim, but two
            // concurrent channels can never hold separate rows.
            $table->unique(
                ['tenant_id', 'election_id', 'shareholder_id'],
                'geec_tenant_election_shareholder_uq'
            );
            $table->index(
                ['tenant_id', 'proxy_authorization_id', 'channel', 'status'],
                'geec_proxy_status_ix'
            );
            $table->index(
                ['tenant_id', 'election_id', 'channel', 'status'],
                'geec_election_channel_status_ix'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('governance_election_entitlement_claims');
    }
};
