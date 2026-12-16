<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('governance_election_candidates', function (Blueprint $table): void {
            $table->string('candidate_phone', 20)->nullable();
            $table->string('candidate_address', 255)->nullable();
            $table->string('education_level', 160)->nullable();
            $table->text('work_experience')->nullable();
            $table->string('candidate_signature', 160)->nullable();
            $table->date('candidate_signed_date')->nullable();
            $table->dateTime('candidate_confirmed_at')->nullable();
        });

        Schema::table('governance_election_nomination_submissions', function (Blueprint $table): void {
            $table->string('application_number', 48)->nullable();
            $table->string('nominator_phone', 20)->nullable();
            $table->string('nominator_signature', 160)->nullable();
            $table->date('nominator_signed_date')->nullable();
            $table->dateTime('nominator_signed_at')->nullable();
            $table->string('committee_status', 32)->default('pending_receipt');
            $table->dateTime('committee_received_at')->nullable();
            $table->foreignId('committee_received_by_user_id')->nullable()
                ->constrained('users', 'id', 'gov_nom_committee_received_by_fk')->restrictOnDelete();
            $table->string('committee_received_by_name', 160)->nullable();
            $table->text('committee_remarks')->nullable();
            $table->string('committee_head_name', 160)->nullable();
            $table->string('committee_signature', 160)->nullable();
            $table->date('committee_signed_date')->nullable();
            $table->dateTime('committee_signed_at')->nullable();
            $table->unique(['tenant_id', 'election_id', 'application_number'], 'gov_nom_application_no_uq');
            $table->index(['tenant_id', 'election_id', 'committee_status'], 'gov_nom_committee_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('governance_election_nomination_submissions', function (Blueprint $table): void {
            $table->dropUnique('gov_nom_application_no_uq');
            $table->dropIndex('gov_nom_committee_status_idx');
            $table->dropForeign('gov_nom_committee_received_by_fk');
            $table->dropColumn([
                'application_number',
                'nominator_phone',
                'nominator_signature',
                'nominator_signed_date',
                'nominator_signed_at',
                'committee_status',
                'committee_received_at',
                'committee_received_by_user_id',
                'committee_received_by_name',
                'committee_remarks',
                'committee_head_name',
                'committee_signature',
                'committee_signed_date',
                'committee_signed_at',
            ]);
        });

        Schema::table('governance_election_candidates', function (Blueprint $table): void {
            $table->dropColumn([
                'candidate_phone',
                'candidate_address',
                'education_level',
                'work_experience',
                'candidate_signature',
                'candidate_signed_date',
                'candidate_confirmed_at',
            ]);
        });
    }
};
