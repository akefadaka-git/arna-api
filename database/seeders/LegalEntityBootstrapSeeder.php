<?php

declare(strict_types=1);

namespace Database\\Seeders;

use Database\\Seeders\\Data\\TenantProfile;
use Illuminate\\Database\\Seeder;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;
use RuntimeException;

/**
 * Creates the confirmed Maale Arna legal-entity root exactly once on first install.
 *
 * The internal code is an application key, not a registration or licence number.
 * This bootstrap records only the confirmed legal name and ETB currency. It does
 * not invent registration fields, configure tax/accounting policy, approve the
 * Finance profile, or create opening balances.
 */
final class LegalEntityBootstrapSeeder extends Seeder
{
    public const CODE = 'MAALE-ARNA';
    public const LEGAL_NAME_EN = 'MAALE ARNA SC';

    public function run(): void
    {
        foreach (['legal_entities', 'finance_entity_profiles', 'finance_audit_entries', 'tenants'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("ARNA first-install legal-entity bootstrap requires the {$table} migration.");
            }
        }

        DB::transaction(function (): void {
            $tenant = DB::table('tenants')
                ->where('slug', TenantProfile::ROW['slug'])
                ->lockForUpdate()
                ->first();

            if ($tenant === null) {
                throw new RuntimeException('ARNA legal-entity bootstrap requires the canonical tenant created by the baseline seeder.');
            }

            $entity = DB::table('legal_entities')
                ->where('tenant_id', $tenant->id)
                ->where('code', self::CODE)
                ->lockForUpdate()
                ->first();

            if ($entity === null) {
                $existingEntity = DB::table('legal_entities')
                    ->where('tenant_id', $tenant->id)
                    ->lockForUpdate()
                    ->first();

                if ($existingEntity !== null) {
                    throw new RuntimeException(
                        'ARNA legal-entity bootstrap found an existing tenant legal entity with a different internal code; reconcile the authoritative source record instead of creating a duplicate.'
                    );
                }

                $now = now();
                $entityId = DB::table('legal_entities')->insertGetId([
                    'tenant_id' => $tenant->id,
                    'code' => self::CODE,
                    'name_am' => null,
                    'name_en' => self::LEGAL_NAME_EN,
                    'base_currency' => 'ETB',
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('finance_audit_entries')->insert([
                    'tenant_id' => $tenant->id,
                    'legal_entity_id' => $entityId,
                    'actor_id' => null,
                    'event_type' => 'finance.entity.bootstrap_created',
                    'subject_type' => 'legal_entity',
                    'subject_id' => $entityId,
                    'before_state' => null,
                    'after_state' => json_encode([
                        'code' => self::CODE,
                        'name_en' => self::LEGAL_NAME_EN,
                        'name_am' => null,
                        'base_currency' => 'ETB',
                        'status' => 'active',
                    ], JSON_THROW_ON_ERROR),
                    'metadata' => json_encode([
                        'source' => 'owner_confirmed_first_install_bootstrap',
                        'internal_code' => true,
                    ], JSON_THROW_ON_ERROR),
                    'occurred_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $entity = DB::table('legal_entities')->where('id', $entityId)->first();
            }

            if (
                $entity->name_en !== self::LEGAL_NAME_EN
                || $entity->base_currency !== 'ETB'
                || $entity->status !== 'active'
            ) {
                throw new RuntimeException(
                    'ARNA canonical legal-entity key exists with conflicting legal name, currency or status; bootstrap stopped without overwriting the source record.'
                );
            }

            $profile = DB::table('finance_entity_profiles')
                ->where('tenant_id', $tenant->id)
                ->where('legal_entity_id', $entity->id)
                ->lockForUpdate()
                ->first();

            if ($profile === null) {
                $now = now();
                DB::table('finance_entity_profiles')->insert([
                    'tenant_id' => $tenant->id,
                    'legal_entity_id' => $entity->id,
                    'accounting_basis' => null,
                    'functional_currency_code' => 'ETB',
                    'reporting_currency_code' => null,
                    'transaction_currency_mode' => 'base_only',
                    'profile_status' => 'setup_required',
                    'fiscal_year_start_month' => null,
                    'fiscal_year_start_day' => null,
                    'fiscal_calendar_policy_version' => null,
                    'tax_profile_status' => 'unconfigured',
                    'tax_policy_version' => null,
                    'document_numbering_policy_version' => null,
                    'approval_status' => 'pending',
                    'approved_by' => null,
                    'approved_at' => null,
                    'approval_authority_reference' => null,
                    'approval_policy_version' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });

        $this->command?->info('ARNA first-install legal entity is present; Finance setup and approval remain pending.');
    }
}
