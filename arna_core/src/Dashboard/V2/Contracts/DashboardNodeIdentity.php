<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;

/**
 * Immutable identity for a v2 dashboard node.
 * Domain catalogue values come from an authoritative, versioned catalogue.
 */
final readonly class DashboardNodeIdentity
{
    public const TYPES = [
        'global', 'executive', 'platform', 'application',
        'domain', 'department', 'functional',
    ];

    public function __construct(
        public string $id,
        public string $type,
        public ?string $parentId = null,
        public ?string $domainCatalogueId = null,
        public ?string $domainCatalogueVersion = null,
        public ?string $ownerDomainKey = null,
    ) {
        if (! in_array($this->type, self::TYPES, true)) {
            throw new InvalidArgumentException('Unsupported dashboard node type.');
        }

        if (! preg_match('/^[a-z][a-z0-9_-]*:[A-Za-z0-9][A-Za-z0-9._:-]*$/', $this->id)) {
            throw new InvalidArgumentException('Dashboard node ID must be a stable typed identifier.');
        }

        if ($this->parentId !== null && ! preg_match('/^[a-z][a-z0-9_-]*:[A-Za-z0-9][A-Za-z0-9._:-]*$/', $this->parentId)) {
            throw new InvalidArgumentException('Dashboard parent ID must be a stable typed identifier.');
        }

        if ($this->type === 'domain') {
            foreach ([$this->domainCatalogueId, $this->domainCatalogueVersion, $this->ownerDomainKey] as $value) {
                if ($value === null || trim($value) === '') {
                    throw new InvalidArgumentException('Domain nodes require catalogue ID, catalogue version, and owner domain key.');
                }
            }

            if (! preg_match('/^[a-z0-9][a-z0-9._-]*$/', $this->ownerDomainKey)) {
                throw new InvalidArgumentException('Owner domain key must be a stable canonical key.');
            }

            return;
        }

        if ($this->domainCatalogueId !== null || $this->domainCatalogueVersion !== null || $this->ownerDomainKey !== null) {
            throw new InvalidArgumentException('Domain catalogue metadata is only valid for domain nodes.');
        }
    }
}
