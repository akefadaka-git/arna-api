<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use DateTimeImmutable;
use MaaleArna\Arna\Core\Dashboard\Composition\DashboardCompositionEngine;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetContract;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetExecutionContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetPayload;
use MaaleArna\Arna\Core\Dashboard\Providers\DashboardWidgetProvider;
use MaaleArna\Arna\Core\Dashboard\Providers\WidgetProviderRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DashboardCompositionEngineTest extends TestCase
{
    private function context(array $permissions = []): WidgetExecutionContext
    {
        return new WidgetExecutionContext(41, 7, 'am', $permissions);
    }

    private function provider(
        bool $enabled = true,
        string $schemaVersion = '1.0.0',
        bool $throws = false,
    ): DashboardWidgetProvider {
        return new class($enabled, $schemaVersion, $throws) implements DashboardWidgetProvider {
            public function __construct(
                private readonly bool $active,
                private readonly string $schemaVersion,
                private readonly bool $throws,
            ) {}

            public function contract(): WidgetContract
            {
                return new WidgetContract('finance.cash.position', '1.0.0', 'finance.read', '1.0.0', 'finance.cash.view', 'sensitive', ['finance.entity.view']);
            }

            public function enabled(): bool
            {
                return $this->active;
            }

            public function provide(WidgetExecutionContext $context): WidgetPayload
            {
                if ($this->throws) {
                    throw new RuntimeException('private provider diagnostic must not escape');
                }

                return new WidgetPayload($this->schemaVersion, new DateTimeImmutable('2026-12-02T00:00:00+00:00'), ['total' => 0]);
            }
        };
    }

    #[Test]
    public function it_returns_a_versioned_payload_for_an_authorized_provider(): void
    {
        $engine = new DashboardCompositionEngine(new WidgetProviderRegistry([$this->provider()]));
        $result = $engine->compose(['finance.cash.position'], $this->context(['finance.cash.view', 'finance.entity.view']));

        $this->assertSame('1.0.0', $result['contract_version']);
        $this->assertSame('available', $result['widgets'][0]['status']);
        $this->assertSame('1.0.0', $result['widgets'][0]['schema_version']);
        $this->assertSame(['total' => 0], $result['widgets'][0]['data']);
    }

    #[Test]
    public function it_fails_closed_for_unregistered_or_disabled_providers(): void
    {
        $engine = new DashboardCompositionEngine(new WidgetProviderRegistry([$this->provider(false)]));
        $result = $engine->compose(['finance.cash.position', 'unknown.widget'], $this->context(['finance.cash.view']));

        $this->assertSame('PROVIDER_UNAVAILABLE', $result['widgets'][0]['error']['code']);
        $this->assertSame('PROVIDER_UNAVAILABLE', $result['widgets'][1]['error']['code']);
        $this->assertNull($result['widgets'][0]['data']);
    }

    #[Test]
    public function it_checks_the_widget_permission_before_calling_the_provider(): void
    {
        $engine = new DashboardCompositionEngine(new WidgetProviderRegistry([$this->provider()]));
        $result = $engine->compose(['finance.cash.position'], $this->context());

        $this->assertSame('WIDGET_FORBIDDEN', $result['widgets'][0]['error']['code']);
    }

    #[Test]
    public function it_requires_every_declared_permission_before_provider_execution(): void
    {
        $engine = new DashboardCompositionEngine(new WidgetProviderRegistry([$this->provider()]));
        $result = $engine->compose(['finance.cash.position'], $this->context(['finance.cash.view']));

        $this->assertSame('WIDGET_FORBIDDEN', $result['widgets'][0]['error']['code']);
        $this->assertNull($result['widgets'][0]['data']);
    }

    #[Test]
    public function it_rejects_incompatible_response_schema_versions(): void
    {
        $engine = new DashboardCompositionEngine(new WidgetProviderRegistry([$this->provider(true, '2.0.0')]));
        $result = $engine->compose(['finance.cash.position'], $this->context(['finance.cash.view', 'finance.entity.view']));

        $this->assertSame('CONTRACT_VERSION_MISMATCH', $result['widgets'][0]['error']['code']);
        $this->assertNull($result['widgets'][0]['data']);
    }

    #[Test]
    public function it_sanitizes_provider_failures(): void
    {
        $engine = new DashboardCompositionEngine(new WidgetProviderRegistry([$this->provider(true, '1.0.0', true)]));
        $result = $engine->compose(['finance.cash.position'], $this->context(['finance.cash.view', 'finance.entity.view']));

        $this->assertSame('PROVIDER_FAILED', $result['widgets'][0]['error']['code']);
        $this->assertStringNotContainsString('private provider diagnostic', json_encode($result));
    }

    #[Test]
    public function it_rejects_duplicate_widget_contracts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new WidgetProviderRegistry([$this->provider(), $this->provider()]);
    }

    #[Test]
    public function it_rejects_invalid_tenant_context_and_semantic_versions(): void
    {
        try {
            new WidgetExecutionContext(0, 7, 'am', []);
            $this->fail('Unverified tenant context should be rejected.');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $this->expectException(\InvalidArgumentException::class);
        new WidgetContract('finance.cash.position', 'v1', 'finance.read', '1.0.0', 'finance.cash.view');
    }
}
