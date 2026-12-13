<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use DateTimeImmutable;
use InvalidArgumentException;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderResult;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderStatus;

final class DashboardRuntimeContractSchemaTest extends TestCase
{
    private function contract(string $file): array
    {
        $path = dirname(__DIR__, 3).'/arna_core/src/Dashboard/Contracts/'.$file;
        self::assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    #[Test]
    public function manifest_schema_requires_a_distinct_family_entry_permission_version(): void
    {
        $manifest = $this->contract('dashboard-family-manifest-v1.schema.json');

        self::assertSame('1.1.0', $manifest['properties']['schema_version']['const']);
        self::assertContains('entry_permission', $manifest['required']);
        self::assertFalse($manifest['additionalProperties']);
    }

    #[Test]
    public function publishes_versioned_discovery_and_composition_schemas(): void
    {
        $discovery = $this->contract('dashboard-family-discovery-v1.schema.json');
        $composition = $this->contract('dashboard-family-composition-v1.schema.json');

        self::assertSame('1.0.0', $discovery['properties']['contract_version']['const']);
        self::assertSame(
            ['contract_version', 'generated_at', 'families'],
            $discovery['required']
        );
        self::assertSame('1.0.0', $composition['properties']['contract_version']['const']);
        self::assertSame(
            ['contract_version', 'family_id', 'generated_at', 'status', 'widgets'],
            $composition['required']
        );
        self::assertSame(['complete', 'partial', 'unavailable'], $composition['properties']['status']['enum']);
    }

    #[Test]
    public function composition_schema_fails_closed_on_unknown_widget_fields_and_states(): void
    {
        $composition = $this->contract('dashboard-family-composition-v1.schema.json');
        $widget = $composition['$defs']['widget'];

        self::assertFalse($widget['additionalProperties']);
        self::assertSame(
            ['available', 'empty', 'not_applicable', 'stale', 'unavailable', 'error'],
            $widget['properties']['status']['enum']
        );
        self::assertSame(
            ['PROVIDER_NOT_CONFIGURED', 'PROVIDER_TIMEOUT', 'PROVIDER_FAILED'],
            $widget['properties']['error_code']['enum']
        );
        self::assertContains('freshness', $widget['required']);
        self::assertContains('lineage', $widget['required']);
    }

    #[Test]
    public function openapi_freezes_authenticated_read_only_discovery_and_composition_routes(): void
    {
        $openapi = $this->contract('dashboard-family-runtime-v1.openapi.json');

        self::assertSame('3.1.0', $openapi['openapi']);
        self::assertSame('1.0.0', $openapi['info']['version']);
        self::assertArrayHasKey('/dashboard/v1/families', $openapi['paths']);
        self::assertArrayHasKey('/dashboard/v1/families/{familyId}/composition', $openapi['paths']);
        self::assertArrayHasKey('sanctumBearer', $openapi['components']['securitySchemes']);
        self::assertSame([['sanctumBearer' => []]], $openapi['security']);
        self::assertArrayHasKey('404', $openapi['paths']['/dashboard/v1/families/{familyId}/composition']['get']['responses']);
    }

    #[Test]
    public function provider_context_rejects_untrusted_or_inconsistent_scope_values(): void
    {
        $asOf = new DateTimeImmutable('2026-12-13T00:00:00+00:00');

        try {
            new DashboardWidgetProviderContext(null, 12, 'ETB', $asOf);
            self::fail('Entity/currency scope without a tenant must be rejected.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            new DashboardWidgetProviderContext(1, null, 'etb', $asOf);
            self::fail('Currency codes must be uppercase ISO codes.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $context = new DashboardWidgetProviderContext(1, 12, 'ETB', $asOf);
        self::assertSame(1, $context->tenantId);
        self::assertSame(12, $context->legalEntityId);
    }

    #[Test]
    public function provider_results_enforce_typed_available_empty_and_not_applicable_states(): void
    {
        $observedAt = new DateTimeImmutable('2026-12-13T00:00:00+00:00');
        $available = DashboardWidgetProviderResult::available(['total' => 0], $observedAt);
        self::assertSame('available', $available->status->value);
        self::assertSame(['total' => 0], $available->value);

        $empty = DashboardWidgetProviderResult::empty($observedAt);
        self::assertSame('empty', $empty->status->value);
        self::assertNull($empty->value);

        $notApplicable = DashboardWidgetProviderResult::notApplicable();
        self::assertSame('not_applicable', $notApplicable->status->value);
    }

    #[Test]
    public function provider_available_results_require_an_observation_timestamp(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DashboardWidgetProviderResult(
            DashboardWidgetProviderStatus::Available,
            ['total' => 1],
            null,
        );
    }

}
