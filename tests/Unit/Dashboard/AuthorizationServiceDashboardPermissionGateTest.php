<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\ExecutiveOverviewAccessPolicy;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Dashboard\Security\AuthorizationServiceDashboardPermissionGate;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AuthorizationServiceDashboardPermissionGateTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    #[Test]
    public function family_manifest_audience_can_only_restrict_the_frozen_executive_audience(): void
    {
        [$gate, $user] = $this->gateWithNoMatchingAudience();

        self::assertFalse($gate->hasFamilyEntryPermission('dashboard.executive.view', ['auditor'], $user, 7));
    }

    #[Test]
    public function tenant_widget_without_its_declared_audience_is_denied_before_permission_lookup(): void
    {
        [$gate, $user] = $this->gateWithNoMatchingAudience();

        self::assertFalse($gate->hasTenantWidgetPermission('people.workforce.view', ['ceo'], $user, 7));
    }

    #[Test]
    public function platform_widget_without_a_global_audience_role_is_denied(): void
    {
        [$gate, $user] = $this->gateWithNoMatchingAudience();

        self::assertFalse($gate->hasPlatformWidgetPermission('platform.metrics.view', ['platform_admin'], $user));
    }

    private function gateWithNoMatchingAudience(): array
    {
        $roles = Mockery::mock(BelongsToMany::class);
        $roles->shouldReceive('where')->andReturnSelf();
        $roles->shouldReceive('whereIn')->andReturnSelf();
        $roles->shouldReceive('whereNull')->andReturnSelf();
        $roles->shouldReceive('exists')->andReturn(false);

        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('roles')->andReturn($roles);

        $gate = new AuthorizationServiceDashboardPermissionGate(
            app(AuthorizationService::class),
            app(ExecutiveOverviewAccessPolicy::class),
        );

        return [$gate, $user];
    }
}
