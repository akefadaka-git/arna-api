<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

use InvalidArgumentException;

final readonly class WidgetContract
{
    public function __construct(
        public string $id,
        public string $version,
        public string $providerKey,
        public string $responseVersion,
        public string $permission,
        public string $sensitivity = 'standard',
        public array $additionalPermissions = [],
    ) {
        if (!preg_match('/^[a-z][a-z0-9_.-]{1,79}$/', $id)) {
            throw new InvalidArgumentException('Invalid dashboard widget identifier.');
        }

        foreach ([$version, $responseVersion] as $candidate) {
            if (!preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/', $candidate)) {
                throw new InvalidArgumentException('Widget contract versions must use semantic versioning.');
            }
        }

        if (!preg_match('/^[a-z][a-z0-9_.-]{1,79}$/', $providerKey)
            || !preg_match('/^[a-z][a-z0-9_.-]{1,119}$/', $permission)) {
            throw new InvalidArgumentException('Invalid widget provider or permission identifier.');
        }

        if (!in_array($sensitivity, ['standard', 'sensitive', 'restricted'], true)) {
            throw new InvalidArgumentException('Invalid widget sensitivity classification.');
        }

        foreach ($additionalPermissions as $additionalPermission) {
            if (!is_string($additionalPermission)
                || !preg_match('/^[a-z][a-z0-9_.-]{1,119}$/', $additionalPermission)) {
                throw new InvalidArgumentException('Invalid additional widget permission identifier.');
            }
        }
    }
}
