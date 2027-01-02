<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Preserve the exact holding quantity attested to when a share certificate
 * is issued. Existing rows remain NULL: historical quantities cannot safely
 * be reconstructed from today's ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('share_certificates', function (Blueprint $table): void {
            $table->decimal('certified_quantity', 20, 4)
                ->nullable()
                ->after('share_holding_id')
                ->comment('Issuance-time holding quantity; NULL for historical records');
        });
    }

    public function down(): void
    {
        Schema::table('share_certificates', function (Blueprint $table): void {
            $table->dropColumn('certified_quantity');
        });
    }
};
