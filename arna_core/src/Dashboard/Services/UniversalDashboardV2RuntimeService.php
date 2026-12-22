<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Services;

use DateTimeImmutable;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailure;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderStatus;
use MaaleArna\Arna\Core\Dashboard\Registry\DashboardWidgetProviderRegistry;
use MaaleArna\Arna\Core\Dashboard\Registry\UniversalDashboardV2NodeRegistry;
use MaaleArna\Arna\Core\Dashboard\Security\UniversalDashboardV2AccessPolicy;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

final class UniversalDashboardV2RuntimeService
{
    public function __construct(
        private readonly UniversalDashboardV2NodeRegistry $nodes,
        private readonly UniversalDashboardV2AccessPolicy $access,
        private readonly DashboardWidgetProviderRegistry $providers,
        private readonly DashboardWidgetProviderExecutor $executor,
        private readonly int $perProviderBudgetMs = 1200,
        private readonly int $totalBudgetMs = 2000,
    ) {}

    public function discover(User $user): array
    {
        $visible = array_values(array_filter(
            $this->access->visibleNodes($user, $this->nodes),
            fn (array $envelope): bool => $this->isActiveAndPublished($envelope) && $this->hasActiveAncestors($envelope),
        ));
        return [
            'contract_version' => '2.0.0',
            'generated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'nodes' => array_map(fn (array $envelope): array => [
                'node_id' => $envelope['node']['node_id'],
                'node_type' => $envelope['node']['node_type'],
                'parent_node_id' => $envelope['node']['parent_node_id'],
                'label_key' => $envelope['node']['label_key'],
                'lifecycle_state' => $envelope['node']['lifecycle_state'],
                'application_id' => $envelope['node']['application_id'],
                'application_slug' => $envelope['node']['application_slug'],
                'domain_id' => $envelope['node']['domain_id'],
                'dashboard_family_id' => $envelope['node']['dashboard_family_id'],
                'audience_profile_ids' => $envelope['node']['audience_profile_ids'],
                'entry_permission' => $envelope['node']['entry_permission'],
                'sort_order' => $envelope['node']['sort_order'],
                'feature_flag' => $envelope['node']['feature_flag'],
                'metadata_version' => $envelope['node']['metadata_version'],
                'projection_id' => $envelope['projection']['projection_id'],
                'projection_scope' => $envelope['projection']['scope'],
                'container_only' => !$this->access->nodeAuthorized($user, $envelope),
            ], $visible),
        ];
    }

    public function compose(User $user, string $nodeId): array
    {
        $envelope = $this->nodes->find($nodeId);
        if ($envelope === null || !$this->hasActiveAncestors($envelope) || !$this->access->nodeAuthorized($user, $envelope)) {
            throw new NotFoundHttpException();
        }

        $visible = $this->access->visibleWidgets($user, $envelope);
        $asOf = new DateTimeImmutable();
        $deadline = hrtime(true) + ($this->totalBudgetMs * 1_000_000);
        $widgets = [];

        foreach ($visible as $entry) {
            $definition = $entry['definition'];
            $id = $definition['widget_id'];
            $maxAge = (int) $definition['freshness']['max_age_seconds'];
            $lineage = $definition['lineage'];
            $provider = $this->providers->get($definition['provider_key']);
            if ($provider === null) {
                $widgets[] = $this->errorWidget($id, $maxAge, $lineage, 'PROVIDER_NOT_CONFIGURED');
                continue;
            }

            try {
                $remaining = (int) floor(($deadline - hrtime(true)) / 1_000_000);
                $budget = min($this->perProviderBudgetMs, $remaining);
                if ($budget < 1) throw new DashboardWidgetProviderFailure(\MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailureCode::Timeout);
                $context = new \MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderContext(
                    $entry['tenant_id'], null, null, $asOf
                );
                $result = $this->executor->execute($provider, $context, $budget);
                $observed = $result->observedAt;
                $stale = $result->status === DashboardWidgetProviderStatus::Available
                    && $observed !== null
                    && ($asOf->getTimestamp() - $observed->getTimestamp()) > $maxAge;
                $status = match ($result->status) {
                    DashboardWidgetProviderStatus::Available => $stale ? 'stale' : 'available',
                    DashboardWidgetProviderStatus::Empty => 'empty',
                    DashboardWidgetProviderStatus::NotApplicable => 'not_applicable',
                };
                $widget = [
                    'widget_id' => $id,
                    'status' => $status,
                    'observed_at' => $observed?->format(DATE_ATOM),
                    'generated_at' => $asOf->format(DATE_ATOM),
                    'freshness' => [
                        'max_age_seconds' => $maxAge,
                        'observed_at' => $observed?->format(DATE_ATOM),
                        'generated_at' => $asOf->format(DATE_ATOM),
                        'is_stale' => $stale,
                    ],
                    'lineage' => $lineage,
                ];
                if ($result->status === DashboardWidgetProviderStatus::Available) $widget['value'] = $result->value;
                $widgets[] = $widget;
            } catch (Throwable) {
                $widgets[] = $this->errorWidget($id, $maxAge, $lineage, 'PROVIDER_UNAVAILABLE');
            }
        }

        return [
            'contract_version' => '2.0.0',
            'node_id' => $nodeId,
            'manifest_id' => $envelope['manifest']['manifest_id'],
            'manifest_version' => $envelope['manifest']['manifest_version'],
            'generated_at' => $asOf->format(DATE_ATOM),
            'status' => $widgets === [] ? 'unavailable' : (count(array_filter($widgets, static fn (array $w): bool => in_array($w['status'], ['available', 'empty', 'not_applicable'], true))) === count($widgets) ? 'complete' : 'partial'),
            'widgets' => $widgets,
        ];
    }

    private function isActiveAndPublished(array $envelope): bool
    {
        if (($envelope['node']['lifecycle_state'] ?? null) !== 'active' ||
            ($envelope['manifest']['lifecycle'] ?? null) !== 'published') return false;
        $publishedAt = $envelope['manifest']['published_at'] ?? null;
        if (!is_string($publishedAt) || $publishedAt === '') return false;
        try {
            return new DateTimeImmutable($publishedAt) <= new DateTimeImmutable();
        } catch (Throwable) {
            return false;
        }
    }

    private function hasActiveAncestors(array $envelope): bool
    {
        $parentId = $envelope['node']['parent_node_id'] ?? null;
        while ($parentId !== null) {
            $parent = $this->nodes->find($parentId);
            if ($parent === null || !$this->isActiveAndPublished($parent)) return false;
            $parentId = $parent['node']['parent_node_id'] ?? null;
        }
        return true;
    }

    private function errorWidget(string $id, int $maxAge, array $lineage, string $code): array
    {
        return [
            'widget_id' => $id,
            'status' => 'unavailable',
            'observed_at' => null,
            'generated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'freshness' => ['max_age_seconds' => $maxAge, 'observed_at' => null, 'generated_at' => (new DateTimeImmutable())->format(DATE_ATOM), 'is_stale' => false],
            'lineage' => $lineage,
            'error_code' => $code,
        ];
    }
}
