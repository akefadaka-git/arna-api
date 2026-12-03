<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

final readonly class WidgetExecutionContext
{
    /** @param list<string> $permissions */
    public function __construct(
        public int $tenantId,
        public int $actorId,
        public string $locale,
        public array $permissions,
    ) {
        if ($tenantId < 1 || $actorId < 1) {
            throw new \InvalidArgumentException('A verified tenant and actor are required.');
        }

        if (!in_array($locale, ['am', 'en'], true)) {
            throw new \InvalidArgumentException('Unsupported dashboard locale.');
        }
    }

    public function allows(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }
}
