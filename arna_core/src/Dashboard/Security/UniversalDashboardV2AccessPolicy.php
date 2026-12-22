<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Dashboard\\Security;

use DateTimeImmutable;
use Throwable;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Dashboard\\Contracts\\DashboardPermissionGate;
use MaaleArna\\Arna\\Core\\Dashboard\\Registry\\UniversalDashboardV2NodeRegistry;
use MaaleArna\\Arna\\Core\\Tenancy\\Services\\TenantContextService;

/**
 * Applies the v2 projection boundary independently to every node and widget.
 * The graph is navigation metadata only; parent visibility never grants child access.
 */
final class UniversalDashboardV2AccessPolicy
{
    public function __construct(
        private readonly DashboardPermissionGate $permissions,
        private readonly TenantContextService $tenantContext,
    ) {}

    /** @return list<array<string,mixed>> */
    public function visibleNodes(User $user, UniversalDashboardV2NodeRegistry $registry): array
    {
        $authorized = [];
        foreach ($registry->all() as $envelope) {
            if ($this->nodeAuthorized($user, $envelope)) {
                $authorized[$envelope['node']['node_id']] = $envelope;
            }
        }

        // Ancestors may be returned only as navigation containers for an
        // independently authorized descendant. This never grants composition access.
        $visible = $authorized;
        foreach ($authorized as $envelope) {
            $parent = $envelope['node']['parent_node_id'];
            while ($parent !== null) {
                $ancestor = $registry->find($parent);
                if ($ancestor === null) break;
                $visible[$parent] = $ancestor;
                $parent = $ancestor['node']['parent_node_id'];
            }
        }

        $result = array_values($visible);
        usort($result, static fn (array $a, array $b): int =>
            [$a['node']['sort_order'], $a['node']['node_id']] <=> [$b['node']['sort_order'], $b['node']['node_id']]
        );
        return $result;
    }

    public function nodeAuthorized(User $user, array $envelope): bool
    {
        $node = $envelope['node'] ?? [];
        $manifest = $envelope['manifest'] ?? [];
        $projection = $envelope['projection'] ?? [];

        if (($node['lifecycle_state'] ?? null) !== 'active' || ($manifest['lifecycle'] ?? null) !== 'published') {
            return false;
        }
        $publishedAt = $manifest['published_at'] ?? null;
        if (!is_string($publishedAt) || $publishedAt === '') return false;
        try {
            if (new DateTimeImmutable($publishedAt) > new DateTimeImmutable()) return false;
        } catch (Throwable) {
            return false;
        }
        if (($projection['audience'] ?? null) !== 'authenticated' || ($projection['public_safe'] ?? true) !== false) {
            return false;
        }

        $permission = $node['entry_permission'] ?? null;
        if (!is_string($permission) || $permission === '') return false;
        $audiences = $node['audience_profile_ids'] ?? [];
        if (!is_array($audiences) || $audiences === []) return false;

        $nodeType = $node['node_type'] ?? null;
        $scope = $projection['scope'] ?? null;

        // Projection scope and hierarchy level must agree. A tenant/application
        // node cannot opt into platform authority by changing its manifest scope.
        if ($scope === 'platform') {
            if ($nodeType !== 'platform') return false;
            return $this->permissions->hasPlatformWidgetPermission($permission, $audiences, $user);
        }
        if ($scope === 'global-authorized') {
            if (!in_array($nodeType, ['global', 'executive', 'audience_view'], true)) return false;
            return $this->permissions->hasPlatformWidgetPermission($permission, $audiences, $user);
        }
        if ($scope !== 'tenant' || !in_array($nodeType, ['application', 'domain', 'department', 'functional'], true)) {
            // Legal-entity and own-record scopes need dedicated resolvers and
            // are intentionally denied until those resolvers exist.
            return false;
        }

        $tenantId = $this->trustedTenantId();
        if ($tenantId === null || !$user->activeTenants()->where('tenants.id', $tenantId)->exists()) {
            return false;
        }

        return $this->permissions->hasFamilyEntryPermission($permission, $audiences, $user, $tenantId);
    }

    /** @return list<array{definition:array<string,mixed>,tenant_id:?int}> */
    public function visibleWidgets(User $user, array $envelope): array
    {
        if (!$this->nodeAuthorized($user, $envelope)) return [];

        $projectionScope = $envelope['projection']['scope'];
        $tenantId = $projectionScope === 'tenant' ? $this->trustedTenantId() : null;
        $visible = [];

        foreach ($envelope['manifest']['widgets'] as $widget) {
            if (($widget['enabled'] ?? true) !== true) continue;
            if (in_array(($widget['classification'] ?? null), ['confidential', 'restricted'], true)) continue;
            if (($widget['permission'] ?? null) === null) continue;
            $audiences = $widget['audience_profile_ids'] ?? [];
            if (!is_array($audiences) || $audiences === []) continue;

            $scope = $widget['scope'] ?? [];
            if (($scope['entity'] ?? null) !== 'not-applicable' ||
                ($scope['resource'] ?? null) !== 'not-applicable' ||
                ($scope['currency'] ?? 'not-applicable') !== 'not-applicable') {
                // Entity, resource-policy and currency resolvers are not yet
                // implemented for v2. Fail closed rather than widening scope.
                continue;
            }

            $allowed = match ($scope['tenant'] ?? null) {
                'platform' => in_array($projectionScope, ['platform', 'global-authorized'], true)
                    && $this->permissions->hasPlatformWidgetPermission($widget['permission'], $audiences, $user),
                'trusted-context' => $projectionScope === 'tenant'
                    && $tenantId !== null
                    && $user->activeTenants()->where('tenants.id', $tenantId)->exists()
                    && $this->permissions->hasTenantWidgetPermission($widget['permission'], $audiences, $user, $tenantId),
                default => false,
            };

            if ($allowed) {
                $visible[] = ['definition' => $widget, 'tenant_id' => $scope['tenant'] === 'trusted-context' ? $tenantId : null];
            }
        }

        return $visible;
    }

    private function trustedTenantId(): ?int
    {
        $tenantId = $this->tenantContext->getTenantId();
        return $tenantId !== null ? (int) $tenantId : null;
    }
}
