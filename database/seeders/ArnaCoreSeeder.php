<?php

declare(strict_types=1);

namespace Database\Seeders;

use Database\Seeders\Data\BootstrapUsers;
use Database\Seeders\Data\ShareholderRegister;
use Database\Seeders\Data\TenantProfile;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareholderNumberReconciler;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use RuntimeException;

/**
 * Production initialization orchestrator for ARNA's canonical records.
 *
 * This flow is additive and repeatable. It never clears users, shareholder
 * rows, memberships, role grants, tokens, or permanent shareholder numbering.
 */
final class ArnaCoreSeeder extends Seeder
{
    public function run(): void
    {
        // Establish tenant, application, permission and role dependencies first.
        $this->call(ArnaBaselineSeeder::class);

        // Establish the authoritative legal-entity root before identity or finance initialization.
        $this->call(LegalEntityBootstrapSeeder::class);

        $tenant = Tenant::query()->where('slug', TenantProfile::ROW['slug'])->first();
        if ($tenant === null) {
            throw new RuntimeException('ARNA production initialization requires the canonical tenant after baseline seeding.');
        }

        $roles = Role::query()->get()->keyBy('slug')->all();
        if ($roles === []) {
            throw new RuntimeException('ARNA production initialization requires the complete role catalogue after baseline seeding.');
        }

        // Canonical administrator records precede shareholder attributions.
        $admins = app(AdminUserSeeder::class)->seed($tenant, $roles);
        $shareholders = app(ShareholderSeeder::class)->seed($tenant, $roles, $admins['super']);

        // Seed only source-grounded corporate pages as drafts; publication remains separate.
        $this->call(CorporateSiteBaselineSeeder::class);

        if (Schema::hasTable('shareholders') && Schema::hasColumn('shareholders', 'shareholder_number')) {
            app(ShareholderNumberReconciler::class)->reconcile();
        }

        $expectedShareholders = count(ShareholderRegister::ROWS);
        if (count($shareholders) !== $expectedShareholders) {
            throw new RuntimeException(sprintf(
                'ARNA identity reconciliation failed: expected %d shareholder users, got %d.',
                $expectedShareholders,
                count($shareholders),
            ));
        }

        if (! Schema::hasTable('shareholders')) {
            throw new RuntimeException('ARNA identity reconciliation failed: shareholders table is missing.');
        }

        $shareholderUserIds = array_map(static fn ($user): int => (int) $user->id, $shareholders);
        $persistedRegisterRows = DB::table('shareholders')
            ->where('tenant_id', $tenant->id)
            ->where(function ($query) use ($shareholderUserIds): void {
                $query->whereIn('user_id', $shareholderUserIds)
                    ->orWhereIn('representative_user_id', $shareholderUserIds);
            })
            ->count();

        if ($persistedRegisterRows !== $expectedShareholders) {
            throw new RuntimeException(sprintf(
                'ARNA identity reconciliation failed: expected %d shareholder profile rows, got %d.',
                $expectedShareholders,
                $persistedRegisterRows,
            ));
        }

        $this->command?->info('ARNA production initialization completed without deleting existing records.');
        $this->command?->line('Tenant: ' . TenantProfile::ROW['slug']);
        $this->command?->line('Bootstrap administrators: 2');
        $this->command?->line('Shareholder register entries and profiles: ' . $expectedShareholders);
        $this->command?->line('Total canonical user identities: ' . (2 + $expectedShareholders));
        $this->command?->line('Existing passwords, email-verification state, login audit fields and disabled account states are preserved.');
        $this->command?->line('No credentials are printed.');
        $this->command?->line('Administrator source records: ' . BootstrapUsers::SUPER_ADMIN['email'] . ', ' . BootstrapUsers::PLATFORM_ADMIN['email']);
    }
}
