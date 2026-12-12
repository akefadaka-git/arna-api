<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class GovernanceElectionApiContractTest extends TestCase
{
    public function test_election_workspace_read_routes_are_registered_with_the_expected_permissions(): void
    {
        $expected = [
            'api.governance.elections.index' => ['GET', 'api/governance/elections', 'auth.permission:governance.election.view'],
            'api.governance.elections.show' => ['GET', 'api/governance/elections/{election}', 'auth.permission:governance.election.view'],
            'api.governance.elections.nomination-window.show' => ['GET', 'api/governance/elections/{election}/nomination-window', 'auth.permission:governance.election.view'],
            'api.governance.elections.authority-evidence.index' => ['GET', 'api/governance/elections/{election}/authority-evidence', 'auth.permission:governance.election.view'],
            'api.governance.elections.committee.members.index' => ['GET', 'api/governance/elections/{election}/committee/members', 'auth.permission:governance.election.committee.view'],
            'api.governance.elections.shareholder-source-snapshots.index' => ['GET', 'api/governance/elections/{election}/shareholder-source-snapshots', 'auth.permission:governance.election.register.view'],
            'api.governance.elections.shareholder-source-snapshots.show' => ['GET', 'api/governance/elections/{election}/shareholder-source-snapshots/{snapshot}', 'auth.permission:governance.election.register.view'],
            'api.governance.elections.proxy-entitlements.index' => ['GET', 'api/governance/elections/{election}/proxy-entitlements', 'auth.permission:governance.election.proxy.view'],
        ];

        foreach ($expected as $name => [$method, $uri, $middleware]) {
            $route = Route::getRoutes()->getByName($name);
            self::assertNotNull($route, "Missing election contract route: {$name}");
            self::assertContains($method, $route->methods());
            self::assertSame($uri, $route->uri());
            self::assertContains($middleware, $route->gatherMiddleware());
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
