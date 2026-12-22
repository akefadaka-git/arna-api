<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

use InvalidArgumentException;

/**
 * Structural and semantic validator for the v2 node/manifest envelope.
 * This validates metadata only; it never grants permissions or runs providers.
 */
final class UniversalDashboardV2ContractValidator
{
    public const CONTRACT_VERSION = '2.0.0';

    public function validate(array $envelope): array
    {
        $this->keys($envelope, ['contract_version', 'node', 'manifest', 'projection'], 'envelope');
        if (($envelope['contract_version'] ?? null) !== self::CONTRACT_VERSION) {
            $this->fail('contract_version', 'unsupported major contract version');
        }

        $node = $envelope['node'] ?? null;
        if (!is_array($node)) $this->fail('node', 'must be an object');
        $this->keys($node, ['node_id', 'node_type', 'label_key', 'lifecycle_state', 'audience_profile_ids', 'entry_permission', 'parent_node_id', 'application_id', 'application_slug', 'domain_id', 'dashboard_family_id', 'sort_order', 'feature_flag', 'metadata_version'], 'node');
        $types = ['global', 'executive', 'platform', 'application', 'domain', 'department', 'functional', 'audience_view'];
        $this->enum($node['node_type'] ?? null, $types, 'node.node_type');
        $this->string($node['node_id'] ?? null, 'node.node_id');
        $this->string($node['label_key'] ?? null, 'node.label_key');
        $this->enum($node['lifecycle_state'] ?? null, ['draft', 'active', 'suspended', 'retired'], 'node.lifecycle_state');
        $this->listOfStrings($node['audience_profile_ids'] ?? null, 'node.audience_profile_ids');
        $this->nullableString($node['parent_node_id'] ?? null, 'node.parent_node_id');
        $this->nullableString($node['application_id'] ?? null, 'node.application_id');
        $this->nullableString($node['application_slug'] ?? null, 'node.application_slug');
        $this->nullableString($node['domain_id'] ?? null, 'node.domain_id');
        $this->nullableString($node['dashboard_family_id'] ?? null, 'node.dashboard_family_id');
        $this->nullableString($node['entry_permission'] ?? null, 'node.entry_permission');
        if (!is_int($node['metadata_version'] ?? null) || $node['metadata_version'] < 1) $this->fail('node.metadata_version', 'must be a positive integer');
        if (!is_int($node['sort_order'] ?? null) || $node['sort_order'] < 0) $this->fail('node.sort_order', 'must be a non-negative integer');
        $this->validateNodeIdentity($node);

        $manifest = $envelope['manifest'] ?? null;
        if (!is_array($manifest)) $this->fail('manifest', 'must be an object');
        $this->keys($manifest, ['manifest_id', 'manifest_version', 'compatibility', 'widgets', 'layout', 'cache_policy', 'lifecycle', 'published_at', 'rollback_manifest_version'], 'manifest');
        $this->string($manifest['manifest_id'] ?? null, 'manifest.manifest_id');
        $this->semver($manifest['manifest_version'] ?? null, 'manifest.manifest_version');
        if (!is_array($manifest['compatibility'] ?? null)) $this->fail('manifest.compatibility', 'must be an object');
        $this->keys($manifest['compatibility'], ['minimum_client_contract', 'maximum_client_contract', 'legacy_v1_adapter'], 'manifest.compatibility');
        $this->semver($manifest['compatibility']['minimum_client_contract'] ?? null, 'manifest.compatibility.minimum_client_contract');
        $this->semver($manifest['compatibility']['maximum_client_contract'] ?? null, 'manifest.compatibility.maximum_client_contract');
        if (!is_bool($manifest['compatibility']['legacy_v1_adapter'] ?? null)) $this->fail('manifest.compatibility.legacy_v1_adapter', 'must be boolean');
        if (!is_array($manifest['widgets'] ?? null) || !array_is_list($manifest['widgets'])) $this->fail('manifest.widgets', 'must be a list');
        $seen = [];
        foreach ($manifest['widgets'] as $index => $widget) {
            if (!is_array($widget)) $this->fail("manifest.widgets.$index", 'must be an object');
            $id = $widget['widget_id'] ?? null;
            $this->string($id, "manifest.widgets.$index.widget_id");
            if (isset($seen[$id])) $this->fail("manifest.widgets.$index.widget_id", 'must be unique');
            $seen[$id] = true;
            $this->string($widget['provider_key'] ?? null, "manifest.widgets.$index.provider_key");
            $this->semver($widget['schema_version'] ?? null, "manifest.widgets.$index.schema_version");
            $this->enum($widget['classification'] ?? null, ['public', 'internal', 'confidential', 'restricted'], "manifest.widgets.$index.classification");
            if (!is_array($widget['lineage'] ?? null)) $this->fail("manifest.widgets.$index.lineage", 'must be an object');
            $this->requireKeys($widget['lineage'], ['source_domain', 'source_key', 'calculation_version'], "manifest.widgets.$index.lineage");
            $this->allowedKeys($widget['lineage'], ['source_domain', 'source_key', 'source_table_refs', 'calculation_version'], "manifest.widgets.$index.lineage");
            if (isset($widget['lineage']['source_table_refs'])) $this->listOfStrings($widget['lineage']['source_table_refs'], "manifest.widgets.$index.lineage.source_table_refs");
            $this->string($widget['lineage']['source_domain'] ?? null, "manifest.widgets.$index.lineage.source_domain");
            $this->string($widget['lineage']['source_key'] ?? null, "manifest.widgets.$index.lineage.source_key");
            $this->string($widget['lineage']['calculation_version'] ?? null, "manifest.widgets.$index.lineage.calculation_version");
            $this->allowedKeys($widget, ['widget_id', 'provider_key', 'schema_version', 'domain_id', 'permission', 'audience_profile_ids', 'classification', 'scope', 'visualization', 'lineage', 'freshness', 'drilldown', 'enabled'], "manifest.widgets.$index");
            $this->nullableString($widget['domain_id'] ?? null, "manifest.widgets.$index.domain_id");
            if ($widget['domain_id'] !== null && preg_match('/^D(0[1-9]|[12][0-9]|30)$/D', $widget['domain_id']) !== 1) $this->fail("manifest.widgets.$index.domain_id", 'must be D01-D30 or null');
            $this->nullableString($widget['permission'] ?? null, "manifest.widgets.$index.permission");
            $this->listOfStrings($widget['audience_profile_ids'] ?? null, "manifest.widgets.$index.audience_profile_ids");
            $scope = $widget['scope'] ?? null;
            if (!is_array($scope)) $this->fail("manifest.widgets.$index.scope", 'must be an object');
            $this->requireKeys($scope, ['tenant', 'entity', 'resource'], "manifest.widgets.$index.scope");
            $this->allowedKeys($scope, ['tenant', 'entity', 'currency', 'resource'], "manifest.widgets.$index.scope");
            $this->enum($scope['tenant'] ?? null, ['trusted-context', 'platform', 'public'], "manifest.widgets.$index.scope.tenant");
            $this->enum($scope['entity'] ?? null, ['authorized-set', 'single-authorized', 'not-applicable'], "manifest.widgets.$index.scope.entity");
            $this->enum($scope['resource'] ?? null, ['policy-filtered', 'own-record', 'aggregate-only', 'not-applicable'], "manifest.widgets.$index.scope.resource");
            if (array_key_exists('currency', $scope)) $this->enum($scope['currency'], ['single', 'explicit-conversion', 'not-applicable'], "manifest.widgets.$index.scope.currency");
            $this->enum($widget['visualization'] ?? null, ['metric', 'bar', 'line', 'donut', 'table', 'trend', 'queue', 'status', 'custom'], "manifest.widgets.$index.visualization");
            $freshness = $widget['freshness'] ?? null;
            if (!is_array($freshness)) $this->fail("manifest.widgets.$index.freshness", 'must be an object');
            $this->requireKeys($freshness, ['observed_at', 'generated_at', 'max_age_seconds'], "manifest.widgets.$index.freshness");
            $this->allowedKeys($freshness, ['observed_at', 'generated_at', 'max_age_seconds', 'stale_behavior'], "manifest.widgets.$index.freshness");
            $this->nullableString($freshness['observed_at'] ?? null, "manifest.widgets.$index.freshness.observed_at");
            $this->string($freshness['generated_at'] ?? null, "manifest.widgets.$index.freshness.generated_at");
            if (!is_int($freshness['max_age_seconds'] ?? null) || $freshness['max_age_seconds'] < 0) $this->fail("manifest.widgets.$index.freshness.max_age_seconds", 'must be non-negative');
            if (isset($freshness['stale_behavior'])) $this->enum($freshness['stale_behavior'], ['mark-stale', 'omit', 'unavailable'], "manifest.widgets.$index.freshness.stale_behavior");
            $drilldown = $widget['drilldown'] ?? null;
            if (!is_array($drilldown)) $this->fail("manifest.widgets.$index.drilldown", 'must be an object');
            $this->requireKeys($drilldown, ['route_id', 'requires_independent_authorization'], "manifest.widgets.$index.drilldown");
            $this->allowedKeys($drilldown, ['route_id', 'requires_independent_authorization'], "manifest.widgets.$index.drilldown");
            $this->nullableString($drilldown['route_id'] ?? null, "manifest.widgets.$index.drilldown.route_id");
            if (($drilldown['requires_independent_authorization'] ?? null) !== true) $this->fail("manifest.widgets.$index.drilldown.requires_independent_authorization", 'must be true');
            if (array_key_exists('enabled', $widget) && !is_bool($widget['enabled'])) $this->fail("manifest.widgets.$index.enabled", 'must be boolean');
        }
        if (!is_array($manifest['layout'] ?? null) || !is_array($manifest['cache_policy'] ?? null)) $this->fail('manifest', 'layout and cache_policy must be objects');
        $this->allowedKeys($manifest['layout'], ['mode', 'breakpoints', 'role_templates_allowed', 'user_layouts_allowed'], 'manifest.layout');
        $this->enum($manifest['layout']['mode'] ?? null, ['responsive-grid', 'single-column', 'table'], 'manifest.layout.mode');
        if (!is_array($manifest['layout']['breakpoints'] ?? null)) $this->fail('manifest.layout.breakpoints', 'must be an object');
        foreach ($manifest['layout']['breakpoints'] as $name => $width) {
            if (!is_string($name) || !is_int($width) || $width < 0) $this->fail('manifest.layout.breakpoints', 'must contain non-negative integer widths');
        }
        foreach (['role_templates_allowed', 'user_layouts_allowed'] as $flag) {
            if (array_key_exists($flag, $manifest['layout']) && !is_bool($manifest['layout'][$flag])) $this->fail("manifest.layout.$flag", 'must be boolean');
        }
        $this->allowedKeys($manifest['cache_policy'], ['visibility', 'max_age_seconds', 'vary_by'], 'manifest.cache_policy');
        $this->enum($manifest['cache_policy']['visibility'] ?? null, ['private-no-store', 'private-scoped', 'public-cacheable'], 'manifest.cache_policy.visibility');
        if (!is_int($manifest['cache_policy']['max_age_seconds'] ?? null) || $manifest['cache_policy']['max_age_seconds'] < 0) $this->fail('manifest.cache_policy.max_age_seconds', 'must be non-negative');
        $this->listOfStrings($manifest['cache_policy']['vary_by'] ?? null, 'manifest.cache_policy.vary_by');
        foreach ($manifest['cache_policy']['vary_by'] as $vary) {
            $this->enum($vary, ['principal', 'tenant', 'entity', 'audience', 'application', 'widget', 'period', 'schema-version'], 'manifest.cache_policy.vary_by');
        }
        $this->enum($manifest['lifecycle'] ?? null, ['draft', 'published', 'suspended', 'retired'], 'manifest.lifecycle');
        $this->nullableString($manifest['published_at'] ?? null, 'manifest.published_at');
        $this->nullableString($manifest['rollback_manifest_version'] ?? null, 'manifest.rollback_manifest_version');

        $projection = $envelope['projection'] ?? null;
        if (!is_array($projection)) $this->fail('projection', 'must be an object');
        $this->keys($projection, ['projection_id', 'classification', 'public_safe', 'audience', 'scope', 'public_allowlist_id'], 'projection');
        $this->string($projection['projection_id'] ?? null, 'projection.projection_id');
        $this->enum($projection['classification'] ?? null, ['public', 'internal', 'confidential', 'restricted'], 'projection.classification');
        $this->enum($projection['audience'] ?? null, ['authenticated', 'public'], 'projection.audience');
        $this->enum($projection['scope'] ?? null, ['global-authorized', 'platform', 'tenant', 'legal-entity', 'own-record', 'public-published'], 'projection.scope');
        if (!is_bool($projection['public_safe'] ?? null)) $this->fail('projection.public_safe', 'must be boolean');
        $this->nullableString($projection['public_allowlist_id'] ?? null, 'projection.public_allowlist_id');
        if ($projection['audience'] === 'public') {
            if ($projection['classification'] !== 'public' || $projection['public_safe'] !== true || $projection['scope'] !== 'public-published' || !is_string($projection['public_allowlist_id']) || $projection['public_allowlist_id'] === '') {
                $this->fail('projection', 'public projection must be public, allowlisted and publication-scoped');
            }
            if (!in_array($manifest['cache_policy']['visibility'], ['public-cacheable', 'private-no-store'], true)) {
                $this->fail('manifest.cache_policy.visibility', 'public projection must use a public or no-store cache policy');
            }
            foreach ($manifest['widgets'] as $index => $widget) {
                if (($widget['classification'] ?? null) !== 'public') $this->fail("manifest.widgets.$index.classification", 'public projection cannot contain non-public widgets');
                if (($widget['scope']['tenant'] ?? null) !== 'public') $this->fail("manifest.widgets.$index.scope.tenant", 'public projection cannot use private tenant context');
                if (($widget['scope']['entity'] ?? null) !== 'not-applicable' || ($widget['scope']['resource'] ?? null) !== 'not-applicable') {
                    $this->fail("manifest.widgets.$index.scope", 'public widgets cannot carry private entity or resource scope');
                }
                if (($widget['permission'] ?? null) !== null) $this->fail("manifest.widgets.$index.permission", 'public widgets must use the public allowlist, not private RBAC permissions');
                if (!in_array('public', $widget['audience_profile_ids'] ?? [], true)) $this->fail("manifest.widgets.$index.audience_profile_ids", 'public widgets must explicitly target the public audience');
            }
        } elseif ($projection['public_safe'] !== false) {
            $this->fail('projection.public_safe', 'authenticated projection must not be marked public-safe');
        } elseif ($manifest['cache_policy']['visibility'] === 'public-cacheable') {
            $this->fail('manifest.cache_policy.visibility', 'authenticated projections cannot use public cache');
        }

        return $envelope;
    }

