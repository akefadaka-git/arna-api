<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;

final readonly class DashboardEffectiveContext
{
    public const SCOPE_DIMENSIONS = ['application', 'tenant', 'legal_entity', 'domain', 'resource'];

    public function __construct(
        public string $application,
        public string $audience,
        public ?string $tenant = null,
        public ?string $legalEntity = null,
        public ?string $domain = null,
        public ?string $resource = null,
        public array $scope = ['application'],
        public ?string $nodeId = null,
    ) {
        foreach (['application' => $this->application, 'audience' => $this->audience] as $name => $value) {
            if (trim($value) === '' || strlen($value) > 160) {
                throw new InvalidArgumentException('Effective context '.$name.' is required and bounded.');
            }
        }

        if ($this->nodeId !== null && ! preg_match('/^[a-z][a-z0-9_-]*:[A-Za-z0-9][A-Za-z0-9._:-]*$/', $this->nodeId)) {
            throw new InvalidArgumentException('Effective context node ID is invalid.');
        }

        foreach (['tenant' => $this->tenant, 'legal entity' => $this->legalEntity, 'domain' => $this->domain, 'resource' => $this->resource] as $name => $value) {
            if ($value !== null && (trim($value) === '' || strlen($value) > 160)) {
                throw new InvalidArgumentException('Effective context '.$name.' must be null or a bounded identifier.');
            }
        }

        if ($this->scope === [] || ! in_array('application', $this->scope, true) || count(array_unique($this->scope)) !== count($this->scope)) {
            throw new InvalidArgumentException('Effective context scope must be non-empty and unique.');
        }

        foreach ($this->scope as $dimension) {
            if (! is_string($dimension) || ! in_array($dimension, self::SCOPE_DIMENSIONS, true)) {
                throw new InvalidArgumentException('Effective context contains an unsupported scope dimension.');
            }
        }

        foreach (['tenant' => $this->tenant, 'legal_entity' => $this->legalEntity, 'domain' => $this->domain, 'resource' => $this->resource] as $dimension => $value) {
            if (in_array($dimension, $this->scope, true) && $value === null) {
                throw new InvalidArgumentException('A required effective scope dimension cannot be unresolved.');
            }
            if ($value !== null && ! in_array($dimension, $this->scope, true)) {
                throw new InvalidArgumentException('Effective context cannot disclose a dimension outside its authorized scope.');
            }
        }
    }

    public function toArray(): array
    {
        return [
            'application' => $this->application,
            'audience' => $this->audience,
            'tenant' => $this->tenant,
            'legal_entity' => $this->legalEntity,
            'domain' => $this->domain,
            'resource' => $this->resource,
            'node_id' => $this->nodeId,
            'scope' => $this->scope,
        ];
    }
}
