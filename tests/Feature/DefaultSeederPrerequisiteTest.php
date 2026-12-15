<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\DatabaseMigrationsWithoutRollback;
use Tests\TestCase;

final class DefaultSeederPrerequisiteTest extends TestCase
{
    use DatabaseMigrationsWithoutRollback;
    public function test_default_seeder_bootstraps_the_confirmed_legal_entity_and_pending_finance_profile_idempotently(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This first-install integration test requires disposable MySQL.');
        }

        $this->assertSame(0, DB::table('legal_entities')->count());

        $exitCode = Artisan::call('db:seed', ['--force' => true]);
        $this->assertSame(0, $exitCode, Artisan::output());

        $tenantId = DB::table('tenants')->where('slug', 'main')->value('id');
        $this->assertNotNull($tenantId);

        $entity = DB::table('legal_entities')
            ->where('tenant_id', $tenantId)
            ->where('code', 'MAALE-ARNA')
            ->first();

        $this->assertNotNull($entity);
        $this->assertSame('MAALE ARNA SC', $entity->name_en);
        $this->assertNull($entity->name_am, 'No unverified Amharic legal-name transcription may be invented.');
        $this->assertSame('ETB', $entity->base_currency);
        $this->assertSame('active', $entity->status);
        $this->assertSame(1, DB::table('legal_entities')->where('tenant_id', $tenantId)->count());

        $profile = DB::table('finance_entity_profiles')
            ->where('tenant_id', $tenantId)
            ->where('legal_entity_id', $entity->id)
            ->first();

        $this->assertNotNull($profile);
        $this->assertSame('setup_required', $profile->profile_status);
        $this->assertSame('unconfigured', $profile->tax_profile_status);
        $this->assertSame('pending', $profile->approval_status);
        $this->assertNull($profile->accounting_basis);
        $this->assertSame('ETB', $profile->functional_currency_code);
        $this->assertNull($profile->reporting_currency_code);
        $this->assertNull($profile->fiscal_year_start_month);
        $this->assertNull($profile->fiscal_year_start_day);
        $this->assertNull($profile->tax_policy_version);
        $this->assertNull($profile->approved_by);
        $this->assertNull($profile->approved_at);
        $this->assertSame(1, DB::table('finance_audit_entries')
            ->where('event_type', 'finance.entity.bootstrap_created')
            ->where('subject_id', $entity->id)
            ->count());

        $this->assertSame(0, DB::table('journal_entries')->count());
        $this->assertSame(0, DB::table('journal_lines')->count());

        $entityCreatedAt = $entity->created_at;
        $profileCreatedAt = $profile->created_at;
        $auditCount = DB::table('finance_audit_entries')->count();

        $repeatExitCode = Artisan::call('db:seed', ['--force' => true]);
        $this->assertSame(0, $repeatExitCode, Artisan::output());

        $this->assertSame(1, DB::table('legal_entities')->where('tenant_id', $tenantId)->count());
        $this->assertSame($entityCreatedAt, DB::table('legal_entities')->where('id', $entity->id)->value('created_at'));
        $this->assertSame($profileCreatedAt, DB::table('finance_entity_profiles')->where('legal_entity_id', $entity->id)->value('created_at'));
        $this->assertSame($auditCount, DB::table('finance_audit_entries')->count());
        $this->assertSame(0, DB::table('journal_entries')->count());
        $this->assertSame(0, DB::table('journal_lines')->count());
    }
}
