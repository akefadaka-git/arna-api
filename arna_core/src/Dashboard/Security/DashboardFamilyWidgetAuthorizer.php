<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Dashboard\\Security;

use InvalidArgumentException;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Dashboard\\Contracts\\DashboardFamilyManifestValidator;

/**
 * Independent family-entry and widget-permission gates for W1.1 manifests.
 *
 * This class returns only authorization booleans. Callers must not expose a
 * manifest, widget metadata, provider identity, or lineage until the relevant
 * gate succeeds.
 */
final class DashboardFamilyWidgetAuthorizer
{
    public function __construct(
        private readonly DashboardFamilyManifestValidator $validator,
        private readonly DashboardRuntimePermissionGate $permissions,
    ) {
    }

    /** @param array<string,mixed> $manifest */
    public function allowsFamily(User $user, DashboardRuntimeContext $context, array $manifest): bool
    {
        try {
            $validated = $this->validator->validate($manifest);
        } catch (InvalidArgumentException) {
            return false;
        }

        return $this->permissions->allows($user, $context, $validated['entry_permission']);
    }

    /** @param array<string,mixed> $manifest */
    public function allowsWidget(
        User $user,
        DashboardRuntimeContext $context,
        array $manifest,
        string $widgetId,
    ): bool {
        try {
            $validated = $this->validator->validate($manifest);
        } catch (InvalidArgumentException) {
            return false;
        }

        // Widget access never substitutes for family entry authorization.
        if (!$this->permissions->allows($user, $context, $validated['entry_permission'])) {
            return false;
        }

        foreach ($validated['widgets'] as $widget) {
            if ($widget['id'] === $widgetId) {
                return $this->permissions->allows($user, $context, $widget['permission']);
            }
        }

        return false;
    }
}
