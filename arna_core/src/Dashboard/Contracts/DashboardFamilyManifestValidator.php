<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

use InvalidArgumentException;

/** Pure metadata validator. A valid manifest never grants access or executes a provider. */
final class DashboardFamilyManifestValidator
{
    public const SCHEMA_VERSION = '1.1.0';

    /** @param array<string,mixed> $manifest
     *  @return array<string,mixed>
     */
    public function validate(array $manifest): array
    {
        $this->keys($manifest, ['schema_version','family_id','entry_permission','audiences','widgets'], 'manifest');
        if (($manifest['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            $this->fail('manifest.schema_version', 'unsupported version');
        }
        $this->pattern($manifest['family_id'] ?? null, '/^db[0-9]{2}\.[a-z][a-z0-9-]*$/D', 'manifest.family_id');
        $this->pattern($manifest['entry_permission'] ?? null, '/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D', 'manifest.entry_permission');
        $familyAudiences = $this->list($manifest['audiences'] ?? null, 'manifest.audiences', '/^[a-z][a-z0-9_-]*$/D');
        if (!is_array($manifest['widgets'] ?? null) || !array_is_list($manifest['widgets']) || $manifest['widgets'] === []) {
            $this->fail('manifest.widgets', 'must be a non-empty list');
        }

        $seen = [];
        foreach ($manifest['widgets'] as $i => $widget) {
            $p = 'manifest.widgets.'.$i;
            if (!is_array($widget)) $this->fail($p, 'must be an object');
            $this->keys($widget, ['id','provider','permission','audiences','scope','freshness','cache','empty_state','lineage'], $p);
            $this->pattern($widget['id'] ?? null, '/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D', $p.'.id');
            if (isset($seen[$widget['id']])) $this->fail($p.'.id', 'must be unique');
            $seen[$widget['id']] = true;
            $this->pattern($widget['provider'] ?? null, '/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D', $p.'.provider');
            $this->pattern($widget['permission'] ?? null, '/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D', $p.'.permission');
            if (array_diff($this->list($widget['audiences'] ?? null, $p.'.audiences', '/^[a-z][a-z0-9_-]*$/D'), $familyAudiences) !== []) {
                $this->fail($p.'.audiences', 'must be a subset of family audiences');
            }
            $scope = $widget['scope'] ?? null;
            if (!is_array($scope)) $this->fail($p.'.scope', 'must be an object');
            $this->keys($scope, ['tenant','legal_entity','currency'], $p.'.scope');
            $this->enum($scope['tenant'] ?? null, ['required','platform'], $p.'.scope.tenant');
            $this->enum($scope['legal_entity'] ?? null, ['required','optional','not_applicable'], $p.'.scope.legal_entity');
            $this->enum($scope['currency'] ?? null, ['required','optional','not_applicable'], $p.'.scope.currency');
            $freshness = $widget['freshness'] ?? null;
            if (!is_array($freshness)) $this->fail($p.'.freshness', 'must be an object');
            $this->keys($freshness, ['max_age_seconds'], $p.'.freshness');
            if (!is_int($freshness['max_age_seconds'] ?? null) || $freshness['max_age_seconds'] < 0) $this->fail($p.'.freshness.max_age_seconds', 'must be a non-negative integer');
            $cache = $widget['cache'] ?? null;
            if (!is_array($cache)) $this->fail($p.'.cache', 'must be an object');
            $this->keys($cache, ['mode'], $p.'.cache');
            $this->enum($cache['mode'] ?? null, ['private_no_store'], $p.'.cache.mode');
            $this->enum($widget['empty_state'] ?? null, ['empty','unavailable','not_applicable'], $p.'.empty_state');
            $lineage = $widget['lineage'] ?? null;
            if (!is_array($lineage)) $this->fail($p.'.lineage', 'must be an object');
            $this->keys($lineage, ['domain','source_key','calculation_version'], $p.'.lineage');
            $this->pattern($lineage['domain'] ?? null, '/^[a-z][a-z0-9_-]*$/D', $p.'.lineage.domain');
            $this->pattern($lineage['source_key'] ?? null, '/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D', $p.'.lineage.source_key');
            $v = $lineage['calculation_version'] ?? null;
            if (!is_string($v) || trim($v) === '' || mb_strlen($v) > 64) $this->fail($p.'.lineage.calculation_version', 'must be a non-empty string up to 64 characters');
        }
        return $manifest;
    }

    private function keys(array $value, array $expected, string $path): void
    {
        $actual = array_keys($value); sort($actual); sort($expected);
        if ($actual !== $expected) $this->fail($path, 'contains missing or unsupported fields');
    }

    private function list(mixed $value, string $path, string $pattern): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) $this->fail($path, 'must be a non-empty list');
        $seen = [];
        foreach ($value as $i => $item) {
            $this->pattern($item, $pattern, $path.'.'.$i);
            if (isset($seen[$item])) $this->fail($path, 'must not contain duplicates');
            $seen[$item] = true;
        }
        return $value;
    }

    private function pattern(mixed $value, string $pattern, string $path): void
    {
        if (!is_string($value) || preg_match($pattern, $value) !== 1) $this->fail($path, 'has an invalid identifier format');
    }

    private function enum(mixed $value, array $allowed, string $path): void
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) $this->fail($path, 'has an unsupported value');
    }

    private function fail(string $path, string $reason): never
    {
        throw new InvalidArgumentException($path.' '.$reason.'.');
    }
}
