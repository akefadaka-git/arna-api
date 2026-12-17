<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('governance_election_nomination_submissions', function (Blueprint $table): void {
            $table->dropForeign('gov_nom_shareholder_fk');
            $table->dropUnique('gov_nom_holder_candidate_uq');
            $table->dropColumn('nominated_by_shareholder_id');
        });

        Schema::table('governance_election_nomination_submissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('nominated_by_shareholder_id')->nullable();
            $table->unique(
                ['tenant_id', 'election_id', 'candidate_id', 'nominated_by_shareholder_id'],
                'gov_nom_holder_candidate_uq',
            );
            $table->foreign(['tenant_id', 'nominated_by_shareholder_id'], 'gov_nom_shareholder_fk')
                ->references(['tenant_id', 'id'])->on('shareholders')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('governance_election_nomination_submissions')->whereNull('nominated_by_shareholder_id')->exists()) {
            throw new RuntimeException('Cannot restore the required shareholder nominator while authorized-user nominations exist.');
        }

        Schema::table('governance_election_nomination_submissions', function (Blueprint $table): void {
            $table->dropForeign('gov_nom_shareholder_fk');
            $table->dropUnique('gov_nom_holder_candidate_uq');
            $table->dropColumn('nominated_by_shareholder_id');
        });

        Schema::table('governance_election_nomination_submissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('nominated_by_shareholder_id');
            $table->unique(
                ['tenant_id', 'election_id', 'candidate_id', 'nominated_by_shareholder_id'],
                'gov_nom_holder_candidate_uq',
            );
            $table->foreign(['tenant_id', 'nominated_by_shareholder_id'], 'gov_nom_shareholder_fk')
                ->references(['tenant_id', 'id'])->on('shareholders')->restrictOnDelete();
        });
    }
};