    private function validateNodeIdentity(array $node): void
    {
        $type = $node['node_type'];
        $id = $node['node_id'];
        $expected = [
            'global' => 'global:main',
            'executive' => 'executive:main',
            'platform' => 'platform:main',
        ];
        if (isset($expected[$type]) && $id !== $expected[$type]) $this->fail('node.node_id', 'does not match node_type');
        if ($type === 'application') {
            $slug = $node['application_slug'];
            if (!is_string($slug) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) !== 1 || $id !== 'app:' . $slug || !is_string($node['application_id']) || $node['application_id'] === '') {
                $this->fail('node.node_id', 'application node requires matching app:<slug>, application_slug and application_id');
            }
        }
        if ($type === 'audience_view' && preg_match('/^audience:[A-Za-z0-9._:-]+$/D', $id) !== 1) {\n            $this->fail('node.node_id', 'has an invalid audience-view identity');\n        }\n        if (in_array($type, ['department', 'functional'], true) && preg_match('/^(department|functional):[A-Za-z0-9._:-]+$/D', $id) !== 1) {
            $this->fail('node.node_id', 'has an invalid department/functional identity');
        }
        if ($type === 'domain') {
            $domainId = $node['domain_id'];
            if (!is_string($domainId) || preg_match('/^D(0[1-9]|[12][0-9]|30)$/D', $domainId) !== 1 || $id !== 'domain:' . $domainId) {
                $this->fail('node.domain_id', 'domain node requires a matching registered D01-D30 identity');
            }
        }
        if ($node['dashboard_family_id'] !== null && preg_match('/^DB(0[1-9]|[12][0-9]|30)$/D', $node['dashboard_family_id']) !== 1) {
            $this->fail('node.dashboard_family_id', 'must be DB01-DB30 or null');
        }
        if ($type === 'global' && $node['parent_node_id'] !== null) $this->fail('node.parent_node_id', 'global root cannot have a parent');
        if ($type !== 'global' && $node['parent_node_id'] === null) $this->fail('node.parent_node_id', 'non-root nodes require an explicit parent');
    }

    private function keys(array $value, array $required, string $path): void
    {
        $actual = array_keys($value); sort($actual); sort($required);
        if ($actual !== $required) $this->fail($path, 'contains missing or unsupported fields');
    }
    private function allowedKeys(array $value, array $allowed, string $path): void
    {
        if (array_diff(array_keys($value), $allowed) !== []) $this->fail($path, 'contains unsupported fields');
    }
    private function requireKeys(array $value, array $required, string $path): void
    {
        if (array_diff($required, array_keys($value)) !== []) $this->fail($path, 'is missing required fields');
    }
    private function string(mixed $value, string $path): void { if (!is_string($value) || trim($value) === '') $this->fail($path, 'must be a non-empty string'); }
    private function nullableString(mixed $value, string $path): void { if ($value !== null && (!is_string($value) || trim($value) === '')) $this->fail($path, 'must be null or a non-empty string'); }
    private function listOfStrings(mixed $value, string $path): void { if (!is_array($value) || !array_is_list($value) || count($value) !== count(array_unique($value))) $this->fail($path, 'must be a unique list'); foreach ($value as $item) $this->string($item, $path); }
    private function semver(mixed $value, string $path): void { if (!is_string($value) || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $value) !== 1) $this->fail($path, 'must be semantic version'); }
    private function enum(mixed $value, array $allowed, string $path): void { if (!is_string($value) || !in_array($value, $allowed, true)) $this->fail($path, 'has an unsupported value'); }
    private function fail(string $path, string $message): never { throw new InvalidArgumentException("$path $message."); }
}
