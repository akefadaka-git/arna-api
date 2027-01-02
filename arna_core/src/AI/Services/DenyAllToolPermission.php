<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use MaaleArna\Arna\Core\AI\Contracts\ToolPermissionContract;

final class DenyAllToolPermission implements ToolPermissionContract
{
    public function allows(string $tool, array $scope): bool
    {
        return false;
    }
}
