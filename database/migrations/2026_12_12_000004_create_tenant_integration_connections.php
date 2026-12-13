<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_integration_connections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained('platform_integrations')->restrictOnDelete();
            $table->string('connection_key', 120);
            $table->string('display_name', 180);
            $table->string('environment', 24)->default('production');
            $table->string('endpoint_url', 2048)->nullable();
            // Secret-manager locator only; never serialize or resolve it in tenant APIs.
            $table->string('credential_reference', 255)->nullable();
            $table->string('lifecycle_state', 24)->default('draft')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'connection_key'], 'tic_tenant_connection_key_unique');
            $table->index(['tenant_id', 'lifecycle_state', 'created_at'], 'tic_tenant_state_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_integration_connections');
    }
};
