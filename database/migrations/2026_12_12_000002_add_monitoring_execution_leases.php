<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_monitoring_configurations', function (Blueprint $table): void {
            $table->uuid('lease_token')->nullable()->after('next_check_at');
            $table->timestamp('lease_expires_at')->nullable()->after('lease_token');
            $table->timestamp('last_claimed_at')->nullable()->after('lease_expires_at');
            $table->index(['enabled', 'next_check_at', 'lease_expires_at'], 'tenant_monitor_claim_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_monitoring_configurations', function (Blueprint $table): void {
            $table->dropIndex('tenant_monitor_claim_idx');
            $table->dropColumn(['lease_token', 'lease_expires_at', 'last_claimed_at']);
        });
    }
};
