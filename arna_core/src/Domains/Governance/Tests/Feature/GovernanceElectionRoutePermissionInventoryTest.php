<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceApplicationSeeder;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceElectionCommitteePermissionsSeeder;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernancePermissionsSeeder;
use MaaleArna\Arna\Core\Domains\Governance\Http\Controllers\GovernanceElectionAuthorityController;
use MaaleArna\Arna\Core\Domains\Governance\Http\Controllers\GovernanceElectionCandidateCaseController;
use MaaleArna\Arna\Core\Domains\Governance\Http\Controllers\GovernanceElectionCandidateController;
use MaaleArna\Arna\Core\Domains\Governance\Http\Controllers\GovernanceElectionCommitteeAppointmentController;
use MaaleArna\Arna\Core\Domains\Governance\Http\Controllers\GovernanceElectionCommitteeSecurityController;
use MaaleArna\Arna\Core\Domains\Governance\Http\Controllers\GovernanceElectionVoterRegisterController;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionRoutePermissionInventory;
use Tests\TestCase;

final class GovernanceElectionRoutePermissionInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_candidate_committee_authority_and_voter_register_route_has_an_inventory_permission_and_tenant_guards(): void
    {
        $this->seed(GovernanceApplicationSeeder::class);
        $this->seed(GovernancePermissionsSeeder::class);
        $this->seed(GovernanceElectionCommitteePermissionsSeeder::class);

        $controllers = [
            GovernanceElectionAuthorityController::class,
            GovernanceElectionCandidateCaseController::class,
            GovernanceElectionCandidateController::class,
            GovernanceElectionCommitteeAppointmentController::class,
            GovernanceElectionCommitteeSecurityController::class,
            GovernanceElectionVoterRegisterController::class,
        ];
        $seen = [];
        foreach (Route::getRoutes() as $route) {
            $controllerClass = $route->getControllerClass();
            $uri = $route->uri();
            $controllerInScope = in_array($controllerClass, $controllers, true);
            $uriInScope = str_contains($uri, 'elections/')
                && preg_match('/candidate|nomination|committee|authority-evidence|voter-registers/i', $uri) === 1;
            if (!$controllerInScope && !$uriInScope) {
                continue;
            }

            $routeName = (string) $route->getName();
            $suffix = GovernanceElectionRoutePermissionInventory::suffixForRouteName($routeName);
            $this->assertNotNull($suffix, 'Unclassified election route: ' . $routeName . ' (' . $uri . ')');
            $this->assertArrayHasKey($suffix, GovernanceElectionRoutePermissionInventory::routePermissions());
            $permission = GovernanceElectionRoutePermissionInventory::routePermissions()[$suffix];
            $middleware = $route->gatherMiddleware();
            $this->assertTrue(
                count(array_filter($middleware, static fn (string $m): bool => str_contains(strtolower($m), 'sanctum'))) > 0,
                'Missing authenticated Sanctum guard on ' . $routeName,
            );
            $this->assertTrue(
                count(array_filter($middleware, static fn (string $m): bool => str_contains(strtolower($m), 'tenant'))) > 0,
                'Missing tenant-membership guard on ' . $routeName,
            );
            $this->assertTrue(
                count(array_filter($middleware, static fn (string $m): bool =>
                    str_contains(strtolower($m), 'permission') && str_contains($m, $permission)
                )) > 0,
                'Missing least-privilege permission ' . $permission . ' on ' . $routeName,
            );

            $seen[] = $suffix;
        }

        $expected = array_keys(GovernanceElectionRoutePermissionInventory::routePermissions());
        sort($expected);
        sort($seen);
        $this->assertSame($expected, $seen, 'The inventory must cover every in-scope route exactly once.');

        $forbiddenSelfServicePermissions = [
            'governance.election.committee.administer',
            'governance.election.committee.appoint',
            'governance.election.committee.revoke',
            'governance.election.committee.audit.view',
        ];
        foreach (GovernanceElectionRoutePermissionInventory::routePermissions() as $suffix => $permission) {
            if (str_contains($suffix, 'nominations.') || str_contains($suffix, 'candidates.') || str_contains($suffix, 'candidacies')) {
                $this->assertNotContains(
                    $permission,
                    $forbiddenSelfServicePermissions,
                    'Candidate/nominator routes must never grant or assign committee authority: ' . $suffix,
                );
            }
            $this->assertTrue(
                Permission::query()->where('slug', $permission)->where('is_active', true)->exists(),
                'Permission is not registered: ' . $permission,
            );
        }

        $voterRegisterPermissions = array_intersect_key(
            GovernanceElectionRoutePermissionInventory::routePermissions(),
            array_flip([
                'elections.voter-registers.index',
                'elections.voter-registers.store',
                'elections.voter-registers.show',
                'elections.voter-registers.reconcile',
            ]),
        );
        $this->assertSame([
            'elections.voter-registers.index' => 'governance.election.register.view',
            'elections.voter-registers.store' => 'governance.election.register.prepare',
            'elections.voter-registers.show' => 'governance.election.register.view',
            'elections.voter-registers.reconcile' => 'governance.election.register.reconcile',
        ], $voterRegisterPermissions);
    }

    public function test_permission_seeders_register_definitions_without_changing_role_or_user_grants(): void
    {
        $grantTables = ['role_permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions'];
        $before = [];
        foreach ($grantTables as $table) {
            if (Schema::hasTable($table)) {
                $before[$table] = DB::table($table)->count();
            }
        }

        $this->seed(GovernanceApplicationSeeder::class);
        $this->seed(GovernancePermissionsSeeder::class);
        $this->seed(GovernanceElectionCommitteePermissionsSeeder::class);

        $after = [];
        foreach (array_keys($before) as $table) {
            $after[$table] = DB::table($table)->count();
        }
        $this->assertSame($before, $after, 'Permission registration must not grant permissions to roles or users.');
    }
}
