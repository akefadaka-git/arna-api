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
        Schema::create('legal_content_documents', function (Blueprint $t): void {
            $t->id(); $t->uuid('uuid')->unique();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->string('document_key', 80); $t->string('document_class', 32); $t->string('slug', 160)->nullable();
            $t->char('primary_locale', 2)->default('am'); $t->json('supported_locales');
            $t->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['tenant_id','id'], 'lcd_tenant_id_unique');
            $t->unique(['tenant_id','document_key'], 'lcd_tenant_key_unique');
            $t->unique(['tenant_id','slug'], 'lcd_tenant_slug_unique');
        });

        Schema::create('legal_content_version_sets', function (Blueprint $t): void {
            $t->id(); $t->uuid('uuid')->unique();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unsignedBigInteger('legal_content_document_id'); $t->unsignedInteger('revision');
            $t->unsignedBigInteger('previous_version_set_id')->nullable();
            $t->char('manifest_sha256',64); $t->string('materiality',24); $t->text('change_summary');
            $t->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete(); $t->timestamp('created_at');
            $t->unique(['tenant_id','id'], 'lcvs_tenant_id_unique');
            $t->unique(['tenant_id','id','legal_content_document_id'], 'lcvs_identity_unique');
            $t->unique(['tenant_id','legal_content_document_id','revision'], 'lcvs_revision_unique');
            $t->foreign(['tenant_id','legal_content_document_id'], 'lcvs_document_fk')->references(['tenant_id','id'])->on('legal_content_documents')->restrictOnDelete();
            $t->foreign(['tenant_id','previous_version_set_id'], 'lcvs_previous_fk')->references(['tenant_id','id'])->on('legal_content_version_sets')->restrictOnDelete();
        });

        Schema::create('legal_content_locale_versions', function (Blueprint $t): void {
            $t->id(); $t->uuid('uuid')->unique();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unsignedBigInteger('version_set_id'); $t->char('locale',2); $t->string('title',255);
            $t->text('summary')->nullable(); $t->longText('body'); $t->string('format_version',32);
            $t->char('content_sha256',64); $t->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at');
            $t->unique(['tenant_id','id'], 'lclv_tenant_id_unique');
            $t->unique(['tenant_id','id','version_set_id'], 'lclv_identity_unique');
            $t->unique(['tenant_id','version_set_id','locale'], 'lclv_locale_unique');
            $t->foreign(['tenant_id','version_set_id'], 'lclv_version_set_fk')->references(['tenant_id','id'])->on('legal_content_version_sets')->restrictOnDelete();
        });

        Schema::create('legal_content_document_heads', function (Blueprint $t): void {
            $t->id(); $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unsignedBigInteger('document_id'); $t->unsignedBigInteger('draft_version_set_id')->nullable();
            $t->unsignedBigInteger('published_version_set_id')->nullable(); $t->string('lifecycle_state',32)->default('draft');
            $t->unsignedInteger('last_event_sequence')->default(0); $t->timestamp('updated_at');
            $t->unique(['tenant_id','document_id'], 'lcdh_document_unique');
            $t->foreign(['tenant_id','document_id'], 'lcdh_document_fk')->references(['tenant_id','id'])->on('legal_content_documents')->restrictOnDelete();
            $t->foreign(['tenant_id','draft_version_set_id','document_id'], 'lcdh_draft_version_fk')->references(['tenant_id','id','legal_content_document_id'])->on('legal_content_version_sets')->restrictOnDelete();
            $t->foreign(['tenant_id','published_version_set_id','document_id'], 'lcdh_published_version_fk')->references(['tenant_id','id','legal_content_document_id'])->on('legal_content_version_sets')->restrictOnDelete();
        });

        Schema::create('legal_content_events', function (Blueprint $t): void {
            $t->id(); $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unsignedBigInteger('document_id'); $t->unsignedBigInteger('version_set_id')->nullable();
            $t->unsignedInteger('sequence'); $t->string('event_type',48);
            $t->string('from_state',32)->nullable(); $t->string('to_state',32)->nullable();
            $t->unsignedBigInteger('actor_user_id')->nullable(); $t->string('actor_type',16);
            $t->text('reason')->nullable(); $t->json('metadata')->nullable(); $t->string('request_id',64)->nullable();
            $t->dateTime('occurred_at',6);
            $t->unique(['tenant_id','document_id','sequence'], 'lce_sequence_unique');
            $t->foreign(['tenant_id','document_id'], 'lce_document_fk')->references(['tenant_id','id'])->on('legal_content_documents')->restrictOnDelete();
            $t->foreign(['tenant_id','version_set_id','document_id'], 'lce_version_fk')->references(['tenant_id','id','legal_content_document_id'])->on('legal_content_version_sets')->restrictOnDelete();
            $t->foreign('actor_user_id')->references('id')->on('users')->restrictOnDelete();
            $t->index(['tenant_id','document_id','occurred_at'], 'lce_history_idx');
        });

        $this->appendOnly('legal_content_version_sets');
        $this->appendOnly('legal_content_locale_versions');
        $this->appendOnly('legal_content_events');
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
        foreach (['legal_content_events','legal_content_document_heads','legal_content_locale_versions','legal_content_version_sets','legal_content_documents'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
