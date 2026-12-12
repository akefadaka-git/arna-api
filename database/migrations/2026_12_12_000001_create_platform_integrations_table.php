<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_integrations', function (Blueprint $table): void {
            $table->id();
            $table->string('integration_key', 120)->unique();
            $table->string('provider_key', 100)->index();
            $table->string('name', 180);
            $table->string('category', 40)->index();
            $table->string('environment', 24)->default('production')->index();
            $table->string('endpoint_url', 2048)->nullable();
            // A vault/secret-manager locator only. Secret material is never stored here.
            $table->string('credential_reference', 255)->nullable();
            $table->string('lifecycle_state', 24)->default('draft')->index();
            $table->string('health_state', 24)->default('not_observed');
            $table->string('evidence_state', 40)->default('registration_only');
            $table->json('metadata')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['provider_key', 'environment']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_integrations');
    }
};
