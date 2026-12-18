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
        Schema::create('access_assignment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $table->string('subject_type', 16);
            $table->unsignedBigInteger('subject_id');
            $table->string('target_type', 24)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('approval_reference', 128)->nullable();
            $table->dateTime('owner_signature_verified_at')->nullable();
            $table->dateTime('owner_signature_verified_at')->nullable();
            $table->string('request_id', 128)->nullable();
            $table->text('reason')->nullable();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'created_at'], 'aae_tenant_created_ix');
            $table->index(['subject_type', 'subject_id', 'created_at'], 'aae_subject_created_ix');
        });

        Schema::create('tenant_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('name', 160);
            $table->string('slug', 100);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'slug'], 'tenant_groups_tenant_slug_uq');
            $table->unique(['tenant_id', 'id'], 'tenant_groups_tenant_id_uq');
            $table->index(['tenant_id', 'is_active'], 'tenant_groups_active_ix');
        });

        Schema::create('tenant_group_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('group_id')->constrained('tenant_groups')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('active');
            $table->dateTime('joined_at');
            $table->dateTime('revoked_at')->nullable();
            $table->string('revocation_reason', 500)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'group_id', 'user_id'], 'tgm_tenant_group_user_uq');
            $table->index(['tenant_id', 'user_id', 'status'], 'tgm_user_status_ix');
            $table->index(['tenant_id', 'group_id', 'status'], 'tgm_group_status_ix');
            $table->foreign(['tenant_id', 'group_id'], 'tgm_tenant_group_fk')
                ->references(['tenant_id', 'id'])->on('tenant_groups')->restrictOnDelete();
        });

        Schema::create('tenant_user_role_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('active');
            $table->text('reason');
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'user_id', 'status'], 'tura_user_status_ix');
            $table->index(['tenant_id', 'role_id', 'status'], 'tura_role_status_ix');
        });

        Schema::create('tenant_group_role_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('group_id')->constrained('tenant_groups')->restrictOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('active');
            $table->text('reason');
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'group_id', 'status'], 'tgra_group_status_ix');
            $table->index(['tenant_id', 'role_id', 'status'], 'tgra_role_status_ix');
            $table->foreign(['tenant_id', 'group_id'], 'tgra_tenant_group_fk')
                ->references(['tenant_id', 'id'])->on('tenant_groups')->restrictOnDelete();
        });

        Schema::create('scoped_permission_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $table->string('subject_type', 16);
            $table->unsignedBigInteger('subject_id');
            $table->foreignId('permission_id')->constrained('permissions')->restrictOnDelete();
            $table->string('scope_type', 32);
            $table->unsignedBigInteger('scope_id')->nullable();
            $table->unsignedBigInteger('application_id')->nullable();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'subject_type', 'subject_id'], 'spa_subject_scope_ix');
            $table->index(['tenant_id', 'permission_id', 'revoked_at'], 'spa_permission_active_ix');
            $table->index(['scope_type', 'scope_id', 'application_id'], 'spa_scope_target_ix');
        });

        Schema::create('platform_access_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            $table->string('subject_type', 16);
            $table->unsignedBigInteger('subject_id');
            $table->foreignId('application_id')->constrained('platform_applications')->restrictOnDelete();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approval_reference', 128)->nullable();
            $table->dateTime('owner_signature_verified_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('pending');
            $table->text('reason');
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['subject_type', 'subject_id', 'status'], 'paa_subject_status_ix');
            $table->index(['application_id', 'status'], 'paa_application_status_ix');
            $table->index(['tenant_id', 'subject_type', 'subject_id'], 'paa_tenant_subject_ix');
        });

        Schema::create('platform_access_approval_challenges', function (Blueprint $table): void {
            $table->id();
            $table->uuid('challenge_uuid')->unique();
            $table->foreignId('assignment_id')->constrained('platform_access_assignments')->restrictOnDelete();
            $table->foreignId('trust_tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->unsignedBigInteger('signing_key_id');
            $table->foreignId('requester_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('owner_signer_id')->constrained('users')->restrictOnDelete();
            $table->char('challenge_hash', 64);
            $table->char('payload_sha256', 64);
            $table->text('canonical_payload_encrypted');
            $table->text('signature_base64')->nullable();
            $table->dateTime('owner_signed_at')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('consumed_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->string('status', 16)->default('issued');
            $table->timestamps();
            $table->unique(['trust_tenant_id', 'id'], 'paac_tenant_id_uq');
            $table->foreign(['trust_tenant_id', 'signing_key_id'], 'paac_signing_key_fk')
                ->references(['tenant_id', 'id'])->on('document_signing_keys')->restrictOnDelete();
            $table->index(['assignment_id', 'status', 'expires_at'], 'paac_assignment_status_ix');
            $table->index(['owner_signer_id', 'status'], 'paac_owner_status_ix');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER access_assignment_events_no_update BEFORE UPDATE ON access_assignment_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Access assignment audit events are append-only'");
            DB::unprepared("CREATE TRIGGER access_assignment_events_no_delete BEFORE DELETE ON access_assignment_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Access assignment audit events are append-only'");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER access_assignment_events_no_update BEFORE UPDATE ON access_assignment_events BEGIN SELECT RAISE(ABORT, 'Access assignment audit events are append-only'); END");
            DB::unprepared("CREATE TRIGGER access_assignment_events_no_delete BEFORE DELETE ON access_assignment_events BEGIN SELECT RAISE(ABORT, 'Access assignment audit events are append-only'); END");
        }

        Schema::create('tenant_policy_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('assignment_type', 16);
            $table->foreignId('role_id')->nullable()->constrained('roles')->restrictOnDelete();
            $table->foreignId('permission_id')->nullable()->constrained('permissions')->restrictOnDelete();
            $table->unsignedBigInteger('application_id')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('active');
            $table->text('reason');
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'assignment_type', 'status'], 'tpa_tenant_type_status_ix');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql' || DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS access_assignment_events_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS access_assignment_events_no_delete');
        }
        Schema::dropIfExists('platform_access_approval_challenges');
        Schema::dropIfExists('tenant_policy_assignments');
        Schema::dropIfExists('platform_access_assignments');
        Schema::dropIfExists('scoped_permission_assignments');
        Schema::dropIfExists('tenant_group_role_assignments');
        Schema::dropIfExists('tenant_user_role_assignments');
        Schema::dropIfExists('tenant_group_memberships');
        Schema::dropIfExists('tenant_groups');
        Schema::dropIfExists('access_assignment_events');
    }
};
