<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('governance_election_candidate_decisions', function (Blueprint $table): void {
            $table->json('rule_set_approval_snapshot')->nullable()
                ->after('rule_set_digest');
        });
    }

    public function down(): void
    {
        Schema::table('governance_election_candidate_decisions', function (Blueprint $table): void {
            $table->dropColumn('rule_set_approval_snapshot');
        });
    }
};
