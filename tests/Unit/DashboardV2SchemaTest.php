<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class DashboardV2SchemaTest extends TestCase
{
    public function test_v2_json_schemas_and_openapi_are_valid_json_documents(): void
    {
        foreach ([
            'node-manifest.schema.json', 'node-summary.schema.json', 'discovery.schema.json', 'node-detail.schema.json',
            'widget-manifest.schema.json', 'lineage-policy.schema.json', 'freshness-policy.schema.json', 'layout-constraints.schema.json',
            'composition-request.schema.json', 'composition-result.schema.json', 'lineage.schema.json', 'freshness.schema.json',
            'effective-context.schema.json', 'response-envelope.schema.json', 'safe-error.schema.json', 'public-projection.schema.json', 'openapi.yaml',
        ] as $file) {
            $path = dirname(__DIR__, 2).'/arna_core/src/Dashboard/V2/Schemas/'.$file;
            self::assertFileExists($path);
            self::assertIsArray(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR));
        }

        $openapi = $this->schema('openapi.yaml');
        self::assertSame('3.1.0', $openapi['openapi']);
        self::assertSame('2.0.0', $openapi['info']['version']);
        self::assertArrayHasKey('/api/dashboard/v2/nodes/{nodeId}/compose', $openapi['paths']);
    }

    public function test_node_schema_is_closed_and_keeps_catalogue_metadata_separate_from_domain_id(): void
    {
        $schema = $this->schema('node-manifest.schema.json');
        self::assertFalse($schema['additionalProperties']);
        self::assertContains('domain_catalogue_id', array_keys($schema['properties']));
        self::assertContains('domain_catalogue_version', array_keys($schema['properties']));
        self::assertContains('owner_domain_key', array_keys($schema['properties']));
        self::assertSame('^domain:[a-z0-9][a-z0-9._-]*$', $schema['allOf'][0]['then']['properties']['node_id']['pattern']);
        self::assertSame(['domain_catalogue_id'], $schema['allOf'][1]['then']['not']['anyOf'][0]['required']);
    }

    public function test_widget_and_composition_enums_are_closed(): void
    {
        $widget = $this->schema('widget-manifest.schema.json');
        $result = $this->schema('composition-result.schema.json');
        self::assertFalse($widget['additionalProperties']);
        self::assertContains('lineage_policy', $widget['required']);
        self::assertContains('freshness_policy', $widget['required']);
        self::assertContains('layout_constraints', $widget['required']);
        self::assertSame('private_no_store', $widget['properties']['cache_policy']['const']);
        self::assertSame(['ok', 'empty', 'partial', 'stale', 'unavailable', 'timeout', 'error', 'forbidden'], $result['properties']['status']['enum']);
    }

    public function test_composition_request_schema_has_a_closed_authority_filter_boundary(): void
    {
        $request = $this->schema('composition-request.schema.json');
        self::assertFalse($request['additionalProperties']);
        self::assertArrayHasKey('not', $request['properties']['filters']);
    }

    private function schema(string $file): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/arna_core/src/Dashboard/V2/Schemas/'.$file), true, 512, JSON_THROW_ON_ERROR);
    }
}
