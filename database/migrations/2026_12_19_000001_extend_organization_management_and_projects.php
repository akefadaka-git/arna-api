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
        Schema::table('organization_units', function (Blueprint $table): void {
            $table->string('catalogue_code', 2)->nullable()->after('code');
            $table->string('legal_entity_evidence_reference', 255)->nullable()->after('legal_entity_id');
            $table->index(['tenant_id', 'unit_type', 'catalogue_code'], 'org_units_catalogue_lookup');
            $table->foreign(['tenant_id', 'legal_entity_id'], 'org_units_legal_entity_tenant_fk')
                ->references(['tenant_id', 'id'])->on('legal_entities')->restrictOnDelete();
        });
        Schema::table('organization_assignments', function (Blueprint $table): void {
            $table->json('permission_slugs')->nullable()->after('assignment_type');
        });

        Schema::create('organization_projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('owning_department_id');
            $table->string('code', 64);
            $table->string('title', 180);
            $table->text('purpose')->nullable();
            $table->foreignId('sponsor_person_id')->nullable()->constrained('people')->restrictOnDelete();
            $table->foreignId('manager_person_id')->constrained('people')->restrictOnDelete();
            $table->foreignId('coordinator_person_id')->nullable()->constrained('people')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('status', 24)->default('draft');
            $table->decimal('budget_amount', 18, 2)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->text('lifecycle_reason');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'code'], 'org_projects_tenant_code_unique');
            $table->unique(['tenant_id', 'id'], 'org_projects_tenant_id_id_unique');
            $table->foreign(['tenant_id', 'owning_department_id'], 'org_projects_department_tenant_fk')
                ->references(['tenant_id', 'id'])->on('organization_units')->restrictOnDelete();
            $table->index(['tenant_id', 'status', 'starts_on'], 'org_projects_status_date_index');
        });

        Schema::create('organization_project_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('project_id');
            $table->foreignId('person_id')->constrained('people')->restrictOnDelete();
            $table->string('member_role', 32)->default('member');
            $table->json('permission_slugs');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('status', 24)->default('active');
            $table->text('lifecycle_reason');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->foreign(['tenant_id', 'project_id'], 'org_project_members_project_tenant_fk')
                ->references(['tenant_id', 'id'])->on('organization_projects')->restrictOnDelete();
            $table->index(['tenant_id', 'person_id', 'status'], 'org_project_members_person_status_index');
            $table->index(['project_id', 'starts_on', 'ends_on'], 'org_project_members_dates_index');
        });

        Schema::create('organization_project_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('project_id');
            $table->string('action', 48);
            $table->text('reason');
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->string('request_id', 100)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->foreign(['tenant_id', 'project_id'], 'org_project_audit_project_tenant_fk')
                ->references(['tenant_id', 'id'])->on('organization_projects')->restrictOnDelete();
            $table->index(['tenant_id', 'project_id', 'created_at'], 'org_project_audit_lookup');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER organization_project_audit_no_update BEFORE UPDATE ON organization_project_audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Organization project audit events are append-only'");
            DB::unprepared("CREATE TRIGGER organization_project_audit_no_delete BEFORE DELETE ON organization_project_audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Organization project audit events are append-only'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS organization_project_audit_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS organization_project_audit_no_delete');
        }
        Schema::dropIfExists('organization_project_audit_events');
        Schema::dropIfExists('organization_project_members');
        Schema::dropIfExists('organization_projects');
        Schema::table('organization_assignments', function (Blueprint $table): void {
            $table->dropColumn('permission_slugs');
        });
        Schema::table('organization_units', function (Blueprint $table): void {
            $table->dropForeign('org_units_legal_entity_tenant_fk');
            $table->dropIndex('org_units_catalogue_lookup');
            $table->dropColumn(['catalogue_code', 'legal_entity_evidence_reference']);
        });
    }
};