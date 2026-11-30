<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const UPDATE_TRIGGER = 'journal_opening_balance_provenance_immutable_update';
    private const DELETE_TRIGGER = 'journal_opening_balance_provenance_immutable_delete';
    private const POST_TRIGGER = 'journal_entries_require_opening_balance_provenance';

    public function up(): void
    {
        Schema::create('journal_opening_balance_provenance', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('legal_entity_id');
            $table->unsignedBigInteger('journal_entry_id');
            $table->string('source_record_type', 64);
            $table->string('source_reference', 128);
            $table->date('effective_date');
            $table->char('currency', 3);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('evidence_reference', 512);
            $table->char('evidence_sha256', 64);
            $table->unsignedBigInteger('evidence_version_id');
            $table->unsignedBigInteger('capture_intent_id');
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'legal_entity_id', 'journal_entry_id'],
                'opening_balance_journal_unique'
            );
            // Source identity is tenant-wide. Legal-entity mapping reassignment
            // must not make an already imported source eligible for re-import.
            $table->unique(
                ['tenant_id', 'source_record_type', 'source_reference'],
                'opening_balance_source_unique'
            );
            $table->foreign(['tenant_id', 'legal_entity_id'], 'opening_balance_entity_fk')
                ->references(['tenant_id', 'id'])
                ->on('legal_entities')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'legal_entity_id', 'journal_entry_id'], 'opening_balance_journal_fk')
                ->references(['tenant_id', 'legal_entity_id', 'id'])
                ->on('journal_entries')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'evidence_version_id'], 'opening_balance_evidence_version_fk')
                ->references(['tenant_id', 'id'])
                ->on('document_file_versions')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'capture_intent_id'], 'opening_balance_capture_intent_fk')
                ->references(['tenant_id', 'id'])
                ->on('document_evidence_capture_intents')
                ->restrictOnDelete();
        });

        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS '.self::UPDATE_TRIGGER);
        DB::unprepared('DROP TRIGGER IF EXISTS '.self::DELETE_TRIGGER);
        DB::unprepared('DROP TRIGGER IF EXISTS '.self::POST_TRIGGER);

        DB::unprepared("CREATE TRIGGER ".self::UPDATE_TRIGGER." BEFORE UPDATE ON journal_opening_balance_provenance
            FOR EACH ROW SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Opening balance provenance is immutable'");

        DB::unprepared("CREATE TRIGGER ".self::DELETE_TRIGGER." BEFORE DELETE ON journal_opening_balance_provenance
            FOR EACH ROW SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Opening balance provenance is append-only'");

        DB::unprepared("CREATE TRIGGER ".self::POST_TRIGGER." BEFORE UPDATE ON journal_entries
            FOR EACH ROW
            BEGIN
                IF OLD.status = 'draft' AND NEW.status = 'posted' AND NEW.journal_type = 'opening_balance' THEN
                    IF NOT EXISTS (
                        SELECT 1
                        FROM journal_opening_balance_provenance p
                        JOIN document_file_versions v
                          ON v.tenant_id = p.tenant_id
                         AND v.id = p.evidence_version_id
                        JOIN document_evidence_capture_intents i
                          ON i.tenant_id = p.tenant_id
                         AND i.id = p.capture_intent_id
                        WHERE p.tenant_id = NEW.tenant_id
                          AND p.legal_entity_id = NEW.legal_entity_id
                          AND p.journal_entry_id = NEW.id
                          AND p.effective_date = NEW.effective_date
                          AND p.currency = NEW.currency
                          AND p.created_by = NEW.created_by
                          AND p.source_record_type = NEW.source_type
                          AND p.source_reference = NEW.source_id
                          AND p.evidence_reference = CONCAT('document_file_versions:', v.id)
                          AND p.evidence_sha256 = v.sha256
                          AND i.status = 'linked'
                          AND i.file_id = v.file_id
                          AND i.file_version = v.file_version
                          AND i.sha256 = v.sha256
                          AND i.size = v.size
                          AND i.storage_disk = v.storage_disk
                          AND i.storage_path = v.storage_path
                          AND TRIM(p.source_record_type) <> ''
                          AND TRIM(p.source_reference) <> ''
                          AND CHAR_LENGTH(p.evidence_sha256) = 64
                          AND p.evidence_sha256 NOT REGEXP '[^a-f0-9]'
                    ) THEN
                        SIGNAL SQLSTATE '45000'
                        SET MESSAGE_TEXT = 'Verified immutable opening balance evidence and provenance are required before posting';
                    END IF;
                END IF;
            END");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS '.self::POST_TRIGGER);
            DB::unprepared('DROP TRIGGER IF EXISTS '.self::DELETE_TRIGGER);
            DB::unprepared('DROP TRIGGER IF EXISTS '.self::UPDATE_TRIGGER);
        }

        Schema::dropIfExists('journal_opening_balance_provenance');
    }
};
