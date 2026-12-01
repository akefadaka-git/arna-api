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
            $table->unsignedBigInteger('election_id');
            $table->foreignId('shareholder_id')->constrained('shareholders')->restrictOnDelete();
            $table->string('channel', 16);
            $table->unsignedBigInteger('proxy_authorization_id')->nullable();
            $table->unsignedBigInteger('source_snapshot_id')->nullable();
            $table->string('status', 16)->default('reserved');
            $table->foreignId('reserved_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('reserved_at');
            $table->foreignId('consumed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('consumed_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('revoked_at')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'election_id', 'shareholder_id'],
                'geec_tenant_election_shareholder_uq'
            );
            $table->index(
                ['tenant_id', 'election_id', 'channel', 'status'],
                'geec_election_channel_status_ix'
            );
            $table->index(
                ['tenant_id', 'proxy_authorization_id', 'status'],
                'geec_proxy_status_ix'
            );
            $table->foreign('proxy_authorization_id', 'geec_proxy_auth_fk')
                ->references('id')->on('governance_proxy_authorizations')->restrictOnDelete();
            $table->foreign(['tenant_id', 'election_id'], 'geec_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign(['tenant_id', 'source_snapshot_id'], 'geec_snapshot_fk')
                ->references(['tenant_id', 'id'])->on('governance_election_source_snapshots')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('governance_election_entitlement_claims');
    }
};
