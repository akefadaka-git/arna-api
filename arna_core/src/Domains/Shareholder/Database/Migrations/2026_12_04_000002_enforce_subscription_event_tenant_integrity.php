<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('share_subscriptions', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'share_subscriptions_tenant_id_id_unique');
        });

        Schema::table('share_subscription_events', function (Blueprint $table): void {
            $table->dropForeign('share_subscription_events_share_subscription_id_foreign');
            $table->foreign(
                ['tenant_id', 'share_subscription_id'],
                'share_subscription_events_tenant_subscription_fk',
            )->references(['tenant_id', 'id'])
                ->on('share_subscriptions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('share_subscription_events', function (Blueprint $table): void {
            $table->dropForeign('share_subscription_events_tenant_subscription_fk');
            $table->foreign('share_subscription_id', 'share_subscription_events_share_subscription_id_foreign')
                ->references('id')
                ->on('share_subscriptions')
                ->restrictOnDelete();
        });

        Schema::table('share_subscriptions', function (Blueprint $table): void {
            $table->dropUnique('share_subscriptions_tenant_id_id_unique');
        });
    }
};
