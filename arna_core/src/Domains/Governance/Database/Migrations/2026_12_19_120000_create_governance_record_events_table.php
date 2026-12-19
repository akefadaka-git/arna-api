<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_record_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('record_type', 64);
            $table->unsignedBigInteger('record_id');
            $table->foreignId('meeting_id')->nullable()
                ->constrained('governance_meetings')->restrictOnDelete();
            $table->unsignedInteger('record_version');
            $table->string('event_type', 96);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->json('event_data')->nullable();
            $table->string('request_id', 100)->nullable();
            $table->string('idempotency_key', 128);
            $table->char('idempotency_hash', 64);
            $table->dateTime('occurred_at');

            $table->unique(
                ['tenant_id', 'record_type', 'record_id', 'record_version'],
                'gre_tenant_record_version_uq',
            );
            $table->unique(
                ['tenant_id', 'idempotency_key'],
                'gre_tenant_idempotency_key_uq',
            );
            $table->index(
                ['tenant_id', 'record_type', 'record_id', 'occurred_at'],
                'gre_tenant_record_time_ix',
            );
            $table->index(
                ['tenant_id', 'meeting_id', 'record_version'],
                'gre_tenant_meeting_version_ix',
            );
        });
    }

    public function down(): void
    {
        throw new \RuntimeException(
            'Governance record history is append-only. This migration is forward-only; do not drop the event ledger.',
        );
    }
};
