<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_applications', function (Blueprint $table): void {
            $table->string('readiness_evidence', 500)->nullable();
            $table->timestamp('readiness_verified_at')->nullable();
            $table->unsignedBigInteger('readiness_verified_by')->nullable();
        });

        Schema::table('user_has_roles', function (Blueprint $table): void {
            $table->unsignedBigInteger('tenant_id')->nullable()->after('role_id')->index();
            $table->timestamp('starts_at')->nullable()->after('assigned_by');
            $table->timestamp('expires_at')->nullable()->after('starts_at')->index();
            $table->timestamp('revoked_at')->nullable()->after('expires_at')->index();
            $table->unsignedBigInteger('revoked_by')->nullable()->after('revoked_at');
            $table->string('reason', 1000)->nullable()->after('revoked_by');
            $table->string('approval_reference', 150)->nullable()->after('reason');
        });

        Schema::create('user_permission_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->enum('effect', ['allow', 'deny']);
            $table->string('reason', 1000);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approval_reference', 150)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'permission_id', 'tenant_id', 'revoked_at'], 'user_permission_override_lookup');
        });

        Schema::create('access_data_scope_policies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->enum('subject_type', ['user', 'role']);
            $table->unsignedBigInteger('subject_id');
            $table->enum('scope', ['own', 'assigned', 'department', 'tenant', 'organization']);
            $table->enum('effect', ['allow', 'deny'])->default('allow');
            $table->json('conditions')->nullable();
            $table->string('reason', 1000);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('revoked_at')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'subject_type', 'subject_id'], 'access_scope_subject_lookup');
            $table->index(['permission_id', 'scope', 'effect'], 'access_scope_permission_lookup');
        });

        Schema::create('access_control_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->string('action', 100);
            $table->string('target_type', 100);
            $table->string('target_id', 100);
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->string('reason', 1000)->nullable();
            $table->string('approval_reference', 150)->nullable();
            $table->string('request_id', 100)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['target_type', 'target_id']);
            $table->index(['actor_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('platform_applications', function (Blueprint $table): void {
            $table->dropColumn(['readiness_evidence', 'readiness_verified_at', 'readiness_verified_by']);
        });

        Schema::dropIfExists('access_control_audits');
        Schema::dropIfExists('access_data_scope_policies');
        Schema::dropIfExists('user_permission_overrides');

        Schema::table('user_has_roles', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id']);
            $table->dropIndex(['expires_at']);
            $table->dropIndex(['revoked_at']);
            $table->dropColumn([
                'tenant_id', 'starts_at', 'expires_at', 'revoked_at',
                'revoked_by', 'reason', 'approval_reference',
            ]);
        });
    }
};
