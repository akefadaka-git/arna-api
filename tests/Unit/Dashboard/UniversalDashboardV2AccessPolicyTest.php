<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardPermissionGate;
use MaaleArna\Arna\Core\Dashboard\Security\UniversalDashboardV2AccessPolicy;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class UniversalDashboardV2AccessPolicyTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    #[Test]
    public function platform_projection_uses_only_the_global_platform_permission_gate(): void
    {
        $user = Mockery::mock(User::class);
        $gate = Mockery::mock(DashboardPermissionGate::class);
        $gate->shouldReceive('hasPlatformWidgetPermission')->once()
            ->with('platform.dashboard.view', ['platform_admin'], $user)->andReturn(true);
        $gate->shouldNotReceive('hasFamilyEntryPermission');
        $gate->shouldNotReceive('hasTenantWidgetPermission');

        $policy = new UniversalDashboardV2AccessPolicy($gate, new TenantContextService());
        self::assertTrue($policy->nodeAuthorized($user, $this->envelope('platform', 'platform')));
    }

    #[Test]
    public function tenant_projection_requires_trusted_context_membership_and_tenant_permission(): void
    {
        $user = $this->userWithMembership(true);
        $gate = Mockery::mock(DashboardPermissionGate::class);
        $gate->shouldReceive('hasFamilyEntryPermission')->once()
            ->with('workspace.dashboard.view', ['manager'], $user, 7)->andReturn(true);
        $gate->shouldNotReceive('hasPlatformWidgetPermission');

        $context = $this->tenantContext(7);
        $policy = new UniversalDashboardV2AccessPolicy($gate, $context);
        self::assertTrue($policy->nodeAuthorized($user, $this->envelope('tenant', 'tenant')));
    }

    #[Test]
    public function tenant_projection_is_denied_without_active_membership(): void
    {
        $user = $this->userWithMembership(false);
        $gate = Mockery::mock(DashboardPermissionGate::class);
        $gate->shouldNotReceive('hasFamilyEntryPermission');
        $gate->shouldNotReceive('hasPlatformWidgetPermission');

        $policy = new UniversalDashboardV2AccessPolicy($gate, $this->tenantContext(7));
        self::assertFalse($policy->nodeAuthorized($user, $this->envelope('tenant', 'tenant')));
    }

    #[Test]
    public function public_projection_never_passes_through_authenticated_authorization(): void
    {
        $user = Mockery::mock(User::class);
        $gate = Mockery::mock(DashboardPermissionGate::class);
        $gate->shouldNotReceive('hasPlatformWidgetPermission');
        $gate->shouldNotReceive('hasFamilyEntryPermission');
        $gate->shouldNotReceive('hasTenantWidgetPermission');

        $policy = new UniversalDashboardV2AccessPolicy($gate, new TenantContextService());
        self::assertFalse($policy->nodeAuthorized($user, $this->envelope('public', 'public')));
    }

    #[Test]
    public function unpublished_or_inactive_nodes_are_denied_before_permission_evaluation(): void
    {
        $user = Mockery::mock(User::class);
        $gate = Mockery::mock(DashboardPermissionGate::class);
        $gate->shouldNotReceive('hasPlatformWidgetPermission');
        $gate->shouldNotReceive('hasFamilyEntryPermission');

        $envelope = $this->envelope('platform', 'platform');
        $envelope['node']['lifecycle_state'] = 'suspended';
        $policy = new UniversalDashboardV2AccessPolicy($gate, new TenantContextService());
        self::assertFalse($policy->nodeAuthorized($user, $envelope));
    }

    #[Test]
    public function tenant_projection_cannot_consume_a_platform_scoped_widget(): void
    {
        $user = $this->userWithMembership(true);
        $gate = Mockery::mock(DashboardPermissionGate::class);
        $gate->shouldReceive('hasFamilyEntryPermission')->once()->andReturn(true);
        $gate->shouldNotReceive('hasPlatformWidgetPermission');
        $gate->shouldNotReceive('hasTenantWidgetPermission');

        $envelope = $this->envelope('tenant', 'tenant');
        $envelope['manifest']['widgets'] = [$this->widget('platform', 'not-applicable', 'not-applicable')];
        $policy = new UniversalDashboardV2AccessPolicy($gate, $this->tenantContext(7));

        self::assertSame([], $policy->visibleWidgets($user, $envelope));
    }

    #[Test]
    public function tenant_projection_fails_closed_for_unresolved_entity_and_resource_scopes(): void
    {
        $user = $this->userWithMembership(true);
        $gate = Mockery::mock(DashboardPermissionGate::class);
        $gate->shouldReceive('hasFamilyEntryPermission')->once()->andReturn(true);
        $gate->shouldNotReceive('hasTenantWidgetPermission');

        $envelope = $this->envelope('tenant', 'tenant');
        $envelope['manifest']['widgets'] = [$this->widget('trusted-context', 'authorized-set', 'policy-filtered')];
        $policy = new UniversalDashboardV2AccessPolicy($gate, $this->tenantContext(7));

        self::assertSame([], $policy->visibleWidgets($user, $envelope));
    }

    #[Test]
    public function application_node_cannot_escalate_to_platform_projection_scope(): void
    {
        $user = Mockery::mock(User::class);
        $gate = Mockery::mock(DashboardPermissionGate::class);
        $gate->shouldNotReceive('hasPlatformWidgetPermission');
        $gate->shouldNotReceive('hasFamilyEntryPermission');

        $envelope = $this->envelope('platform', 'platform');
        $envelope['node']['node_type'] = 'application';
        $policy = new UniversalDashboardV2AccessPolicy($gate, new TenantContextService());

        self::assertFalse($policy->nodeAuthorized($user, $envelope));
    }

    #[Test]
    public function platform_node_cannot_downgrade_to_tenant_projection_scope(): void
    {
        $user = Mockery::mock(User::class);
        $gate = Mockery::mock(DashboardPermissionGate::class);
        $gate->shouldNotReceive('hasPlatformWidgetPermission');
        $gate->shouldNotReceive('hasFamilyEntryPermission');

        $envelope = $this->envelope('tenant', 'tenant');
        $envelope['node']['node_type'] = 'platform';
        $policy = new UniversalDashboardV2AccessPolicy($gate, new TenantContextService());

        self::assertFalse($policy->nodeAuthorized($user, $envelope));
    }

    #[Test]
    public function tenant_projection_never_falls_back_to_platform_permission(): void
    {
        $user = $this->userWithMembership(true);
        $gate = Mockery::mock(DashboardPermissionGate::class);
        $gate->shouldReceive('hasFamilyEntryPermission')->once()->andReturn(false);
        $gate->shouldNotReceive('hasPlatformWidgetPermission');

        $policy = new UniversalDashboardV2AccessPolicy($gate, $this->tenantContext(7));
        self::assertFalse($policy->nodeAuthorized($user, $this->envelope('tenant', 'tenant')));
    }

    private function widget(string $tenantScope, string $entityScope, string $resourceScope): array
    {
        return [
            'widget_id' => 'test.metric',
            'provider_key' => 'test.metric',
            'permission' => 'test.metric.view',
            'audience_profile_ids' => ['manager'],
            'classification' => 'internal',
            'scope' => ['tenant' => $tenantScope, 'entity' => $entityScope, 'resource' => $resourceScope, 'currency' => 'not-applicable'],
            'freshness' => ['max_age_seconds' => 60],
            'lineage' => ['source_domain' => 'test', 'source_key' => 'test.metric', 'calculation_version' => 'v1'],
            'enabled' => true,
        ];
    }

    private function userWithMembership(bool $member): User
    {
        $relation = Mockery::mock(BelongsToMany::class);
        $relation->shouldReceive('where')->with('tenants.id', 7)->andReturnSelf();
        $relation->shouldReceive('exists')->andReturn($member);
        $user = Mockery::mock(User::class);
        $user->shouldReceive('activeTenants')->andReturn($relation);
        return $user;
    }

    private function tenantContext(int $id): TenantContextService
    {
        $context = new TenantContextService();
        $tenant = (new Tenant())->forceFill(['id' => $id]);
        $property = new \ReflectionProperty(TenantContextService::class, 'tenant');
        $property->setAccessible(true);
        $property->setValue($context, $tenant);
        return $context;
    }

    private function envelope(string $scope, string $audience): array
    {
        $isPublic = $scope === 'public';
        return [
            'node' => [
                'node_id' => $scope . ':main',
                'node_type' => $scope === 'platform' ? 'platform' : 'application',
                'lifecycle_state' => 'active',
                'entry_permission' => $isPublic ? null : ($scope === 'platform' ? 'platform.dashboard.view' : 'workspace.dashboard.view'),
                'audience_profile_ids' => [$audience === 'platform' ? 'platform_admin' : ($audience === 'tenant' ? 'manager' : 'public')],
                'parent_node_id' => null,
                'application_id' => null,
                'application_slug' => null,
                'domain_id' => null,
                'dashboard_family_id' => null,
                'sort_order' => 0,
                'label_key' => 'dashboard.test',
                'metadata_version' => 1,
            ],
            'manifest' => [
                'manifest_id' => 'manifest.test',
                'manifest_version' => '1.0.0',
                'lifecycle' => 'published',
                'published_at' => '2026-12-22T00:00:00Z',
                'widgets' => [],
            ],
            'projection' => [
                'projection_id' => $scope . '.test',
                'classification' => $isPublic ? 'public' : 'internal',
                'public_safe' => $isPublic,
                'audience' => $isPublic ? 'public' : 'authenticated',
                'scope' => $isPublic ? 'public-published' : $scope,
                'public_allowlist_id' => $isPublic ? 'public-site-approved' : null,
            ],
        ];
    }
}
