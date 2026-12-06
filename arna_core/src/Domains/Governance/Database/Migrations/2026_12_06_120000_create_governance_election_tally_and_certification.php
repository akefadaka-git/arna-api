<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_election_tally_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedInteger('revision');
            $table->string('record_type', 16);
            $table->unsignedBigInteger('parent_record_id')->nullable();
            $table->string('state', 20)->default('pending_review');
            $table->json('reconciliation');
            $table->json('candidate_tallies');
            $table->char('ballot_set_digest', 64);
            $table->string('tally_sheet_reference', 200);
            $table->string('teller_signature_reference', 200);
            $table->unsignedBigInteger('prepared_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->text('preparation_reason');
            $table->char('record_digest', 64);
            $table->dateTime('prepared_at', 6);
            $table->dateTime('approved_at', 6)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id', 'id'], 'ge_tally_tenant_id_uq');
            $table->unique(['tenant_id', 'election_id', 'revision'], 'ge_tally_revision_uq');
            $table->foreign(['tenant_id', 'election_id'], 'ge_tally_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign(['tenant_id', 'election_id', 'parent_record_id'], 'ge_tally_parent_fk')
                ->references(['tenant_id', 'election_id', 'id'])->on('governance_election_tally_records')->restrictOnDelete();
            $table->foreign('prepared_by', 'ge_tally_prepared_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('approved_by', 'ge_tally_approved_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'state'], 'ge_tally_state_idx');
        });

        Schema::create('governance_election_certifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('tally_record_id');
            $table->string('state', 20)->default('certified');
            $table->unsignedBigInteger('certified_by');
            $table->string('evidence_reference', 200);
            $table->text('certification_reason');
            $table->char('tally_digest', 64);
            $table->char('certificate_digest', 64);
            $table->dateTime('certified_at', 6);
            $table->timestamps();
            $table->unique(['tenant_id', 'election_id'], 'ge_cert_election_uq');
            $table->foreign(['tenant_id', 'election_id', 'tally_record_id'], 'ge_cert_tally_fk')
                ->references(['tenant_id', 'election_id', 'id'])->on('governance_election_tally_records')->restrictOnDelete();
            $table->foreign('certified_by', 'ge_cert_actor_fk')->references('id')->on('users')->restrictOnDelete();
        });

        $this->installImmutabilityTriggers();
    }

    private function installImmutabilityTriggers(): void
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            foreach ([
                'governance_election_custody_events' => 'ge_custody',
                'governance_election_anonymous_ballots' => 'ge_ballot',
                'governance_election_certifications' => 'ge_cert',
            ] as $table => $prefix) {
                DB::unprepared("CREATE TRIGGER {$prefix}_bu BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Election evidence records are append-only'");
                DB::unprepared("CREATE TRIGGER {$prefix}_bd BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Election evidence records are append-only'");
            }
            DB::unprepared("CREATE TRIGGER ge_tally_bu BEFORE UPDATE ON governance_election_tally_records FOR EACH ROW BEGIN IF NOT (OLD.state = 'pending_review' AND NEW.state = 'approved' AND NEW.tenant_id <=> OLD.tenant_id AND NEW.election_id <=> OLD.election_id AND NEW.revision <=> OLD.revision AND NEW.record_type <=> OLD.record_type AND NEW.parent_record_id <=> OLD.parent_record_id AND NEW.reconciliation <=> OLD.reconciliation AND NEW.candidate_tallies <=> OLD.candidate_tallies AND NEW.ballot_set_digest <=> OLD.ballot_set_digest AND NEW.tally_sheet_reference <=> OLD.tally_sheet_reference AND NEW.teller_signature_reference <=> OLD.teller_signature_reference AND NEW.prepared_by <=> OLD.prepared_by AND NEW.preparation_reason <=> OLD.preparation_reason AND NEW.record_digest <=> OLD.record_digest AND NEW.prepared_at <=> OLD.prepared_at AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Approved tally evidence is immutable'; END IF; END");
            DB::unprepared("CREATE TRIGGER ge_tally_bd BEFORE DELETE ON governance_election_tally_records FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Election tally records are append-only'");
            return;
        }
        if ($driver === 'sqlite') {
            foreach ([
                'governance_election_custody_events' => 'ge_custody',
                'governance_election_anonymous_ballots' => 'ge_ballot',
                'governance_election_certifications' => 'ge_cert',
            ] as $table => $prefix) {
                DB::unprepared("CREATE TRIGGER {$prefix}_bu BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'Election evidence records are append-only'); END");
                DB::unprepared("CREATE TRIGGER {$prefix}_bd BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'Election evidence records are append-only'); END");
            }
            DB::unprepared("CREATE TRIGGER ge_tally_bu BEFORE UPDATE ON governance_election_tally_records WHEN NOT (OLD.state = 'pending_review' AND NEW.state = 'approved' AND NEW.tenant_id = OLD.tenant_id AND NEW.election_id = OLD.election_id AND NEW.revision = OLD.revision AND NEW.record_type = OLD.record_type AND NEW.parent_record_id IS OLD.parent_record_id AND NEW.reconciliation = OLD.reconciliation AND NEW.candidate_tallies = OLD.candidate_tallies AND NEW.ballot_set_digest = OLD.ballot_set_digest AND NEW.tally_sheet_reference = OLD.tally_sheet_reference AND NEW.teller_signature_reference = OLD.teller_signature_reference AND NEW.prepared_by = OLD.prepared_by AND NEW.preparation_reason = OLD.preparation_reason AND NEW.record_digest = OLD.record_digest AND NEW.prepared_at = OLD.prepared_at AND NEW.approved_by IS NOT NULL AND NEW.approved_at IS NOT NULL) BEGIN SELECT RAISE(ABORT, 'Approved tally evidence is immutable'); END");
            DB::unprepared("CREATE TRIGGER ge_tally_bd BEFORE DELETE ON governance_election_tally_records BEGIN SELECT RAISE(ABORT, 'Election tally records are append-only'); END");
            return;
        }
        throw new \RuntimeException("Unsupported database driver for election evidence immutability: {$driver}");
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            throw new \LogicException('Tally and certification schema is forward-only; recover through a verified database backup.');
        }
        Schema::dropIfExists('governance_election_certifications');
        Schema::dropIfExists('governance_election_tally_records');
    }
};
