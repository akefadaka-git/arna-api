<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Contracts;

interface ToolPermissionContract
{
    /** @param array<string,mixed> $scope */
    public function allows(string $tool, array $scope): bool;
}
