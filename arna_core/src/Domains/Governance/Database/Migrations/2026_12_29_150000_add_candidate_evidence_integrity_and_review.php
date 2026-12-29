<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('governance_election_candidate_evidence', function (Blueprint $table): void {
            $table->char('content_sha256', 64)->nullable()->after('metadata_digest');
            $table->unsignedBigInteger('uploaded_by')->nullable()->after('content_sha256');
            $table->dateTime('uploaded_at')->nullable()->after('uploaded_by');
            $table->string('review_status', 16)->default('pending_review')->after('uploaded_at');
            $table->unsignedBigInteger('reviewed_by')->nullable()->after('review_status');
            $table->dateTime('reviewed_at')->nullable()->after('reviewed_by');
            $table->string('review_reason', 2000)->nullable()->after('reviewed_at');
            $table->foreign('reviewed_by', 'gov_candidate_evidence_reviewer_fk')
                ->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'election_id', 'candidate_id', 'review_status'], 'gov_candidate_evidence_review_idx');
        });
    }

    public function down(): void
    {
        Schema::table('governance_election_candidate_evidence', function (Blueprint $table): void {
            $table->dropForeign('gov_candidate_evidence_reviewer_fk');
            $table->dropIndex('gov_candidate_evidence_review_idx');
            $table->dropColumn([
                'content_sha256',
                'uploaded_by',
                'uploaded_at',
                'review_status',
                'reviewed_by',
                'reviewed_at',
                'review_reason',
            ]);
        });
    }
};
