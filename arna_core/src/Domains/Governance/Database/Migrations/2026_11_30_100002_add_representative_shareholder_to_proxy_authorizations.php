<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('governance_proxy_authorizations', function (Blueprint $table): void {
            $table->foreignId('representative_shareholder_id')
                ->nullable()
                ->after('shareholder_id')
                ->constrained('shareholders', 'id', 'gpa_rep_shareholder_fk')
                ->nullOnDelete();
            $table->index(
                ['tenant_id', 'representative_shareholder_id', 'status'],
                'gpa_tenant_rep_shareholder_status_ix'
            );
        });
    }

    public function down(): void
    {
        Schema::table('governance_proxy_authorizations', function (Blueprint $table): void {
            $table->dropIndex('gpa_tenant_rep_shareholder_status_ix');

            // SQLite rebuilds the table to remove a foreign-key column and
            // cannot compile DROP FOREIGN KEY by constraint name. Dropping
            // the column removes its inline FK during that rebuild.
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                $table->dropForeign('gpa_rep_shareholder_fk');
            }

            $table->dropColumn('representative_shareholder_id');
        });
    }
};
