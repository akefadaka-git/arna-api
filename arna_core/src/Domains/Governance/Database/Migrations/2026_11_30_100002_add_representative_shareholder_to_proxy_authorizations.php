<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        Schema::table('governance_proxy_authorizations', function (Blueprint $table) use ($driver): void {
            if ($driver === 'sqlite') {
                // SQLite cannot remove a named inline FK when rolling this
                // additive migration back; MySQL remains the FK authority.
                $table->unsignedBigInteger('representative_shareholder_id')->nullable()->after('shareholder_id');
            } else {
                $table->foreignId('representative_shareholder_id')
                    ->nullable()
                    ->after('shareholder_id')
                    ->constrained('shareholders', 'id', 'gpa_rep_shareholder_fk')
                    ->nullOnDelete();
            }
            $table->index(
                ['tenant_id', 'representative_shareholder_id', 'status'],
                'gpa_tenant_rep_shareholder_status_ix'
            );
        });
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        Schema::table('governance_proxy_authorizations', function (Blueprint $table) use ($driver): void {
            $table->dropIndex('gpa_tenant_rep_shareholder_status_ix');
            if ($driver !== 'sqlite') {
                $table->dropForeign('gpa_rep_shareholder_fk');
            }
            $table->dropColumn('representative_shareholder_id');
        });
    }
};
