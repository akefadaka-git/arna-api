<?php

declare(strict_types=1);

namespace Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardCompositionRequest;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardCompositionWidgetResult;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardDiscoveryResult;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardEffectiveContext;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardFreshness;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardFreshnessPolicy;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardLayoutConstraints;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardLineage;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardLineagePolicy;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardNodeIdentity;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardNodeManifest;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardNodeSummary;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardResponseEnvelope;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardSafeError;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardWidgetManifest;
use PHPUnit\Framework\TestCase;

final class DashboardV2ManifestTest extends TestCase
{
    public function test_node_manifest_accepts_empty_widget_list(): void
    {
        $manifest = new DashboardNodeManifest(new DashboardNodeIdentity('app:finance', 'application', 'platform:main'), 'dashboard.finance', 'finance', ['admin'], 'finance.dashboard.view', 'active', '1.0.0', 'allowed');
        self::assertSame([], $manifest->widgets);
    }

    public function test_node_manifest_rejects_duplicate_widget_ids(): void
    {
        $widget = $this->widget();
        $this->expectException(InvalidArgumentException::class);
        new DashboardNodeManifest(new DashboardNodeIdentity('app:finance', 'application', 'platform:main'), 'dashboard.finance', 'finance', ['admin'], 'finance.dashboard.view', 'active', '1.0.0', 'allowed', [$widget, $widget]);
    }

    public function test_widget_manifest_rejects_unknown_visualization_and_scope(): void
    {
        try {
            $this->widget('arbitrary_component');
            self::fail('Unknown visualization was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('visualization', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->widget('metric', ['wildcard']);
    }

    public function test_composition_result_uses_closed_v2_statuses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DashboardCompositionWidgetResult('finance.summary', 'finance.read-model', '1.0.0', 'available', new DateTimeImmutable, null, null, null, ['correlation_id' => 'opaque-correlation-123']);
    }

    public function test_forbidden_composition_cannot_disclose_data_or_lineage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DashboardCompositionWidgetResult('finance.summary', 'finance.read-model', '1.0.0', 'forbidden', new DateTimeImmutable, [], null, null, ['correlation_id' => 'opaque-correlation-123']);
    }

    public function test_response_envelope_pins_schema_2_and_uses_typed_context(): void
    {
        $envelope = new DashboardResponseEnvelope('req-12345678', new DateTimeImmutable('2026-12-30T12:00:00+03:00'), new DashboardEffectiveContext('admin', 'platform', nodeId: 'app:finance'), ['nodes' => []]);
        self::assertSame('2.0.0', $envelope->toArray()['schema_version']);
        self::assertSame('req-12345678', $envelope->toArray()['request_id']);
        self::assertSame('app:finance', $envelope->toArray()['context']['node_id']);
    }

    public function test_effective_context_fails_closed_when_required_tenant_scope_is_unresolved(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DashboardEffectiveContext('admin', 'tenant', scope: ['application', 'tenant']);
    }

    public function test_discovery_result_contains_typed_node_summaries(): void
    {
        $summary = new DashboardNodeSummary(new DashboardNodeIdentity('app:finance', 'application', 'platform:main'), 'dashboard.application.finance', 'Finance', 'active', false);
        $result = new DashboardDiscoveryResult([$summary], 'registry-42');
        self::assertSame('app:finance', $result->toArray()['nodes'][0]['node_id']);
    }

    public function test_composition_request_rejects_client_supplied_authority_selectors(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DashboardCompositionRequest(['finance.summary'], ['tenant_id' => 'tenant-123'], 'context-2');
    }

    public function test_safe_error_rejects_unregistered_error_codes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DashboardSafeError('RAW_EXCEPTION_MESSAGE', 'opaque-correlation-123');
    }

    public function test_lineage_and_freshness_are_typed_evidence(): void
    {
        $lineage = new DashboardLineage('finance.read-model', '1.0.0', observedAt: new DateTimeImmutable);
        $freshness = new DashboardFreshness(300, false, new DateTimeImmutable, 60);
        self::assertSame('finance.read-model', $lineage->toArray()['source']);
        self::assertFalse($freshness->toArray()['is_stale']);
    }

    private function widget(string $visualization = 'metric', array $scopeRequirements = ['application']): DashboardWidgetManifest
    {
        return new DashboardWidgetManifest(
            'finance.summary', 'summary', 'finance.summary', 'finance.read-model', '1.0.0', 'finance.summary.view',
            ['admin'], 'internal', $scopeRequirements, $visualization,
            new DashboardLineagePolicy('finance.read-model', '1.0.0'),
            new DashboardFreshnessPolicy(300, 60, 'observed_at'),
            new DashboardLayoutConstraints(1, 4, 1, 4),
            'finance.empty', 'finance.error'
        );
    }
}
