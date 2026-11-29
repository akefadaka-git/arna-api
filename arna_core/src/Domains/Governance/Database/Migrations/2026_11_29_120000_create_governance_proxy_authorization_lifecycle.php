<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_proxy_authorizations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('shareholder_id')->constrained('shareholders')->restrictOnDelete();
            $table->foreignId('representative_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('representative_name_am', 190)->nullable();
            $table->string('representative_name_en', 190)->nullable();
            $table->text('representative_identity_ciphertext')->nullable();
            $table->string('representative_contact', 100)->nullable();
            $table->string('reference_code', 64);
            $table->string('authority_scope', 24)->default('general');
            $table->json('permitted_activities')->nullable();
            $table->text('restrictions')->nullable();
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->string('status', 32)->default('draft');
            $table->string('identity_verification_status', 24)->default('pending');
            $table->foreignId('identity_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('identity_verified_at')->nullable();
            $table->string('document_verification_status', 24)->default('pending');
            $table->foreignId('document_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('document_verified_at')->nullable();
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'reference_code'], 'gpa_tenant_reference_uq');
            $table->index(['tenant_id', 'shareholder_id', 'status'], 'gpa_tenant_shareholder_status_ix');
            $table->index(['tenant_id', 'representative_user_id', 'status'], 'gpa_tenant_rep_status_ix');
            $table->index(['tenant_id', 'effective_from', 'effective_until', 'status'], 'gpa_tenant_effective_ix');
        });

        Schema::create('governance_proxy_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('authorization_id')->constrained('governance_proxy_authorizations')->restrictOnDelete();
            $table->foreignId('file_id')->constrained('files')->restrictOnDelete();
            $table->string('document_type', 32);
            $table->string('verification_status', 24)->default('pending');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('verified_at')->nullable();
            $table->text('verification_note')->nullable();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['authorization_id', 'document_type', 'file_id'], 'gpd_authorization_doc_uq');
            $table->index(['tenant_id', 'authorization_id', 'verification_status'], 'gpd_tenant_auth_status_ix');
        });

        Schema::create('governance_proxy_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('authorization_id')->constrained('governance_proxy_authorizations')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 48);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->json('payload')->nullable();
            $table->dateTime('occurred_at');
            $table->index(['tenant_id', 'authorization_id', 'occurred_at'], 'gpe_tenant_auth_time_ix');
        });

        Schema::table('governance_meeting_proxies', function (Blueprint $table): void {
            $table->foreignId('authorization_id')->nullable()
                ->after('meeting_id')
                ->constrained('governance_proxy_authorizations')
                ->nullOnDelete();
            $table->unique(['meeting_id', 'authorization_id'], 'gmp_meeting_authorization_uq');
        });
    }

    public function down(): void
    {
        Schema::table('governance_meeting_proxies', function (Blueprint $table): void {
            $table->dropUnique('gmp_meeting_authorization_uq');
            $table->dropConstrainedForeignId('authorization_id');
        });
        Schema::dropIfExists('governance_proxy_events');
        Schema::dropIfExists('governance_proxy_documents');
        Schema::dropIfExists('governance_proxy_authorizations');
    }
};
