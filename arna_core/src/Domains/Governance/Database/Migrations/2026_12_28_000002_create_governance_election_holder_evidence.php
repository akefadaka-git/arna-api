<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('governance_election_holder_eligibility_cases', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'ge_hec_tenant_id_uq');
            $table->unique(
                ['tenant_id', 'id', 'election_id', 'voter_register_id', 'source_snapshot_id', 'shareholder_id', 'holder_digest', 'source_digest', 'manifest_digest'],
                'ge_hec_evidence_binding_uq',
            );
        });

        Schema::create('governance_election_holder_evidence_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('voter_register_id');
            $table->unsignedBigInteger('source_snapshot_id');
            $table->unsignedBigInteger('holder_case_id');
            $table->unsignedBigInteger('shareholder_id');
            $table->char('holder_digest', 64);
            $table->char('source_digest', 64);
            $table->char('case_manifest_digest', 64);
            $table->string('evidence_class', 32);
            $table->string('document_type_code', 64);
            $table->string('issuer_label', 160)->nullable();
            $table->string('source_reference_token', 128)->nullable();
            $table->char('source_reference_hmac', 64)->nullable();
            $table->string('source_reference_hmac_key_version', 64)->nullable();
            $table->string('original_media_type', 127);
            $table->unsignedBigInteger('original_byte_length');
            $table->char('original_sha256', 64);
            $table->string('manifest_profile', 64)->default('arna-evidence-jcs-v1');
            $table->char('canonical_manifest_sha256', 64);
            $table->string('storage_provider', 32)->default('minio');
            $table->string('object_key', 384);
            $table->string('object_version_id', 128)->nullable();
            $table->string('encryption_profile', 64)->default('AES-256-GCM');
            $table->string('encryption_nonce', 32);
            $table->string('encryption_tag', 32);
            $table->string('encryption_aad_version', 32)->default('arna-evidence-aad-v1');
            $table->string('key_provider', 32)->default('vault-transit');
            $table->string('key_version', 128);
            $table->longText('wrapped_data_key');
            $table->string('retention_policy_code', 64);
            $table->string('retention_policy_version', 32);
            $table->date('retention_basis_date');
            $table->date('retain_until')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'ge_hevi_tenant_id_uq');
            $table->unique(['storage_provider', 'object_key', 'object_version_id'], 'ge_hevi_object_version_uq');
            $table->index(['tenant_id', 'holder_case_id'], 'ge_hevi_case_idx');
            $table->index(['tenant_id', 'evidence_class', 'retention_policy_code'], 'ge_hevi_retention_idx');

            $table->foreign(
                ['tenant_id', 'holder_case_id', 'election_id', 'voter_register_id', 'source_snapshot_id', 'shareholder_id', 'holder_digest', 'source_digest', 'case_manifest_digest'],
                'ge_hevi_case_binding_fk',
            )
                ->references(['tenant_id', 'id', 'election_id', 'voter_register_id', 'source_snapshot_id', 'shareholder_id', 'holder_digest', 'source_digest', 'manifest_digest'])
                ->on('governance_election_holder_eligibility_cases')
                ->restrictOnDelete();
        });

        Schema::create('governance_election_holder_evidence_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('evidence_item_id');
            $table->unsignedInteger('sequence');
            $table->string('event_type', 40);
            $table->unsignedBigInteger('actor_id');
            $table->dateTime('occurred_at_utc', 6);
            $table->string('payload_profile', 64)->default('arna-event-jcs-v1');
            $table->string('event_schema_version', 32)->default('1');
            $table->longText('payload_json');
            $table->char('prior_event_digest', 64)->nullable();
            $table->char('event_digest', 64);
            $table->timestamps();

            $table->unique(['tenant_id', 'evidence_item_id', 'sequence'], 'ge_heve_sequence_uq');
            $table->index(['tenant_id', 'event_type', 'occurred_at_utc'], 'ge_heve_type_time_idx');
            $table->foreign(['tenant_id', 'evidence_item_id'], 'ge_heve_item_fk')
                ->references(['tenant_id', 'id'])
                ->on('governance_election_holder_evidence_items')
                ->restrictOnDelete();
        });

        $this->installImmutabilityGuards();
    }

    private function installImmutabilityGuards(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared("CREATE TRIGGER ge_hevi_bu BEFORE UPDATE ON governance_election_holder_evidence_items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Holder evidence metadata is immutable'");
            DB::unprepared("CREATE TRIGGER ge_hevi_bd BEFORE DELETE ON governance_election_holder_evidence_items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Holder evidence metadata is append-only'");
            DB::unprepared("CREATE TRIGGER ge_heve_bu BEFORE UPDATE ON governance_election_holder_evidence_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Holder evidence events are immutable'");
            DB::unprepared("CREATE TRIGGER ge_heve_bd BEFORE DELETE ON governance_election_holder_evidence_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Holder evidence events are append-only'");
            return;
        }

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER ge_hevi_bu BEFORE UPDATE ON governance_election_holder_evidence_items BEGIN SELECT RAISE(ABORT, 'Holder evidence metadata is immutable'); END");
            DB::unprepared("CREATE TRIGGER ge_hevi_bd BEFORE DELETE ON governance_election_holder_evidence_items BEGIN SELECT RAISE(ABORT, 'Holder evidence metadata is append-only'); END");
            DB::unprepared("CREATE TRIGGER ge_heve_bu BEFORE UPDATE ON governance_election_holder_evidence_events BEGIN SELECT RAISE(ABORT, 'Holder evidence events are immutable'); END");
            DB::unprepared("CREATE TRIGGER ge_heve_bd BEFORE DELETE ON governance_election_holder_evidence_events BEGIN SELECT RAISE(ABORT, 'Holder evidence events are append-only'); END");
            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared("CREATE OR REPLACE FUNCTION ge_reject_holder_evidence_mutation() RETURNS trigger AS \$function\$ BEGIN RAISE EXCEPTION 'Holder evidence records are immutable'; END; \$function\$ LANGUAGE plpgsql");
            DB::unprepared("CREATE TRIGGER ge_hevi_mutation_guard BEFORE UPDATE OR DELETE ON governance_election_holder_evidence_items FOR EACH ROW EXECUTE FUNCTION ge_reject_holder_evidence_mutation()");
            DB::unprepared("CREATE TRIGGER ge_heve_mutation_guard BEFORE UPDATE OR DELETE ON governance_election_holder_evidence_events FOR EACH ROW EXECUTE FUNCTION ge_reject_holder_evidence_mutation()");
            return;
        }

        throw new RuntimeException("Unsupported database driver for holder evidence immutability: {$driver}");
    }

    private function dropImmutabilityGuards(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            foreach (['ge_hevi_bu', 'ge_hevi_bd', 'ge_heve_bu', 'ge_heve_bd'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS ge_hevi_mutation_guard ON governance_election_holder_evidence_items');
            DB::unprepared('DROP TRIGGER IF EXISTS ge_heve_mutation_guard ON governance_election_holder_evidence_events');
            DB::unprepared('DROP FUNCTION IF EXISTS ge_reject_holder_evidence_mutation()');
        }
    }

    public function down(): void
    {
        $this->dropImmutabilityGuards();
        Schema::dropIfExists('governance_election_holder_evidence_events');
        Schema::dropIfExists('governance_election_holder_evidence_items');

        Schema::table('governance_election_holder_eligibility_cases', function (Blueprint $table): void {
            $table->dropUnique('ge_hec_evidence_binding_uq');
            $table->dropUnique('ge_hec_tenant_id_uq');
        });
    }
};
