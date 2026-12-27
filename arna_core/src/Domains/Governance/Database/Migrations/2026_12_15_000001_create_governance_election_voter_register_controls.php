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
        Schema::create('governance_election_voter_registers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('source_snapshot_id');
            $table->unsignedInteger('version');
            $table->string('status', 24)->default('prepared');
            $table->string('electorate_state', 32)->default('blocked_unverified');
            $table->char('source_digest', 64);
            $table->char('manifest_digest', 64);
            $table->unsignedBigInteger('prepared_by');
            $table->dateTime('prepared_at_utc', 6);
            $table->unsignedBigInteger('reconciled_by')->nullable();
            $table->dateTime('reconciled_at_utc', 6)->nullable();
            $table->char('reconciled_source_digest', 64)->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->dateTime('approved_at_utc', 6)->nullable();
            $table->unsignedBigInteger('frozen_by')->nullable();
            $table->dateTime('frozen_at_utc', 6)->nullable();
            $table->unsignedBigInteger('supersedes_register_id')->nullable();
            $table->string('preparation_reason', 2000);
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'ge_vreg_tenant_id_uq');
            $table->unique(['tenant_id', 'election_id', 'version'], 'ge_vreg_version_uq');
            $table->unique(['tenant_id', 'source_snapshot_id'], 'ge_vreg_snapshot_uq');
            $table->foreign(['tenant_id', 'election_id'], 'ge_vreg_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign(['tenant_id', 'source_snapshot_id'], 'ge_vreg_snapshot_fk')
                ->references(['tenant_id', 'id'])->on('governance_election_source_snapshots')->restrictOnDelete();
            $table->foreign('prepared_by', 'ge_vreg_preparer_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('reconciled_by', 'ge_vreg_reconciler_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('approved_by', 'ge_vreg_approver_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('frozen_by', 'ge_vreg_freezer_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'supersedes_register_id'], 'ge_vreg_supersedes_fk')
                ->references(['tenant_id', 'id'])->on('governance_election_voter_registers')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'status'], 'ge_vreg_status_idx');
        });

        Schema::create('governance_election_voter_register_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->unsignedBigInteger('voter_register_id');
            $table->unsignedInteger('sequence');
            $table->string('event_type', 32);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->unsignedBigInteger('actor_user_id');
            $table->string('reason', 2000);
            $table->char('source_digest', 64);
            $table->char('previous_event_digest', 64)->nullable();
            $table->char('event_digest', 64);
            $table->dateTime('occurred_at_utc', 6);
            $table->unique(['tenant_id', 'voter_register_id', 'sequence'], 'ge_vreg_events_seq_uq');
            $table->foreign(['tenant_id', 'election_id'], 'ge_vreg_events_election_fk')
                ->references(['tenant_id', 'id'])->on('governance_elections')->restrictOnDelete();
            $table->foreign(['tenant_id', 'voter_register_id'], 'ge_vreg_events_register_fk')
                ->references(['tenant_id', 'id'])->on('governance_election_voter_registers')->restrictOnDelete();
            $table->foreign('actor_user_id', 'ge_vreg_events_actor_fk')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'voter_register_id', 'sequence'], 'ge_vreg_events_list_idx');
        });

        $this->installGuards();
    }

    private function installGuards(): void
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::unprepared("CREATE TRIGGER ge_vreg_bi BEFORE INSERT ON governance_election_voter_registers FOR EACH ROW BEGIN
                IF NEW.status <> 'prepared'
                    OR NEW.electorate_state <> 'blocked_unverified'
                    OR NEW.reconciled_by IS NOT NULL OR NEW.reconciled_at_utc IS NOT NULL
                    OR NEW.reconciled_source_digest IS NOT NULL
                    OR NEW.approved_by IS NOT NULL OR NEW.approved_at_utc IS NOT NULL
                    OR NEW.frozen_by IS NOT NULL OR NEW.frozen_at_utc IS NOT NULL
                    OR NEW.supersedes_register_id IS NOT NULL
                THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Voter register controls must begin prepared and blocked-unverified'; END IF;
            END");
            DB::unprepared("CREATE TRIGGER ge_vreg_bu BEFORE UPDATE ON governance_election_voter_registers FOR EACH ROW BEGIN
                IF OLD.status IN ('frozen', 'superseded')
                    OR NEW.status NOT IN ('prepared', 'reconciled')
                    OR NOT (NEW.tenant_id <=> OLD.tenant_id)
                    OR NOT (NEW.election_id <=> OLD.election_id)
                    OR NOT (NEW.source_snapshot_id <=> OLD.source_snapshot_id)
                    OR NOT (NEW.version <=> OLD.version)
                    OR NOT (NEW.source_digest <=> OLD.source_digest)
                    OR NOT (NEW.manifest_digest <=> OLD.manifest_digest)
                    OR NOT (NEW.prepared_by <=> OLD.prepared_by)
                    OR NOT (NEW.prepared_at_utc <=> OLD.prepared_at_utc)
                    OR NOT (NEW.preparation_reason <=> OLD.preparation_reason)
                    OR NOT (NEW.electorate_state <=> OLD.electorate_state)
                    OR NOT (NEW.supersedes_register_id <=> OLD.supersedes_register_id)
                    OR (NEW.status <> OLD.status AND NOT ((
                        OLD.status = 'prepared' AND NEW.status = 'reconciled'
                        AND NEW.reconciled_by IS NOT NULL
                        AND NEW.reconciled_at_utc IS NOT NULL
                        AND NEW.reconciled_by <> OLD.prepared_by
                        AND NEW.reconciled_source_digest = OLD.source_digest
                        AND NEW.approved_by IS NULL AND NEW.approved_at_utc IS NULL
                        AND NEW.frozen_by IS NULL AND NEW.frozen_at_utc IS NULL
                        AND EXISTS (
                            SELECT 1 FROM governance_election_voter_register_events e
                            WHERE e.tenant_id = OLD.tenant_id
                              AND e.voter_register_id = OLD.id
                              AND e.event_type = 'reconciled'
                              AND e.from_status = 'prepared'
                              AND e.to_status = 'reconciled'
                              AND e.actor_user_id = NEW.reconciled_by
                              AND e.source_digest = OLD.source_digest
                        )
                    ) OR (
                        OLD.status = 'reconciled' AND NEW.status = 'frozen'
                        AND NEW.approved_by IS NOT NULL AND NEW.approved_at_utc IS NOT NULL
                        AND NEW.frozen_by = NEW.approved_by AND NEW.frozen_at_utc IS NOT NULL
                        AND NEW.approved_by <> OLD.prepared_by
                        AND NEW.approved_by <> OLD.reconciled_by
                        AND EXISTS (
                            SELECT 1 FROM governance_election_voter_register_events e
                            WHERE e.tenant_id = OLD.tenant_id
                              AND e.voter_register_id = OLD.id
                              AND e.event_type = 'frozen'
                              AND e.from_status = 'reconciled'
                              AND e.to_status = 'frozen'
                              AND e.actor_user_id = NEW.approved_by
                              AND e.source_digest = OLD.source_digest
                        )
                    )))
                    OR (NEW.status = OLD.status AND (
                        NOT (NEW.reconciled_by <=> OLD.reconciled_by)
                        OR NOT (NEW.reconciled_at_utc <=> OLD.reconciled_at_utc)
                        OR NOT (NEW.reconciled_source_digest <=> OLD.reconciled_source_digest)
                        OR NOT (NEW.approved_by <=> OLD.approved_by)
                        OR NOT (NEW.approved_at_utc <=> OLD.approved_at_utc)
                        OR NOT (NEW.frozen_by <=> OLD.frozen_by)
                        OR NOT (NEW.frozen_at_utc <=> OLD.frozen_at_utc)
                    ))
                    OR (NEW.status = 'frozen' AND (
                        OLD.status <> 'reconciled'
                        OR NEW.approved_by IS NULL OR NEW.approved_at_utc IS NULL
                        OR NEW.frozen_by IS NULL OR NEW.frozen_at_utc IS NULL
                        OR NEW.approved_by = NEW.prepared_by
                        OR NEW.approved_by = NEW.reconciled_by
                        OR NEW.frozen_by <> NEW.approved_by
                    ))
                THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid voter register lifecycle transition or immutable evidence mutation'; END IF;
            END");
            DB::unprepared("CREATE TRIGGER ge_vreg_bd BEFORE DELETE ON governance_election_voter_registers FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Voter register records are append-only'");
            DB::unprepared("CREATE TRIGGER ge_vreg_events_bu BEFORE UPDATE ON governance_election_voter_register_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Voter register events are append-only'");
            DB::unprepared("CREATE TRIGGER ge_vreg_events_bd BEFORE DELETE ON governance_election_voter_register_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Voter register events are append-only'");
            return;
        }
        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER ge_vreg_bi BEFORE INSERT ON governance_election_voter_registers
                WHEN NEW.status <> 'prepared'
                    OR NEW.electorate_state <> 'blocked_unverified'
                    OR NEW.reconciled_by IS NOT NULL OR NEW.reconciled_at_utc IS NOT NULL
                    OR NEW.reconciled_source_digest IS NOT NULL
                    OR NEW.approved_by IS NOT NULL OR NEW.approved_at_utc IS NOT NULL
                    OR NEW.frozen_by IS NOT NULL OR NEW.frozen_at_utc IS NOT NULL
                    OR NEW.supersedes_register_id IS NOT NULL
                BEGIN SELECT RAISE(ABORT, 'Voter register controls must begin prepared and blocked-unverified'); END");
            DB::unprepared("CREATE TRIGGER ge_vreg_bu BEFORE UPDATE ON governance_election_voter_registers
                WHEN OLD.status IN ('frozen', 'superseded')
                    OR NEW.status NOT IN ('prepared', 'reconciled')
                    OR NEW.tenant_id IS NOT OLD.tenant_id
                    OR NEW.election_id IS NOT OLD.election_id
                    OR NEW.source_snapshot_id IS NOT OLD.source_snapshot_id
                    OR NEW.version IS NOT OLD.version
                    OR NEW.source_digest IS NOT OLD.source_digest
                    OR NEW.manifest_digest IS NOT OLD.manifest_digest
                    OR NEW.prepared_by IS NOT OLD.prepared_by
                    OR NEW.prepared_at_utc IS NOT OLD.prepared_at_utc
                    OR NEW.preparation_reason IS NOT OLD.preparation_reason
                    OR NEW.electorate_state <> 'blocked_unverified'
                    OR NEW.supersedes_register_id IS NOT OLD.supersedes_register_id
                    OR NEW.approved_by IS NOT NULL OR NEW.approved_at_utc IS NOT NULL
                    OR NEW.frozen_by IS NOT NULL OR NEW.frozen_at_utc IS NOT NULL
                    OR (NEW.status <> OLD.status AND NOT (
                        OLD.status = 'prepared' AND NEW.status = 'reconciled'
                        AND NEW.reconciled_by IS NOT NULL
                        AND NEW.reconciled_at_utc IS NOT NULL
                        AND NEW.reconciled_by <> OLD.prepared_by
                        AND NEW.reconciled_source_digest = OLD.source_digest
                        AND EXISTS (
                            SELECT 1 FROM governance_election_voter_register_events e
                            WHERE e.tenant_id = OLD.tenant_id
                              AND e.voter_register_id = OLD.id
                              AND e.event_type = 'reconciled'
                              AND e.from_status = 'prepared'
                              AND e.to_status = 'reconciled'
                              AND e.actor_user_id = NEW.reconciled_by
                              AND e.source_digest = OLD.source_digest
                        )
                    ))
                    OR (NEW.status = OLD.status AND (
                        NEW.reconciled_by IS NOT OLD.reconciled_by
                        OR NEW.reconciled_at_utc IS NOT OLD.reconciled_at_utc
                        OR NEW.reconciled_source_digest IS NOT OLD.reconciled_source_digest
                        OR NEW.approved_by IS NOT OLD.approved_by
                        OR NEW.approved_at_utc IS NOT OLD.approved_at_utc
                        OR NEW.frozen_by IS NOT OLD.frozen_by
                        OR NEW.frozen_at_utc IS NOT OLD.frozen_at_utc
                    ))
                BEGIN SELECT RAISE(ABORT, 'Invalid voter register lifecycle transition or immutable evidence mutation'); END");
            DB::unprepared("CREATE TRIGGER ge_vreg_bd BEFORE DELETE ON governance_election_voter_registers BEGIN SELECT RAISE(ABORT, 'Voter register records are append-only'); END");
            DB::unprepared("CREATE TRIGGER ge_vreg_events_bu BEFORE UPDATE ON governance_election_voter_register_events BEGIN SELECT RAISE(ABORT, 'Voter register events are append-only'); END");
            DB::unprepared("CREATE TRIGGER ge_vreg_events_bd BEFORE DELETE ON governance_election_voter_register_events BEGIN SELECT RAISE(ABORT, 'Voter register events are append-only'); END");
            return;
        }
        if ($driver === 'pgsql') {
            DB::unprepared("CREATE OR REPLACE FUNCTION ge_guard_voter_register() RETURNS trigger AS $function$
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        IF NEW.status <> 'prepared'
                            OR NEW.electorate_state <> 'blocked_unverified'
                            OR NEW.reconciled_by IS NOT NULL OR NEW.reconciled_at_utc IS NOT NULL
                            OR NEW.reconciled_source_digest IS NOT NULL
                            OR NEW.approved_by IS NOT NULL OR NEW.approved_at_utc IS NOT NULL
                            OR NEW.frozen_by IS NOT NULL OR NEW.frozen_at_utc IS NOT NULL
                            OR NEW.supersedes_register_id IS NOT NULL
                        THEN RAISE EXCEPTION 'Voter register controls must begin prepared and blocked-unverified'; END IF;
                        RETURN NEW;
                    ELSIF TG_OP = 'UPDATE' THEN
                        IF OLD.status IN ('frozen', 'superseded')
                            OR NEW.status NOT IN ('prepared', 'reconciled')
                            OR NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                            OR NEW.election_id IS DISTINCT FROM OLD.election_id
                            OR NEW.source_snapshot_id IS DISTINCT FROM OLD.source_snapshot_id
                            OR NEW.version IS DISTINCT FROM OLD.version
                            OR NEW.source_digest IS DISTINCT FROM OLD.source_digest
                            OR NEW.manifest_digest IS DISTINCT FROM OLD.manifest_digest
                            OR NEW.prepared_by IS DISTINCT FROM OLD.prepared_by
                            OR NEW.prepared_at_utc IS DISTINCT FROM OLD.prepared_at_utc
                            OR NEW.preparation_reason IS DISTINCT FROM OLD.preparation_reason
                            OR NEW.electorate_state IS DISTINCT FROM OLD.electorate_state
                            OR NEW.electorate_state <> 'blocked_unverified'
                            OR NEW.supersedes_register_id IS DISTINCT FROM OLD.supersedes_register_id
                            OR NEW.approved_by IS NOT NULL OR NEW.approved_at_utc IS NOT NULL
                            OR NEW.frozen_by IS NOT NULL OR NEW.frozen_at_utc IS NOT NULL
                            OR (NEW.status <> OLD.status AND NOT (
                                OLD.status = 'prepared' AND NEW.status = 'reconciled'
                                AND NEW.reconciled_by IS NOT NULL
                                AND NEW.reconciled_at_utc IS NOT NULL
                                AND NEW.reconciled_by <> OLD.prepared_by
                                AND NEW.reconciled_source_digest = OLD.source_digest
                                AND EXISTS (
                                    SELECT 1 FROM governance_election_voter_register_events e
                                    WHERE e.tenant_id = OLD.tenant_id
                                      AND e.voter_register_id = OLD.id
                                      AND e.event_type = 'reconciled'
                                      AND e.from_status = 'prepared'
                                      AND e.to_status = 'reconciled'
                                      AND e.actor_user_id = NEW.reconciled_by
                                      AND e.source_digest = OLD.source_digest
                                )
                            ))
                            OR (NEW.status = OLD.status AND (
                                NEW.reconciled_by IS DISTINCT FROM OLD.reconciled_by
                                OR NEW.reconciled_at_utc IS DISTINCT FROM OLD.reconciled_at_utc
                                OR NEW.reconciled_source_digest IS DISTINCT FROM OLD.reconciled_source_digest
                                OR NEW.approved_by IS DISTINCT FROM OLD.approved_by
                                OR NEW.approved_at_utc IS DISTINCT FROM OLD.approved_at_utc
                                OR NEW.frozen_by IS DISTINCT FROM OLD.frozen_by
                                OR NEW.frozen_at_utc IS DISTINCT FROM OLD.frozen_at_utc
                            ))
                        THEN RAISE EXCEPTION 'Invalid voter register lifecycle transition or immutable evidence mutation'; END IF;
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'Voter register records are append-only';
                END;
                $function$ LANGUAGE plpgsql");
            DB::unprepared("CREATE OR REPLACE FUNCTION ge_reject_voter_register_event_mutation() RETURNS trigger AS $function$
                BEGIN
                    RAISE EXCEPTION 'Voter register events are append-only';
                END;
                $function$ LANGUAGE plpgsql");
            DB::unprepared("CREATE TRIGGER ge_vreg_bi BEFORE INSERT ON governance_election_voter_registers FOR EACH ROW EXECUTE FUNCTION ge_guard_voter_register()");
            DB::unprepared("CREATE TRIGGER ge_vreg_bu BEFORE UPDATE ON governance_election_voter_registers FOR EACH ROW EXECUTE FUNCTION ge_guard_voter_register()");
            DB::unprepared("CREATE TRIGGER ge_vreg_bd BEFORE DELETE ON governance_election_voter_registers FOR EACH ROW EXECUTE FUNCTION ge_guard_voter_register()");
            DB::unprepared("CREATE TRIGGER ge_vreg_events_bu BEFORE UPDATE ON governance_election_voter_register_events FOR EACH ROW EXECUTE FUNCTION ge_reject_voter_register_event_mutation()");
            DB::unprepared("CREATE TRIGGER ge_vreg_events_bd BEFORE DELETE ON governance_election_voter_register_events FOR EACH ROW EXECUTE FUNCTION ge_reject_voter_register_event_mutation()");
            return;
        }
    private function dropGuards(): void
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
            foreach (['ge_vreg_bi', 'ge_vreg_bu', 'ge_vreg_bd', 'ge_vreg_events_bu', 'ge_vreg_events_bd'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
            return;
        }
        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS ge_vreg_guard ON governance_election_voter_registers');
            DB::unprepared('DROP TRIGGER IF EXISTS ge_vreg_events_guard ON governance_election_voter_register_events');
            foreach (['ge_vreg_bi', 'ge_vreg_bu', 'ge_vreg_bd'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger} ON governance_election_voter_registers");
            }
            foreach (['ge_vreg_events_bu', 'ge_vreg_events_bd'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger} ON governance_election_voter_register_events");
            }
            DB::unprepared('DROP FUNCTION IF EXISTS ge_reject_voter_register_mutation()');
            DB::unprepared('DROP FUNCTION IF EXISTS ge_guard_voter_register()');
            DB::unprepared('DROP FUNCTION IF EXISTS ge_reject_voter_register_event_mutation()');
        }
    }

    public function down(): void
    {
        $this->dropGuards();
        Schema::dropIfExists('governance_election_voter_register_events');
        Schema::dropIfExists('governance_election_voter_registers');
    }
};
