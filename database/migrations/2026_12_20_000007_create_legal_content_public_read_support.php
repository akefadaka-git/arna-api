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
        Schema::table('legal_content_approval_decisions', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'lcad_tenant_id_unique');
        });

        Schema::table('legal_content_publications', function (Blueprint $table): void {
            $table->unsignedBigInteger('approval_decision_id')->nullable()->after('manifest_sha256');
            $table->dateTime('effective_at', 6)->nullable()->after('published_at');
            $table->unique(['tenant_id', 'id'], 'lcp_tenant_id_unique');
            $table->foreign(['tenant_id', 'approval_decision_id'], 'lcp_approval_decision_fk')
                ->references(['tenant_id', 'id'])->on('legal_content_approval_decisions')->restrictOnDelete();
            $table->index(['tenant_id', 'document_id', 'effective_at'], 'lcp_public_read_idx');
        });

        // SQLite's table-rebuild ALTER implementation drops triggers attached
        // to the rebuilt table. Migration 000006 installed these two guards;
        // recreate them after the publication-table alteration. MySQL's
        // native ALTER TABLE preserves the existing trigger definitions.
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS legal_content_publications_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS legal_content_publications_no_delete');
            DB::unprepared("CREATE TRIGGER legal_content_publications_no_update BEFORE UPDATE ON legal_content_publications BEGIN SELECT RAISE(ABORT, 'Legal Content records are append-only'); END");
            DB::unprepared("CREATE TRIGGER legal_content_publications_no_delete BEFORE DELETE ON legal_content_publications BEGIN SELECT RAISE(ABORT, 'Legal Content records are append-only'); END");
        }

        Schema::create('legal_content_publication_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('publication_id');
            $table->unsignedInteger('sequence');
            $table->string('event_type', 24);
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('reason', 1000);
            $table->char('evidence_sha256', 64)->nullable();
            $table->dateTime('occurred_at', 6);
            $table->unique(['tenant_id', 'publication_id', 'sequence'], 'lcpe_sequence_unique');
            $table->foreign(['tenant_id', 'publication_id'], 'lcpe_publication_fk')
                ->references(['tenant_id', 'id'])->on('legal_content_publications')->restrictOnDelete();
            $table->index(['tenant_id', 'publication_id', 'sequence'], 'lcpe_latest_idx');
        });

        Schema::create('legal_content_public_site_bindings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('canonical_host', 253);
            $table->string('canonical_origin', 300);
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at', 6);
            $table->unique('canonical_host', 'lcpsb_host_unique');
            $table->unique('canonical_origin', 'lcpsb_origin_unique');
            $table->unique(['tenant_id', 'id'], 'lcpsb_tenant_id_unique');
        });

        Schema::create('legal_content_public_site_binding_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('binding_id');
            $table->unsignedInteger('sequence');
            $table->string('event_type', 24);
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('reason', 1000);
            $table->char('evidence_sha256', 64);
            $table->dateTime('occurred_at', 6);
            $table->unique(['tenant_id', 'binding_id', 'sequence'], 'lcpsbe_sequence_unique');
            $table->foreign(['tenant_id', 'binding_id'], 'lcpsbe_binding_fk')
                ->references(['tenant_id', 'id'])->on('legal_content_public_site_bindings')->restrictOnDelete();
            $table->index(['tenant_id', 'binding_id', 'sequence'], 'lcpsbe_latest_idx');
        });

        foreach ([
            'legal_content_publication_events',
            'legal_content_public_site_bindings',
            'legal_content_public_site_binding_events',
        ] as $table) {
            $this->appendOnly($table);
        }
    }

    private function appendOnly(string $table): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Legal public-read records are append-only'");
            DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Legal public-read records are append-only'");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'Legal public-read records are append-only'); END");
            DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'Legal public-read records are append-only'); END");
        }
    }

    public function down(): void
    {
        foreach (['legal_content_publications_no_update', 'legal_content_publications_no_delete'] as $trigger) {
            if (DB::getDriverName() === 'sqlite') {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
        Schema::dropIfExists('legal_content_public_site_binding_events');
        Schema::dropIfExists('legal_content_public_site_bindings');
        Schema::dropIfExists('legal_content_publication_events');
        Schema::table('legal_content_publications', function (Blueprint $table): void {
            $table->dropIndex('lcp_public_read_idx');
            $table->dropForeign('lcp_approval_decision_fk');
            $table->dropUnique('lcp_tenant_id_unique');
            $table->dropColumn(['approval_decision_id', 'effective_at']);
        });
        Schema::table('legal_content_approval_decisions', function (Blueprint $table): void {
            $table->dropUnique('lcad_tenant_id_unique');
        });
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER legal_content_publications_no_update BEFORE UPDATE ON legal_content_publications BEGIN SELECT RAISE(ABORT, 'Legal Content records are append-only'); END");
            DB::unprepared("CREATE TRIGGER legal_content_publications_no_delete BEFORE DELETE ON legal_content_publications BEGIN SELECT RAISE(ABORT, 'Legal Content records are append-only'); END");
        }
    }
};
