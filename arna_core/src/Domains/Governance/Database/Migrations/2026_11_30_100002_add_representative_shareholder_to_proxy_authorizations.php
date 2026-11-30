<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite cannot drop a foreign-key column by constraint name. During
        // a full rollback the preceding lifecycle migration drops this table,
        // so leave this additive column in place for SQLite rollback batches.
        if (Schema::hasColumn('governance_proxy_authorizations', 'representative_shareholder_id')) {
            return;
        }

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
        // SQLite cannot remove this named foreign-key column without
        // rebuilding the entire authorization table. Full rollback batches
        // subsequently drop that table in the preceding lifecycle migration.
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('governance_proxy_authorizations', function (Blueprint $table): void {
            $table->dropIndex('gpa_tenant_rep_shareholder_status_ix');
            $table->dropForeign('gpa_rep_shareholder_fk');
            $table->dropColumn('representative_shareholder_id');
        });
    }
};
