<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    /**
     * Keep application-scoped role history attached to its canonical application.
     * A deleted application must never null an active authorization dimension.
     */
    public function up(): void
    {
        if (! Schema::hasTable('user_role_assignments')
            || ! Schema::hasColumn('user_role_assignments', 'application_id')
            || ! Schema::hasTable('platform_applications')) {
            return;
        }

        // This migration inspects and alters MySQL foreign-key metadata. SQLite
        // has no information_schema; its test schema retains the FK definition
        // established by the initial migration and must not run this DDL.
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $constraints = DB::select(
            "SELECT kcu.CONSTRAINT_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME,
                    rc.DELETE_RULE, rc.UPDATE_RULE
             FROM information_schema.KEY_COLUMN_USAGE kcu
             JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
               ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
              AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
             WHERE kcu.CONSTRAINT_SCHEMA = DATABASE()
               AND kcu.TABLE_NAME = 'user_role_assignments'
               AND kcu.COLUMN_NAME = 'application_id'
               AND kcu.REFERENCED_TABLE_NAME IS NOT NULL"
        );

        $hasCanonicalConstraint = false;
        foreach ($constraints as $constraint) {
            $canonical = $constraint->REFERENCED_TABLE_NAME === 'platform_applications'
                && $constraint->REFERENCED_COLUMN_NAME === 'id'
                && in_array(strtoupper((string) $constraint->DELETE_RULE), ['RESTRICT', 'NO ACTION'], true);

            if ($canonical && ! $hasCanonicalConstraint) {
                $hasCanonicalConstraint = true;
                continue;
            }

            Schema::table('user_role_assignments', function (Blueprint $table) use ($constraint): void {
                $table->dropForeign((string) $constraint->CONSTRAINT_NAME);
            });
        }

        if (! $hasCanonicalConstraint) {
            Schema::table('user_role_assignments', function (Blueprint $table): void {
                $table->foreign('application_id', 'user_role_assignments_application_scope_fk')
                    ->references('id')->on('platform_applications')
                    ->restrictOnDelete()->restrictOnUpdate();
            });
        }
    }

    public function down(): void
    {
        // Forward-only integrity hardening: do not weaken persisted authorization history.
    }
};
