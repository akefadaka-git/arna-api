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
        Schema::table('finance_inbox_events', function (Blueprint $table): void {
            $table->string('source_aggregate_type', 64)->nullable()->after('source_type');
            $table->string('source_aggregate_id', 128)->nullable()->after('source_aggregate_type');
            $table->string('source_transaction_id', 128)->nullable()->after('source_aggregate_id');
            $table->string('correlation_id', 160)->nullable()->after('source_transaction_id');
        });

        // Backfill only events that already carry the versioned contract.
        DB::table('finance_inbox_events')
            ->select(['id', 'payload'])
            ->orderBy('id')
            ->chunkById(200, function ($events): void {
                foreach ($events as $event) {
                    $payload = is_array($event->payload)
                        ? $event->payload
                        : json_decode((string) $event->payload, true);
                    $identity = is_array($payload) ? ($payload['_finance_event'] ?? null) : null;
                    if (!is_array($identity)) {
                        continue;
                    }

                    DB::table('finance_inbox_events')->where('id', $event->id)->update([
                        'source_aggregate_type' => $identity['source_aggregate_type'] ?? null,
                        'source_aggregate_id' => $identity['source_aggregate_id'] ?? null,
                        'source_transaction_id' => $identity['source_transaction_id'] ?? null,
                        'correlation_id' => $identity['correlation_id'] ?? null,
                    ]);
                }
            });

        Schema::table('finance_inbox_events', function (Blueprint $table): void {
            $table->unique(
                ['tenant_id', 'source_type', 'source_transaction_id', 'event_type', 'source_version'],
                'finance_inbox_transaction_identity_unique'
            );
            $table->index(['tenant_id', 'correlation_id'], 'finance_inbox_correlation_index');
        });
    }

    public function down(): void
    {
        Schema::table('finance_inbox_events', function (Blueprint $table): void {
            $table->dropUnique('finance_inbox_transaction_identity_unique');
            $table->dropIndex('finance_inbox_correlation_index');
            $table->dropColumn([
                'source_aggregate_type',
                'source_aggregate_id',
                'source_transaction_id',
                'correlation_id',
            ]);
        });
    }
};
