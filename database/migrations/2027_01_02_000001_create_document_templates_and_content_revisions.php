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
        Schema::create('document_templates', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('legal_entity_id')->nullable();
            $table->char('document_type_number', 2);
            $table->string('template_key', 80);
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('name_am', 180);
            $table->string('name_en', 180);
            $table->string('status', 16)->default('draft');
            $table->json('field_schema');
            $table->json('layout')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'doc_template_tenant_id_unique');
            $table->unique(['tenant_id', 'template_key', 'version'], 'doc_template_version_unique');
            $table->foreign(['tenant_id', 'legal_entity_id'], 'doc_template_entity_fk')
                ->references(['tenant_id', 'id'])->on('legal_entities')->restrictOnDelete();
            $table->foreign('document_type_number', 'doc_template_type_fk')
                ->references('numeric_code')->on('document_type_catalogue')->restrictOnDelete();
            $table->index(['tenant_id', 'status', 'document_type_number'], 'doc_template_lookup_idx');
        });

        Schema::create('document_content_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('workflow_id');
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('template_id')->nullable();
            $table->unsignedSmallInteger('template_version')->nullable();
            $table->json('content');
            $table->char('content_sha256', 64);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');

            $table->unique(['tenant_id', 'workflow_id', 'revision'], 'doc_content_revision_unique');
            $table->unique(['tenant_id', 'id'], 'doc_content_revision_tenant_id_unique');
            $table->foreign(['tenant_id', 'workflow_id'], 'doc_content_workflow_fk')
                ->references(['tenant_id', 'id'])->on('document_workflow_aggregates')->restrictOnDelete();
            $table->foreign(['tenant_id', 'template_id'], 'doc_content_template_fk')
                ->references(['tenant_id', 'id'])->on('document_templates')->restrictOnDelete();
            $table->index(['tenant_id', 'workflow_id', 'revision'], 'doc_content_history_idx');
        });

        Schema::create('document_content_submissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('workflow_id');
            $table->unsignedBigInteger('content_revision_id');
            $table->unsignedSmallInteger('submission_sequence')->default(1);
            $table->unsignedBigInteger('file_id');
            $table->unsignedInteger('file_version');
            $table->char('file_sha256', 64);
            $table->char('content_sha256', 64);
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at');

            $table->unique(['tenant_id', 'workflow_id', 'submission_sequence'], 'doc_content_submission_sequence_unique');
            $table->foreign(['tenant_id', 'workflow_id'], 'doc_content_submission_workflow_fk')
                ->references(['tenant_id', 'id'])->on('document_workflow_aggregates')->restrictOnDelete();
            $table->foreign(['tenant_id', 'content_revision_id'], 'doc_content_submission_revision_fk')
                ->references(['tenant_id', 'id'])->on('document_content_revisions')->restrictOnDelete();
            $table->foreign('file_id', 'doc_content_submission_file_fk')
                ->references('id')->on('files')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER document_templates_published_no_update BEFORE UPDATE ON document_templates FOR EACH ROW BEGIN IF OLD.status = 'published' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Published document templates are immutable'; END IF; END");
            DB::unprepared("CREATE TRIGGER document_templates_published_no_delete BEFORE DELETE ON document_templates FOR EACH ROW BEGIN IF OLD.status = 'published' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Published document templates are immutable'; END IF; END");
            DB::unprepared("CREATE TRIGGER document_content_revisions_no_update BEFORE UPDATE ON document_content_revisions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document content revisions are immutable'");
            DB::unprepared("CREATE TRIGGER document_content_revisions_no_delete BEFORE DELETE ON document_content_revisions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document content revisions are immutable'");
            DB::unprepared("CREATE TRIGGER document_content_submissions_no_update BEFORE UPDATE ON document_content_submissions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document content submissions are immutable'");
            DB::unprepared("CREATE TRIGGER document_content_submissions_no_delete BEFORE DELETE ON document_content_submissions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Document content submissions are immutable'");
            DB::unprepared("CREATE TRIGGER document_content_submission_file_tenant_guard BEFORE INSERT ON document_content_submissions FOR EACH ROW BEGIN IF NOT EXISTS (SELECT 1 FROM files WHERE id = NEW.file_id AND tenant_id = NEW.tenant_id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Submission file must belong to the same tenant'; END IF; END");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER document_templates_published_no_update BEFORE UPDATE ON document_templates WHEN OLD.status = 'published' BEGIN SELECT RAISE(ABORT, 'Published document templates are immutable'); END");
            DB::unprepared("CREATE TRIGGER document_templates_published_no_delete BEFORE DELETE ON document_templates WHEN OLD.status = 'published' BEGIN SELECT RAISE(ABORT, 'Published document templates are immutable'); END");
            DB::unprepared("CREATE TRIGGER document_content_revisions_no_update BEFORE UPDATE ON document_content_revisions BEGIN SELECT RAISE(ABORT, 'Document content revisions are immutable'); END");
            DB::unprepared("CREATE TRIGGER document_content_revisions_no_delete BEFORE DELETE ON document_content_revisions BEGIN SELECT RAISE(ABORT, 'Document content revisions are immutable'); END");
            DB::unprepared("CREATE TRIGGER document_content_submissions_no_update BEFORE UPDATE ON document_content_submissions BEGIN SELECT RAISE(ABORT, 'Document content submissions are immutable'); END");
            DB::unprepared("CREATE TRIGGER document_content_submissions_no_delete BEFORE DELETE ON document_content_submissions BEGIN SELECT RAISE(ABORT, 'Document content submissions are immutable'); END");
            DB::unprepared("CREATE TRIGGER document_content_submission_file_tenant_guard BEFORE INSERT ON document_content_submissions WHEN NOT EXISTS (SELECT 1 FROM files WHERE id = NEW.file_id AND tenant_id = NEW.tenant_id) BEGIN SELECT RAISE(ABORT, 'Submission file must belong to the same tenant'); END");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql' || DB::getDriverName() === 'sqlite') {
            foreach ([
                'document_templates_published_no_update',
                'document_templates_published_no_delete',
                'document_content_revisions_no_update',
                'document_content_revisions_no_delete',
                'document_content_submissions_no_update',
                'document_content_submissions_no_delete',
                'document_content_submission_file_tenant_guard',
            ] as $trigger) {
                DB::unprepared('DROP TRIGGER IF EXISTS '.$trigger);
            }
        }

        Schema::dropIfExists('document_content_submissions');
        Schema::dropIfExists('document_content_revisions');
        Schema::dropIfExists('document_templates');
    }
};
