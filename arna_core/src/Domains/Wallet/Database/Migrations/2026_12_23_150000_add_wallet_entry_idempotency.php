<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_entries', function (Blueprint $table): void {
            $table->string('idempotency_key', 128)->nullable()->after('reference_id')
                ->comment('Stable cross-domain idempotency key for replay-safe source credits');

            $table->unique(['wallet_id', 'idempotency_key'], 'we_wallet_idempotency_uq');
            $table->unique('reversed_entry_id', 'we_reversed_entry_uq');
        });
    }

    public function down(): void
    {
        Schema::table('wallet_entries', function (Blueprint $table): void {
            $table->dropUnique('we_wallet_idempotency_uq');
            $table->dropUnique('we_reversed_entry_uq');
            $table->dropColumn('idempotency_key');
        });
    }
};
