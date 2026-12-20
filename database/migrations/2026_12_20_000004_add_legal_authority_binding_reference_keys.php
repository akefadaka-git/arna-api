<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        $this->assertUnique('governance_authority_grants', ['tenant_id', 'id']);
        $this->assertUnique('governance_authority_grants', [
            'tenant_id', 'id', 'governance_body_id', 'governance_position_id', 'grantee_person_id', 'action',
        ]);
        $this->assertUnique('documents', [
            'tenant_id', 'id', 'immutable_file_version_id', 'file_id', 'file_version',
        ]);

        Schema::table('governance_authority_grants', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'gag_tenant_id_unique');
            $table->unique(
                ['tenant_id', 'id', 'governance_body_id', 'governance_position_id', 'grantee_person_id', 'action'],
                'gag_legal_binding_scope_unique',
            );
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->unique(
                ['tenant_id', 'id', 'immutable_file_version_id', 'file_id', 'file_version'],
                'documents_legal_source_evidence_unique',
            );
        });
    }

    private function assertUnique(string $table, array $columns): void
    {
        $group = implode(', ', $columns);
        $duplicates = DB::table($table)->select($columns)->groupBy($columns)->havingRaw('COUNT(*) > 1')->limit(1)->exists();

        if ($duplicates) {
            throw new RuntimeException("Legal Content migration preflight failed: duplicate values in {$table} ({$group}). No source rows were modified.");
        }
    }

    public function down(): void
    {
        Schema::table('documents', fn (Blueprint $table) => $table->dropUnique('documents_legal_source_evidence_unique'));
        Schema::table('governance_authority_grants', function (Blueprint $table): void {
            $table->dropUnique('gag_legal_binding_scope_unique');
            $table->dropUnique('gag_tenant_id_unique');
        });
    }
};
