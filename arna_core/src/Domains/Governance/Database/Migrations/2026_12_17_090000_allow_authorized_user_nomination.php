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
        Schema::table('governance_election_nomination_submissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('nominated_by_shareholder_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('governance_election_nomination_submissions')->whereNull('nominated_by_shareholder_id')->exists()) {
            throw new RuntimeException('Cannot restore the required shareholder nominator while authorized-user nominations exist.');
        }

        Schema::table('governance_election_nomination_submissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('nominated_by_shareholder_id')->nullable(false)->change();
        });
    }
};
