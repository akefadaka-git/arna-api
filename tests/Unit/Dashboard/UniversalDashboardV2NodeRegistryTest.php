<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use InvalidArgumentException;
use MaaleArna\Arna\Core\Dashboard\Contracts\UniversalDashboardV2ContractValidator;
use MaaleArna\Arna\Core\Dashboard\Registry\UniversalDashboardV2NodeRegistry;
use PHPUnit\Framework\TestCase;

final class UniversalDashboardV2NodeRegistryTest extends TestCase
{
    public function test_accepts_the_canonical_global_to_application_parent_chain(): void
    {
        $registry = new UniversalDashboardV2NodeRegistry([
            $this->envelope('global:main', 'global', null),
            $this->envelope('executive:main', 'executive', 'global:main'),
            $this->boardEnvelope(),
            $this->envelope('platform:main', 'platform', 'executive:main'),
            $this->envelope('app:workspace', 'application', 'platform:main', 'workspace'),
        ], new UniversalDashboardV2ContractValidator());

        self::assertCount(5, $registry->all());
        self::assertCount(2, $registry->childrenOf('executive:main'));
        self::assertCount(1, $registry->childrenOf('platform:main'));
        self::assertSame('app:workspace', $registry->childrenOf('platform:main')[0]['node']['node_id']);
    }

    public function test_rejects_a_missing_parent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new UniversalDashboardV2NodeRegistry([
            $this->envelope('global:main', 'global', null),
            $this->envelope('executive:main', 'executive', 'missing:parent'),
        ], new UniversalDashboardV2ContractValidator());
    }

    public function test_rejects_a_parent_type_that_breaks_the_canonical_chain(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new UniversalDashboardV2NodeRegistry([
            $this->envelope('global:main', 'global', null),
            $this->envelope('app:workspace', 'application', 'global:main', 'workspace'),
        ], new UniversalDashboardV2ContractValidator());
    }

    public function test_accepts_an_allowlisted_public_widget_without_private_scope(): void
    {
        $envelope = $this->envelope('app:public-site', 'application', 'platform:main', 'public-site', true);
        $envelope['manifest']['cache_policy']['visibility'] = 'public-cacheable';
        $envelope['manifest']['widgets'] = [[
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
        ]];

        self::assertSame($envelope, (new UniversalDashboardV2ContractValidator())->validate($envelope));
    }

    public function test_rejects_public_projection_with_private_widget_classification(): void
    {
        $envelope = $this->envelope('app:public-site', 'application', 'platform:main', 'public-site', true);
        $envelope['manifest']['widgets'] = [[
            'widget_id' => 'finance.balance',
            'provider_key' => 'finance.balance',
            'schema_version' => '1.0.0',
            'domain_id' => 'D11',
            'permission' => 'finance.report.view',
            'audience_profile_ids' => ['public'],
            'classification' => 'confidential',
            'scope' => ['tenant' => 'trusted-context', 'entity' => 'authorized-set', 'currency' => 'single', 'resource' => 'policy-filtered'],
            'visualization' => 'metric',
            'lineage' => ['source_domain' => 'finance', 'source_key' => 'balance', 'calculation_version' => 'v1'],
            'freshness' => ['observed_at' => null, 'generated_at' => '2026-12-22T00:00:00Z', 'max_age_seconds' => 60],
            'drilldown' => ['route_id' => 'finance.dashboard', 'requires_independent_authorization' => true],
            'enabled' => true,
        ]];

        $this->expectException(InvalidArgumentException::class);
        (new UniversalDashboardV2ContractValidator())->validate($envelope);
    }

    private function boardEnvelope(): array
    {
        $envelope = $this->envelope('audience:board', 'audience_view', 'executive:main');
        $envelope['node']['dashboard_family_id'] = 'DB03';
        return $envelope;
    }

    private function envelope(string $id, string $type, ?string $parent, ?string $appSlug = null, bool $public = false): array
    {
        return [
            'contract_version' => '2.0.0',
            'node' => [
                'node_id' => $id,
                'node_type' => $type,
                'parent_node_id' => $parent,
                'label_key' => 'dashboard.' . str_replace(':', '.', $id),
                'application_id' => $appSlug === null ? null : 'app-' . $appSlug,
                'application_slug' => $appSlug,
                'domain_id' => null,
                'dashboard_family_id' => null,
                'audience_profile_ids' => ['authenticated'],
                'entry_permission' => null,
                'lifecycle_state' => 'draft',
                'sort_order' => 0,
                'feature_flag' => null,
                'metadata_version' => 1,
            ],
            'manifest' => [
                'manifest_id' => 'manifest.' . str_replace(':', '.', $id),
                'manifest_version' => '1.0.0',
                'compatibility' => [
                    'minimum_client_contract' => '2.0.0',
                    'maximum_client_contract' => '2.0.0',
                    'legacy_v1_adapter' => false,
                ],
                'widgets' => [],
                'layout' => ['mode' => 'responsive-grid', 'breakpoints' => ['mobile' => 320, 'desktop' => 1024]],
                'cache_policy' => ['visibility' => 'private-no-store', 'max_age_seconds' => 0, 'vary_by' => ['principal', 'tenant', 'audience', 'schema-version']],
                'lifecycle' => 'draft',
                'published_at' => null,
                'rollback_manifest_version' => null,
            ],
            'projection' => $public ? [
                'projection_id' => 'public.' . str_replace(':', '.', $id),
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
