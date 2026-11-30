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

        $indexes = collect(Schema::getIndexes('governance_proxy_authorizations'));
        if (!$indexes->contains(static fn (array $index): bool => ($index['name'] ?? null) === 'gpa_tenant_target_status_ix')) {
            Schema::table('governance_proxy_authorizations', function (Blueprint $table): void {
                $table->index(
                    ['tenant_id', 'appointment_scope_type', 'appointment_scope_id', 'status'],
                    'gpa_tenant_target_status_ix'
                );
            });
        }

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
                    if ($hasScopeId) {
                        $table->dropColumn('appointment_scope_id');
                    }
                    if ($hasScopeType) {
                        $table->dropColumn('appointment_scope_type');
                    }
                });
            }
        }
    }
};
