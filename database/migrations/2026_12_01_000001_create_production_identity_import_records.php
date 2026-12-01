<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_identity_import_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('source_reference', 191);
            $table->string('source_record_key', 191);
            $table->char('record_hash', 64);
            $table->string('disposition', 16);
            $table->foreignId('person_id')->nullable()->constrained('people')->restrictOnDelete();
            $table->foreignId('shareholder_id')->nullable()->constrained('shareholders')->restrictOnDelete();
            $table->foreignId('processed_by')->constrained('users')->restrictOnDelete();
            $table->string('evidence_reference', 191);
            $table->string('reason', 500);
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'source_reference', 'source_record_key'],
                'production_identity_import_source_unique',
            );
            $table->index(['tenant_id', 'shareholder_id'], 'production_identity_import_holder_index');
            $table->index(['tenant_id', 'person_id'], 'production_identity_import_person_index');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('production_identity_import_records')
            && DB::table('production_identity_import_records')->exists()) {
            throw new RuntimeException(
                'Cannot roll back production identity import history while imported records exist.',
            );
        }

        Schema::dropIfExists('production_identity_import_records');
    }
};
