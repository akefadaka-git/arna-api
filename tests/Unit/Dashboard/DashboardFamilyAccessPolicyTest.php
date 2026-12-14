<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardPermissionGate;
use MaaleArna\Arna\Core\Dashboard\Security\DashboardFamilyAccessPolicy;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Mockery;
use ReflectionProperty;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DashboardFamilyAccessPolicyTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    #[Test]
    public function family_entry_permission_is_required_before_widget_permission(): void
    {
        [$policy, $user, $gate] = $this->policy();
        $gate->shouldReceive('hasFamilyEntryPermission')
            ->once()->with('dashboard.executive.view', ['ceo'], $user, 7)->andReturn(false);
        $gate->shouldNotReceive('hasPlatformWidgetPermission');

        self::assertSame([], $policy->visibleWidgets($user, $this->manifest()));
    }

    #[Test]
    public function widget_domain_permission_is_a_separate_required_gate(): void
    {
        [$policy, $user, $gate] = $this->policy();
        $gate->shouldReceive('hasFamilyEntryPermission')
            ->once()->with('dashboard.executive.view', ['ceo'], $user, 7)->andReturn(true);
        $gate->shouldReceive('hasTenantWidgetPermission')
            ->once()->with('people.workforce.view', ['ceo'], $user, 7)->andReturn(false);

        self::assertSame([], $policy->visibleWidgets($user, $this->manifest()));
    }

    #[Test]
    public function widget_is_visible_only_when_both_gates_and_membership_pass(): void
    {
        [$policy, $user, $gate] = $this->policy();
        $gate->shouldReceive('hasFamilyEntryPermission')
            ->once()->with('dashboard.executive.view', ['ceo'], $user, 7)->andReturn(true);
        $gate->shouldReceive('hasTenantWidgetPermission')
            ->once()->with('people.workforce.view', ['ceo'], $user, 7)->andReturn(true);

        $visible = $policy->visibleWidgets($user, $this->manifest());
        self::assertCount(1, $visible);
        self::assertSame('people.workforce.active', $visible[0]['definition']['id']);
        self::assertSame(7, $visible[0]['tenant_id']);
    }

    #[Test]
    public function platform_widget_uses_global_permission_check_not_active_tenant_fallback(): void
    {
        [$policy, $user, $gate] = $this->policy();
        $gate->shouldReceive('hasFamilyEntryPermission')
            ->once()->with('dashboard.executive.view', ['ceo'], $user, 7)->andReturn(true);
        $gate->shouldReceive('hasPlatformWidgetPermission')
            ->once()->with('platform.metrics.view', ['ceo'], $user)->andReturn(false);
        $gate->shouldNotReceive('hasTenantWidgetPermission')->with('platform.metrics.view', Mockery::any(), Mockery::any(), Mockery::any());

        $manifest = $this->manifest();
        $manifest['widgets'][0]['scope']['tenant'] = 'platform';
        $manifest['widgets'][0]['permission'] = 'platform.metrics.view';

        self::assertSame([], $policy->visibleWidgets($user, $manifest));
    }

    #[Test]
    public function inactive_membership_denies_before_either_permission_gate(): void
    {
        [$policy, $user, $gate] = $this->policy(7, false);
        $gate->shouldNotReceive('hasFamilyEntryPermission');
        $gate->shouldNotReceive('hasTenantWidgetPermission');

        self::assertSame([], $policy->visibleWidgets($user, $this->manifest()));
    }

    #[Test]
    public function permission_revocation_is_rechecked_on_the_next_request(): void
    {
        [$policy, $user, $gate] = $this->policy();
        $gate->shouldReceive('hasFamilyEntryPermission')
            ->twice()->with('dashboard.executive.view', ['ceo'], $user, 7)->andReturn(true, true);
        $gate->shouldReceive('hasTenantWidgetPermission')
            ->twice()->with('people.workforce.view', ['ceo'], $user, 7)->andReturn(true, false);

        self::assertCount(1, $policy->visibleWidgets($user, $this->manifest()));
        self::assertSame([], $policy->visibleWidgets($user, $this->manifest()));
    }

    #[Test]
    public function tenant_switch_rechecks_both_permissions_against_the_new_trusted_tenant(): void
    {
        [$policy, $user, $gate, $context] = $this->policy(8);
        $gate->shouldReceive('hasFamilyEntryPermission')
            ->once()->with('dashboard.executive.view', ['ceo'], $user, 8)->andReturn(true);
        $gate->shouldReceive('hasTenantWidgetPermission')
            ->once()->with('people.workforce.view', ['ceo'], $user, 8)->andReturn(true);

        $visible = $policy->visibleWidgets($user, $this->manifest());
        self::assertSame(8, $visible[0]['tenant_id']);
    }

    private function policy(int $tenantId = 7, bool $membershipActive = true): array
    {
        $context = new TenantContextService();
        $tenant = new Tenant();
        $tenant->setAttribute('id', $tenantId);
        $property = new ReflectionProperty(TenantContextService::class, 'tenant');
        $property->setAccessible(true);
        $property->setValue($context, $tenant);

        $membership = Mockery::mock(BelongsToMany::class);
        $membership->shouldReceive('where')->with('tenants.id', $tenantId)->andReturnSelf();
        $membership->shouldReceive('exists')->andReturn($membershipActive);

        $roles = Mockery::mock(BelongsToMany::class);
        $roles->shouldReceive('where')->andReturnSelf();
        $roles->shouldReceive('whereIn')->andReturnSelf();
        $roles->shouldReceive('whereNull')->andReturnSelf();
        $roles->shouldReceive('exists')->andReturn(true);

        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('activeTenants')->andReturn($membership);
        $user->shouldReceive('roles')->andReturn($roles);

        $gate = Mockery::mock(DashboardPermissionGate::class);
        return [new DashboardFamilyAccessPolicy($gate, $context), $user, $gate, $context];
    }

    private function manifest(): array
    {
        return [
            'schema_version' => '1.1.0',
            'family_id' => 'db02.executive',
            'entry_permission' => 'dashboard.executive.view',
            'audiences' => ['ceo'],
            'widgets' => [[
                'id' => 'people.workforce.active',
                'provider' => 'people.workforce.active',
                'permission' => 'people.workforce.view',
                'audiences' => ['ceo'],
                'scope' => ['tenant' => 'required', 'legal_entity' => 'not_applicable', 'currency' => 'not_applicable'],
                'freshness' => ['max_age_seconds' => 300],
                'cache' => ['mode' => 'private_no_store'],
                'empty_state' => 'unavailable',
                'lineage' => ['domain' => 'people', 'source_key' => 'workforce.active_employee_count', 'calculation_version' => 'v1'],
            ]],
        ];
    }
}
