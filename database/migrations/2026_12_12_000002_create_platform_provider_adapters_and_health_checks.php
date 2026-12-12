<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_provider_adapters', function (Blueprint $table): void {
            $table->id();
            $table->string('adapter_key', 120)->unique();
            $table->string('name', 180);
            $table->string('version', 40);
            $table->string('transport', 24)->default('https');
            $table->string('health_check_path', 255)->default('/health');
            $table->json('allowed_hosts');
            $table->string('lifecycle_state', 24)->default('draft')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('platform_integrations', function (Blueprint $table): void {
            $table->foreignId('adapter_id')->nullable()->after('provider_key')
                ->constrained('platform_provider_adapters')->nullOnDelete();
        });

        Schema::create('platform_integration_health_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('integration_id')->constrained('platform_integrations')->cascadeOnDelete();
            $table->foreignId('adapter_id')->constrained('platform_provider_adapters')->restrictOnDelete();
            $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('outcome', 24)->index();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->char('evidence_sha256', 64)->nullable();
            $table->timestamp('checked_at')->index();
            $table->timestamps();
            $table->index(['integration_id', 'checked_at'], 'pihc_integration_checked_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_integration_health_checks');
        Schema::table('platform_integrations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('adapter_id');
        });
        Schema::dropIfExists('platform_provider_adapters');
    }
};
