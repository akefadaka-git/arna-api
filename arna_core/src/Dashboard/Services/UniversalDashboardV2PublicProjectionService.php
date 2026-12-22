<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Services;

use DateTimeImmutable;
use MaaleArna\Arna\Core\Dashboard\Registry\UniversalDashboardV2NodeRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class UniversalDashboardV2PublicProjectionService
{
    public function __construct(private readonly UniversalDashboardV2NodeRegistry $nodes) {}

    public function discover(): array
    {
        $visible = [];
        foreach ($this->nodes->all() as $envelope) {
            if ($this->isPublishedPublic($envelope)) {
                $visible[] = [
                    'node_id' => $envelope['node']['node_id'],
                    'node_type' => $envelope['node']['node_type'],
                    // Public projection is a separate root; do not expose private platform ancestry.
                    'parent_node_id' => null,
                    'label_key' => $envelope['node']['label_key'],
                    'lifecycle_state' => 'active',
                    'application_id' => $envelope['node']['application_id'],
                    'application_slug' => $envelope['node']['application_slug'],
                    'domain_id' => $envelope['node']['domain_id'],
                    'dashboard_family_id' => $envelope['node']['dashboard_family_id'],
                    'audience_profile_ids' => $envelope['node']['audience_profile_ids'],
                    'entry_permission' => null,
                    'sort_order' => $envelope['node']['sort_order'],
                    'feature_flag' => $envelope['node']['feature_flag'],
                    'metadata_version' => $envelope['node']['metadata_version'],
                    'projection_id' => $envelope['projection']['projection_id'],
                    'projection_scope' => 'public-published',
                ];
            }
        }
        return ['contract_version' => '2.0.0', 'generated_at' => (new DateTimeImmutable())->format(DATE_ATOM), 'nodes' => $visible];
    }

    public function compose(string $nodeId): array
    {
        $envelope = $this->nodes->find($nodeId);
        if ($envelope === null || !$this->isPublishedPublic($envelope)) throw new NotFoundHttpException();

        // No public-safe provider registry exists yet. Expose no widget values
        // until each provider is explicitly registered for public publication.
        $widgets = [];
        foreach ($envelope['manifest']['widgets'] as $widget) {
            $widgets[] = [
                'widget_id' => $widget['widget_id'],
                'status' => 'unavailable',
                'observed_at' => null,
                'generated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
                'freshness' => [
                    'max_age_seconds' => $widget['freshness']['max_age_seconds'],
                    'observed_at' => null,
                    'generated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
                    'is_stale' => false,
                ],
                'lineage' => $widget['lineage'],
                'error_code' => 'PUBLIC_PROVIDER_NOT_CONFIGURED',
            ];
        }

        return [
            'contract_version' => '2.0.0',
            'node_id' => $nodeId,
            'manifest_id' => $envelope['manifest']['manifest_id'],
            'manifest_version' => $envelope['manifest']['manifest_version'],
            'generated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'status' => 'unavailable',
            'widgets' => $widgets,
        ];
    }

    private function isPublishedPublic(array $envelope): bool
    {
        $node = $envelope['node'];
        $manifest = $envelope['manifest'];
        $projection = $envelope['projection'];
        if (($node['lifecycle_state'] ?? null) !== 'active' ||
            ($manifest['lifecycle'] ?? null) !== 'published' ||
            ($projection['audience'] ?? null) !== 'public' ||
            ($projection['scope'] ?? null) !== 'public-published' ||
            ($projection['classification'] ?? null) !== 'public' ||
            ($projection['public_safe'] ?? null) !== true) return false;

        $allowlist = $projection['public_allowlist_id'] ?? null;
        $configured = (array) config('dashboard.v2_public_allowlists', []);
        if (!is_string($allowlist) || $allowlist === '' || !in_array($allowlist, $configured, true)) return false;

        $publishedAt = $manifest['published_at'] ?? null;
        if (!is_string($publishedAt) || $publishedAt === '') return false;
        try {
            if (new DateTimeImmutable($publishedAt) > new DateTimeImmutable()) return false;
        } catch (\Throwable) {
            return false;
        }

        foreach ($manifest['widgets'] as $widget) {
            if (($widget['classification'] ?? null) !== 'public' ||
                ($widget['permission'] ?? null) !== null ||
                ($widget['audience_profile_ids'] ?? null) !== ['public'] ||
                ($widget['scope']['tenant'] ?? null) !== 'public' ||
                ($widget['scope']['entity'] ?? null) !== 'not-applicable' ||
                ($widget['scope']['resource'] ?? null) !== 'not-applicable' ||
                ($widget['scope']['currency'] ?? 'not-applicable') !== 'not-applicable') return false;
        }
        return true;
    }
}
