<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    /**
     * Prevent tenant/application deletion from cascading through roles and
     * erasing the canonical role pivot and its authorization history.
     */
    public function up(): void
    {
        if (! Schema::hasTable('roles') || DB::getDriverName() !== 'mysql') {
            // The FK replacement below uses MySQL constraint names and ALTER
            // semantics. Non-MySQL test drivers keep their original FK metadata.
            return;
        }

        Schema::table('roles', function (Blueprint $table): void {
            $table->dropForeign('roles_tenant_id_foreign');
            $table->dropForeign('roles_application_id_foreign');

            $table->foreign('tenant_id', 'roles_tenant_scope_fk')
                ->references('id')->on('tenants')
                ->restrictOnDelete()->cascadeOnUpdate();

            $table->foreign('application_id', 'roles_application_scope_fk')
                ->references('id')->on('platform_applications')
                ->restrictOnDelete()->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        // Forward-only integrity hardening: do not restore cascading deletion
        // for role scopes whose authorization history may now be persisted.
    }
};
