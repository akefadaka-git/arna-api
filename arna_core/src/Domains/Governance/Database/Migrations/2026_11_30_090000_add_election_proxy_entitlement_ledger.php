<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $addScopeType = !Schema::hasColumn('governance_proxy_authorizations', 'appointment_scope_type');
        $addScopeId = !Schema::hasColumn('governance_proxy_authorizations', 'appointment_scope_id');
        if ($addScopeType || $addScopeId) {
            Schema::table('governance_proxy_authorizations', function (Blueprint $table) use ($addScopeType, $addScopeId): void {
                if ($addScopeType) {
                    $table->string('appointment_scope_type', 16)->nullable()->after('authority_scope');
                }
                if ($addScopeId) {
                    $table->unsignedBigInteger('appointment_scope_id')->nullable()->after('appointment_scope_type');
                }
            });
        }
        $proxyIndexes = collect(Schema::getIndexes('governance_proxy_authorizations'));
        if (!$proxyIndexes->contains(static fn (array $index): bool => ($index['name'] ?? null) === 'gpa_tenant_target_status_ix')) {
            Schema::table('governance_proxy_authorizations', function (Blueprint $table): void {
                $table->index(
                    ['tenant_id', 'appointment_scope_type', 'appointment_scope_id', 'status'],
                    'gpa_tenant_target_status_ix'
                );
            });
        }

        if (!Schema::hasTable('governance_election_entitlement_claims')) {
        Schema::create('governance_election_entitlement_claims', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', 'id', 'geec_tenant_fk')->restrictOnDelete();
            $table->foreignId('election_id')->constrained('governance_elections', 'id', 'geec_election_fk')->restrictOnDelete();
            $table->foreignId('shareholder_id')->constrained('shareholders', 'id', 'geec_shareholder_fk')->restrictOnDelete();
            $table->string('channel', 16);
            $table->foreignId('proxy_authorization_id')->nullable()
                ->constrained('governance_proxy_authorizations', 'id', 'geec_proxy_fk')->restrictOnDelete();
            $table->foreignId('source_snapshot_id')->nullable()
                ->constrained('governance_election_source_snapshots', 'id', 'geec_snapshot_fk')->restrictOnDelete();
            $table->string('status', 16)->default('reserved');
            $table->foreignId('reserved_by')->constrained('users', 'id', 'geec_reserved_by_fk')->restrictOnDelete();
            $table->dateTime('reserved_at');
            $table->foreignId('consumed_by')->nullable()->constrained('users', 'id', 'geec_consumed_by_fk')->nullOnDelete();
            $table->dateTime('consumed_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users', 'id', 'geec_revoked_by_fk')->nullOnDelete();
            $table->dateTime('revoked_at')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->timestamps();
            $table->unique(
                ['tenant_id', 'election_id', 'shareholder_id'],
                'geec_one_channel_per_holder_uq'
            );
            $table->index(['tenant_id', 'election_id', 'channel', 'status'], 'geec_channel_status_ix');
            $table->index(['tenant_id', 'proxy_authorization_id', 'status'], 'geec_proxy_status_ix');
        });
        }

        if (!Schema::hasTable('governance_election_entitlement_claim_events')) {
        Schema::create('governance_election_entitlement_claim_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants', 'id', 'geece_tenant_fk')->restrictOnDelete();
            $table->foreignId('election_id')->constrained('governance_elections', 'id', 'geece_election_fk')->restrictOnDelete();
            $table->foreignId('claim_id')->constrained('governance_election_entitlement_claims', 'id', 'geece_claim_fk')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users', 'id', 'geece_actor_fk')->nullOnDelete();
            $table->string('event_type', 32);
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16)->nullable();
            $table->text('reason')->nullable();
            $table->dateTime('occurred_at');
            $table->index(['tenant_id', 'claim_id', 'occurred_at'], 'geece_claim_time_ix');
        });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('governance_election_entitlement_claim_events');
        Schema::dropIfExists('governance_election_entitlement_claims');

        if (Schema::hasTable('governance_proxy_authorizations')) {
            $indexes = collect(Schema::getIndexes('governance_proxy_authorizations'));
            if ($indexes->contains(static fn (array $index): bool => ($index['name'] ?? null) === 'gpa_tenant_target_status_ix')) {
                Schema::table('governance_proxy_authorizations', static function (Blueprint $table): void {
                    $table->dropIndex('gpa_tenant_target_status_ix');
                });
            }
            $hasScopeId = Schema::hasColumn('governance_proxy_authorizations', 'appointment_scope_id');
            $hasScopeType = Schema::hasColumn('governance_proxy_authorizations', 'appointment_scope_type');
            if ($hasScopeId || $hasScopeType) {
                Schema::table('governance_proxy_authorizations', static function (Blueprint $table) use ($hasScopeId, $hasScopeType): void {
                    if ($hasScopeId) $table->dropColumn('appointment_scope_id');
                    if ($hasScopeType) $table->dropColumn('appointment_scope_type');
                });
            }
        }
    }
};
