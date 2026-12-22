<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use MaaleArna\Arna\Core\Dashboard\Contracts\UniversalDashboardV2ContractValidator;
use MaaleArna\Arna\Core\Dashboard\Registry\UniversalDashboardV2NodeRegistry;
use MaaleArna\Arna\Core\Dashboard\Services\UniversalDashboardV2PublicProjectionService;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

final class UniversalDashboardV2PublicProjectionServiceTest extends TestCase
{
    #[Test]
    public function public_projection_is_hidden_when_server_allowlist_is_empty(): void
    {
        config(['dashboard.v2_public_allowlists' => []]);
        $service = new UniversalDashboardV2PublicProjectionService($this->registry());
        self::assertSame([], $service->discover()['nodes']);
    }

    #[Test]
    public function allowlisted_public_projection_is_a_separate_root_and_never_returns_widget_values(): void
    {
        config(['dashboard.v2_public_allowlists' => ['public-site-approved']]);
        $service = new UniversalDashboardV2PublicProjectionService($this->registry());

        $nodes = $service->discover()['nodes'];
        self::assertCount(1, $nodes);
        self::assertSame('app:public-site', $nodes[0]['node_id']);
        self::assertNull($nodes[0]['parent_node_id']);

        $composition = $service->compose('app:public-site');
        self::assertSame('unavailable', $composition['status']);
        self::assertSame('PUBLIC_PROVIDER_NOT_CONFIGURED', $composition['widgets'][0]['error_code']);
        self::assertArrayNotHasKey('value', $composition['widgets'][0]);
    }

    #[Test]
    public function public_composition_rejects_an_unapproved_allowlist_id(): void
    {
        config(['dashboard.v2_public_allowlists' => ['different-approved-id']]);
        $service = new UniversalDashboardV2PublicProjectionService($this->registry());

        $this->expectException(NotFoundHttpException::class);
        $service->compose('app:public-site');
    }

    private function registry(): UniversalDashboardV2NodeRegistry
    {
        $validator = new UniversalDashboardV2ContractValidator();
        return new UniversalDashboardV2NodeRegistry([
            $this->envelope('global:main', 'global', null),
            $this->envelope('executive:main', 'executive', 'global:main'),
            $this->envelope('platform:main', 'platform', 'executive:main'),
            $this->envelope('app:public-site', 'application', 'platform:main', true),
        ], $validator);
    }

    private function envelope(string $id, string $type, ?string $parent, bool $public = false): array
    {
        $app = $type === 'application';
        $widget = $public ? [[
            'widget_id' => 'public.published-news',
            'provider_key' => 'public.content.published-news',
            'schema_version' => '1.0.0',
            'domain_id' => null,
            'permission' => null,
            'audience_profile_ids' => ['public'],
            'classification' => 'public',
            'scope' => ['tenant' => 'public', 'entity' => 'not-applicable', 'currency' => 'not-applicable', 'resource' => 'not-applicable'],
            'visualization' => 'table',
            'lineage' => ['source_domain' => 'public-content', 'source_key' => 'published-news', 'calculation_version' => 'v1'],
            'freshness' => ['observed_at' => null, 'generated_at' => '2026-12-22T00:00:00Z', 'max_age_seconds' => 300],
            'drilldown' => ['route_id' => null, 'requires_independent_authorization' => true],
            'enabled' => true,
        ]] : [];

        return [
            'contract_version' => '2.0.0',
            'node' => [
                'node_id' => $id,
                'node_type' => $type,
                'label_key' => 'dashboard.' . str_replace(':', '.', $id),
                'lifecycle_state' => 'active',
                'audience_profile_ids' => [$public ? 'public' : 'authenticated'],
                'entry_permission' => $public ? null : 'dashboard.test.view',
                'parent_node_id' => $parent,
                'application_id' => $app ? 'app-public-site' : null,
                'application_slug' => $app ? 'public-site' : null,
                'domain_id' => null,
                'dashboard_family_id' => null,
                'sort_order' => 0,
                'feature_flag' => null,
                'metadata_version' => 1,
            ],
            'manifest' => [
                'manifest_id' => 'manifest.' . str_replace(':', '.', $id),
                'manifest_version' => '1.0.0',
                'compatibility' => ['minimum_client_contract' => '2.0.0', 'maximum_client_contract' => '2.0.0', 'legacy_v1_adapter' => false],
                'widgets' => $widget,
                'layout' => ['mode' => 'responsive-grid', 'breakpoints' => ['mobile' => 320, 'desktop' => 1024]],
                'cache_policy' => ['visibility' => $public ? 'public-cacheable' : 'private-no-store', 'max_age_seconds' => 60, 'vary_by' => ['schema-version']],
                'lifecycle' => 'published',
                'published_at' => '2026-12-22T00:00:00Z',
                'rollback_manifest_version' => null,
            ],
            'projection' => $public ? [
                'projection_id' => 'public.public-site',
                'classification' => 'public',
                'public_safe' => true,
                'audience' => 'public',
                'scope' => 'public-published',
                'public_allowlist_id' => 'public-site-approved',
            ] : [
                'projection_id' => 'private.' . str_replace(':', '.', $id),
                'classification' => 'internal',
                'public_safe' => false,
                'audience' => 'authenticated',
                'scope' => 'global-authorized',
                'public_allowlist_id' => null,
            ],
        ];
    }
}
