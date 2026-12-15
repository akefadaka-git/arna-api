<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class GovernanceElectionApiContractTest extends TestCase
{
    public function test_candidate_self_service_route_is_authenticated_tenant_scoped_and_identity_authorized(): void
    {
        $route = Route::getRoutes()->getByName('api.governance.elections.my-candidacies.index');

        self::assertNotNull($route);
        self::assertSame(['GET', 'HEAD'], $route->methods());
        self::assertSame('api/governance/elections/my/candidacies', $route->uri());
        self::assertContains('auth:sanctum', $route->gatherMiddleware());
        self::assertContains('tenant.membership', $route->gatherMiddleware());
        self::assertFalse(
            collect($route->gatherMiddleware())->contains(
                static fn (string $middleware): bool => str_starts_with($middleware, 'auth.permission:')
            ),
            'Candidate self-service authorization is identity-scoped in the domain service, not a staff permission.',
        );
    }

    public function test_election_workspace_read_routes_are_registered_with_the_expected_permissions(): void
    {
        $expected = [
            'api.governance.elections.index' => ['GET', 'api/governance/elections', 'auth.permission:permission,governance.election.view'],
            'api.governance.elections.show' => ['GET', 'api/governance/elections/{election}', 'auth.permission:permission,governance.election.view'],
            'api.governance.elections.nomination-window.show' => ['GET', 'api/governance/elections/{election}/nomination-window', 'auth.permission:permission,governance.election.view'],
            'api.governance.elections.authority-evidence.index' => ['GET', 'api/governance/elections/{election}/authority-evidence', 'auth.permission:permission,governance.election.view'],
            'api.governance.elections.committee.members.index' => ['GET', 'api/governance/elections/{election}/committee/members', 'auth.permission:permission,governance.election.committee.view'],
            'api.governance.elections.shareholder-source-snapshots.index' => ['GET', 'api/governance/elections/{election}/shareholder-source-snapshots', 'auth.permission:permission,governance.election.register.view'],
            'api.governance.elections.shareholder-source-snapshots.show' => ['GET', 'api/governance/elections/{election}/shareholder-source-snapshots/{snapshot}', 'auth.permission:permission,governance.election.register.view'],
            'api.governance.elections.proxy-entitlements.index' => ['GET', 'api/governance/elections/{election}/proxy-entitlements', 'auth.permission:permission,governance.election.proxy.view'],
        ];

        foreach ($expected as $name => [$method, $uri, $middleware]) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Missing election contract route: {$name}");
            self::assertContains($method, $route->methods());
            self::assertSame($uri, $route->uri());
            self::assertContains($middleware, $route->gatherMiddleware());
        }
    }

    public function test_candidate_objection_and_appeal_routes_are_registered_with_authority_bound_permissions(): void
    {
        $expected = [
            'api.governance.elections.my-candidate-cases.index' => ['GET', 'api/governance/elections/my/candidate-cases', null],
            'api.governance.elections.candidate-case-windows.mine' => ['GET', 'api/governance/elections/{election}/candidate-case-windows', null],
            'api.governance.elections.candidate-cases.index' => ['GET', 'api/governance/elections/{election}/candidate-cases', 'auth.permission:permission,governance.election.committee.decide'],
            'api.governance.elections.candidate-case-windows.configure' => ['POST', 'api/governance/elections/{election}/candidate-case-windows', 'auth.permission:permission,governance.election.manage'],
            'api.governance.elections.candidates.objections.store' => ['POST', 'api/governance/elections/{election}/candidates/{candidate}/objections', null],
            'api.governance.elections.candidates.appeals.store' => ['POST', 'api/governance/elections/{election}/candidates/{candidate}/appeals', null],
            'api.governance.elections.candidate-cases.review' => ['POST', 'api/governance/elections/{election}/candidate-cases/{case}/review', 'auth.permission:permission,governance.election.committee.decide'],
            'api.governance.elections.candidate-cases.decision' => ['POST', 'api/governance/elections/{election}/candidate-cases/{case}/decision', 'auth.permission:permission,governance.election.committee.decide'],
        ];

        foreach ($expected as $name => [$method, $uri, $permission]) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Missing candidate case route: {$name}");
            self::assertContains($method, $route->methods());
            self::assertSame($uri, $route->uri());
            if ($permission !== null) {
                self::assertContains($permission, $route->gatherMiddleware());
            }
        }
    }

    public function test_online_is_not_a_supported_entitlement_reservation_channel(): void
    {
        $controller = file_get_contents(base_path('arna_core/src/Domains/Governance/Http/Controllers/GovernanceElectionProxyEntitlementController.php'));
        self::assertIsString($controller);
        self::assertStringContainsString("'channel' => ['required', 'in:personal,physical']", $controller);
        self::assertStringNotContainsString("'channel' => ['required', 'in:personal,physical,online']", $controller);
    }
}
