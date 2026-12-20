<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_content_reviews', function (Blueprint $t): void {
            $t->id(); $t->uuid('uuid')->unique();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unsignedBigInteger('document_id'); $t->unsignedBigInteger('version_set_id'); $t->unsignedBigInteger('locale_version_id');
            $t->string('review_dimension',24); $t->string('disposition',24);
            $t->foreignId('reviewer_user_id')->constrained('users')->restrictOnDelete();
            $t->string('reviewer_capacity',64); $t->text('reasoned_finding'); $t->string('issue_severity',16)->nullable();
            $t->char('locale_content_sha256',64); $t->char('manifest_sha256',64); $t->dateTime('reviewed_at',6);
            $t->foreign(['tenant_id','document_id'], 'lcr_document_fk')->references(['tenant_id','id'])->on('legal_content_documents')->restrictOnDelete();
            $t->foreign(['tenant_id','version_set_id','document_id'], 'lcr_version_fk')->references(['tenant_id','id','legal_content_document_id'])->on('legal_content_version_sets')->restrictOnDelete();
            $t->foreign(['tenant_id','locale_version_id','version_set_id'], 'lcr_locale_fk')->references(['tenant_id','id','version_set_id'])->on('legal_content_locale_versions')->restrictOnDelete();
            $t->index(['tenant_id','document_id','version_set_id'], 'lcr_review_scope_idx');
        });

        Schema::create('legal_content_evidence_links', function (Blueprint $t): void {
            $t->id(); $t->uuid('uuid')->unique();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unsignedBigInteger('document_id'); $t->unsignedBigInteger('version_set_id')->nullable();
            $t->string('evidence_kind',32); $t->string('description',500);
            $t->unsignedBigInteger('file_id'); $t->unsignedInteger('file_version'); $t->unsignedBigInteger('immutable_file_version_id');
            $t->char('sha256',64); $t->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete(); $t->timestamp('created_at');
            $t->foreign(['tenant_id','document_id'], 'lcel_document_fk')->references(['tenant_id','id'])->on('legal_content_documents')->restrictOnDelete();
            $t->foreign(['tenant_id','version_set_id','document_id'], 'lcel_version_fk')->references(['tenant_id','id','legal_content_document_id'])->on('legal_content_version_sets')->restrictOnDelete();
            $t->foreign(['tenant_id','immutable_file_version_id','file_id','file_version'], 'lcel_file_evidence_fk')->references(['tenant_id','id','file_id','file_version'])->on('document_file_versions')->restrictOnDelete();
            $t->index(['tenant_id','document_id'], 'lcel_document_idx');
        });

        Schema::create('legal_authority_bindings', function (Blueprint $t): void {
            $t->id(); $t->uuid('uuid')->unique();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unsignedBigInteger('governance_authority_grant_id'); $t->unsignedBigInteger('governance_body_id');
            $t->unsignedBigInteger('governance_position_id'); $t->unsignedBigInteger('grantee_person_id'); $t->string('action',100);
            $t->unsignedBigInteger('source_document_id'); $t->unsignedBigInteger('source_evidence_version_id');
            $t->unsignedBigInteger('source_file_id'); $t->unsignedInteger('source_file_version');
            $t->char('source_sha256',64); $t->string('source_clause_locator',255);
            $t->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete(); $t->timestamp('created_at');
            $t->unique(['tenant_id','id'], 'lab_tenant_id_unique');
            $t->unique(['tenant_id','governance_authority_grant_id'], 'lab_grant_unique');
            $t->foreign(['tenant_id','governance_authority_grant_id','governance_body_id','governance_position_id','grantee_person_id','action'], 'lab_grant_scope_fk')
                ->references(['tenant_id','id','governance_body_id','governance_position_id','grantee_person_id','action'])->on('governance_authority_grants')->restrictOnDelete();
            $t->foreign(['tenant_id','source_document_id','source_evidence_version_id','source_file_id','source_file_version'], 'lab_source_evidence_fk')
                ->references(['tenant_id','id','immutable_file_version_id','file_id','file_version'])->on('documents')->restrictOnDelete();
            $t->index(['tenant_id','source_document_id'], 'lab_source_document_idx');
        });

        Schema::create('legal_authority_binding_events', function (Blueprint $t): void {
            $t->id(); $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unsignedBigInteger('authority_binding_id'); $t->unsignedInteger('sequence'); $t->string('event_type',24);
            $t->foreignId('actor_user_id')->constrained('users')->restrictOnDelete(); $t->text('reason');
            $t->json('metadata')->nullable(); $t->dateTime('occurred_at',6);
            $t->unique(['tenant_id','authority_binding_id','sequence'], 'labe_sequence_unique');
            $t->foreign(['tenant_id','authority_binding_id'], 'labe_binding_fk')->references(['tenant_id','id'])->on('legal_authority_bindings')->restrictOnDelete();
        });

        Schema::create('legal_content_approval_decisions', function (Blueprint $t): void {
            $t->id(); $t->uuid('uuid')->unique();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unsignedBigInteger('document_id'); $t->unsignedBigInteger('version_set_id'); $t->char('manifest_sha256',64);
            $t->unsignedBigInteger('authority_binding_id'); $t->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $t->string('decision',24); $t->text('reason'); $t->dateTime('decided_at',6); $t->unsignedBigInteger('decision_document_id')->nullable();
            $t->foreign(['tenant_id','document_id'], 'lcad_document_fk')->references(['tenant_id','id'])->on('legal_content_documents')->restrictOnDelete();
            $t->foreign(['tenant_id','version_set_id','document_id'], 'lcad_version_fk')->references(['tenant_id','id','legal_content_document_id'])->on('legal_content_version_sets')->restrictOnDelete();
            $t->foreign(['tenant_id','authority_binding_id'], 'lcad_authority_fk')->references(['tenant_id','id'])->on('legal_authority_bindings')->restrictOnDelete();
            $t->foreign(['tenant_id','decision_document_id'], 'lcad_decision_doc_fk')->references(['tenant_id','id'])->on('documents')->restrictOnDelete();
        });

        Schema::create('legal_content_publications', function (Blueprint $t): void {
            $t->id(); $t->uuid('uuid')->unique();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unsignedBigInteger('document_id'); $t->unsignedBigInteger('version_set_id'); $t->char('manifest_sha256',64);
            $t->foreignId('published_by_user_id')->constrained('users')->restrictOnDelete();
            $t->dateTime('published_at',6); $t->string('publication_channel',32);
            $t->foreign(['tenant_id','document_id'], 'lcp_document_fk')->references(['tenant_id','id'])->on('legal_content_documents')->restrictOnDelete();
            $t->foreign(['tenant_id','version_set_id','document_id'], 'lcp_version_fk')->references(['tenant_id','id','legal_content_document_id'])->on('legal_content_version_sets')->restrictOnDelete();
        });

        foreach (['legal_content_reviews','legal_content_evidence_links','legal_authority_bindings','legal_authority_binding_events','legal_content_approval_decisions','legal_content_publications'] as $table) {
            $this->appendOnly($table);
        }
    }

    private function appendOnly(string $table): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Legal Content records are append-only'");
            DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Legal Content records are append-only'");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'Legal Content records are append-only'); END");
            DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'Legal Content records are append-only'); END");
        }
    }

    public function down(): void
    {
        foreach (['legal_content_publications','legal_content_approval_decisions','legal_authority_binding_events','legal_authority_bindings','legal_content_evidence_links','legal_content_reviews'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
