<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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
        self::assertSame(['sanctumBearer' => []], $openapi['security']);
        self::assertArrayHasKey('404', $openapi['paths']['/dashboard/v1/families/{familyId}/composition']['get']['responses']);
    }
}
