<?php

declare(strict_types=1);

/* Runs Governance application, permission, shareholder proxy-grant and role seeders in dependency order. */

namespace MaaleArna\Arna\Core\Domains\Governance\Database\Seeders;

use Illuminate\Database\Seeder;

/** Runs Governance seeders in dependency order. */
final class GovernanceSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * Chains the six Governance seeders in dependency order. The order is
     * dictated by the application and permission foreign-key references:
     *
     *   · `app.governance.access` references the
     *     `platform_applications` row created by the first seeder.
     *   · `role_has_permissions.permission_id` references permission
     *     rows created by the second and third seeders; both must run
     *     before the role matrix is synchronized.
     *
     * See the file-level change-verification block
     * §"Why application-first, then permissions, then roles" for the
     * full reasoning.
     *
     * @return void
     */
    public function run(): void
    {
        $this->call([
            GovernanceApplicationSeeder::class,
            GovernancePermissionsSeeder::class,
            ProxyPermissionsSeeder::class,
            GovernanceElectionCommitteePermissionsSeeder::class,
            GovernanceRolesSeeder::class,
            // Apply shareholder self-service proxy grants after the Governance
            // matrix, whose composite sync replaces Governance-domain pivots.
            ProxyRolePermissionsSeeder::class,
        ]);
    }
}