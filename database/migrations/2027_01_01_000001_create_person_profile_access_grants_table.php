<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('person_profile_access_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('person_id')->constrained('people')->restrictOnDelete();
            $table->foreignId('grantee_user_id')->constrained('users')->restrictOnDelete();
            $table->string('field_key', 80);
            $table->string('action', 16);
            $table->string('purpose', 120);
            $table->string('scope_type', 32);
            $table->string('scope_id', 120);
            $table->string('effect', 8);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('granted_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 1000);
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revocation_reason', 1000)->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'person_id', 'grantee_user_id', 'purpose', 'action', 'scope_type', 'scope_id'],
                'person_profile_grant_lookup',
            );
            $table->index(['grantee_user_id', 'revoked_at', 'starts_at', 'ends_at'], 'person_profile_grant_lifecycle');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('person_profile_access_grants');
    }
};
