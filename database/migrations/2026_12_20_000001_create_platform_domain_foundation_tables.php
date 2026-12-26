<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('business_domains', function (Blueprint $table): void {
            $table->id(); $table->string('domain_code',3)->unique(); $table->string('slug',80)->unique();
            $table->string('name_en',180); $table->text('description')->nullable(); $table->string('catalogue_version',16);
            $table->string('implementation_state',24)->default('planned'); $table->json('metadata')->nullable(); $table->timestamps();
            $table->index(['implementation_state','domain_code'],'business_domains_state_code_idx');
        });
        Schema::create('platform_capabilities', function (Blueprint $table): void {
            $table->id(); $table->string('capability_key',80)->unique(); $table->string('name_en',180);
            $table->text('description')->nullable(); $table->string('implementation_state',24)->default('partial');
            $table->json('metadata')->nullable(); $table->timestamps();
            $table->index(['implementation_state','capability_key'],'platform_capabilities_state_key_idx');
        });
    }
    public function down(): void { Schema::dropIfExists('platform_capabilities'); Schema::dropIfExists('business_domains'); }
};
