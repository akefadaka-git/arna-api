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
        Schema::create('governance_election_holder_eligibility_cases', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('voter_register_id');
            $table->unsignedBigInteger('source_snapshot_id');
            $table->unsignedBigInteger('shareholder_id');
            $table->char('holder_digest', 64);
            $table->char('source_digest', 64);
            $table->char('manifest_digest', 64);
            $table->string('case_state', 24)->default('unadjudicated');
            $table->string('eligibility_state', 32)->default('blocked_unverified');
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'voter_register_id', 'shareholder_id'],
                'ge_hec_register_holder_uq',
            );
            $table->unique(
                ['tenant_id', 'source_snapshot_id', 'shareholder_id'],
                'ge_hec_snapshot_holder_uq',
            );
            $table->foreign(['tenant_id', 'election_id'], 'ge_hec_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign(['tenant_id', 'voter_register_id'], 'ge_hec_register_fk')
                ->references(['tenant_id', 'id'])->on('governance_election_voter_registers')->restrictOnDelete();
            $table->foreign(['tenant_id', 'source_snapshot_id', 'shareholder_id'], 'ge_hec_snapshot_holder_fk')
                ->references(['tenant_id', 'snapshot_id', 'shareholder_id'])
                ->on('governance_election_source_snapshot_holders')
                ->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'case_state'], 'ge_hec_case_state_idx');
        });

        $this->installImmutabilityGuards();
    }

    private function installImmutabilityGuards(): void
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared("CREATE TRIGGER ge_hec_bu BEFORE UPDATE ON governance_election_holder_eligibility_cases FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Holder eligibility case records are immutable until the adjudication workflow is implemented'");
            DB::unprepared("CREATE TRIGGER ge_hec_bd BEFORE DELETE ON governance_election_holder_eligibility_cases FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Holder eligibility case records are append-only'");
            return;
        }

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER ge_hec_bu BEFORE UPDATE ON governance_election_holder_eligibility_cases BEGIN SELECT RAISE(ABORT, 'Holder eligibility case records are immutable until the adjudication workflow is implemented'); END");
            DB::unprepared("CREATE TRIGGER ge_hec_bd BEFORE DELETE ON governance_election_holder_eligibility_cases BEGIN SELECT RAISE(ABORT, 'Holder eligibility case records are append-only'); END");
            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared("CREATE OR REPLACE FUNCTION ge_reject_holder_eligibility_case_mutation() RETURNS trigger AS \$function\$ BEGIN RAISE EXCEPTION 'Holder eligibility case records are immutable until the adjudication workflow is implemented'; END; \$function\$ LANGUAGE plpgsql");
            DB::unprepared("CREATE TRIGGER ge_hec_mutation_guard BEFORE UPDATE OR DELETE ON governance_election_holder_eligibility_cases FOR EACH ROW EXECUTE FUNCTION ge_reject_holder_eligibility_case_mutation()");
            return;
        }

        throw new RuntimeException("Unsupported database driver for holder eligibility case immutability: {$driver}");
    }

    private function dropImmutabilityGuards(): void
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS ge_hec_bu');
            DB::unprepared('DROP TRIGGER IF EXISTS ge_hec_bd');
            DB::unprepared('DROP TRIGGER IF EXISTS ge_hec_mutation_guard');
            return;
        }

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS ge_hec_mutation_guard ON governance_election_holder_eligibility_cases');
            DB::unprepared('DROP FUNCTION IF EXISTS ge_reject_holder_eligibility_case_mutation()');
        }
    }

    public function down(): void
    {
        $this->dropImmutabilityGuards();
        Schema::dropIfExists('governance_election_holder_eligibility_cases');
    }
};
