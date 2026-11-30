<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('governance_proxy_authorizations', function (Blueprint $table): void {
            $table->string('appointment_scope_type', 16)->nullable()->after('authority_scope');
            $table->unsignedBigInteger('appointment_scope_id')->nullable()->after('appointment_scope_type');
            $table->index(
                ['tenant_id', 'appointment_scope_type', 'appointment_scope_id', 'status'],
                'gpa_tenant_scope_target_status_ix'
            );
        });
    }

    public function down(): void
    {
        Schema::table('governance_proxy_authorizations', function (Blueprint $table): void {
            $table->dropIndex('gpa_tenant_scope_target_status_ix');
            $table->dropColumn(['appointment_scope_type', 'appointment_scope_id']);
        });
    }
};
