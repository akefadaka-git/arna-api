<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Dashboard\\Security;

use DateTimeImmutable;
use Illuminate\\Http\\Request;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Domains\\Finance\\Models\\LegalEntity;
use MaaleArna\\Arna\\Core\\Exceptions\\AuthenticationException;
use MaaleArna\\Arna\\Core\\Exceptions\\AuthorizationException;
use MaaleArna\\Arna\\Core\\Exceptions\\TenantException;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant;

/**
 * Resolves W1.2 context without reading authority-bearing request input.
 *
 * Tenant selection comes from the authenticated user's server-side default
 * tenant and is revalidated against active membership. Optional application
 * and entity context must be installed as typed request attributes by trusted
 * server middleware; query, body, and header values are never consulted.
 */
final class DashboardRuntimeContextResolver
{
    public function resolve(Request $request): DashboardRuntimeContext
    {
        $user = $request->user();
        if (!$user instanceof User || !$user->is_active || $user->trashed()) {
            throw AuthenticationException::unauthenticated();
        }

        $tenantId = $user->default_tenant_id === null ? null : (int) $user->default_tenant_id;
        if ($tenantId !== null) {
            $tenantIsActive = Tenant::query()
                ->whereKey($tenantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->exists();

            $isActiveMember = $user->activeTenants()
                ->where('tenants.id', $tenantId)
                ->exists();

            if (!$tenantIsActive || !$isActiveMember) {
                throw TenantException::accessDenied('The active tenant context is not authorized.');
            }
        }

        $applicationSlug = $request->attributes->get('arna.dashboard.application_slug');
        if ($applicationSlug !== null && (!is_string($applicationSlug)
            || preg_match('/^[a-z][a-z0-9-]*$/D', $applicationSlug) !== 1)) {
            throw new AuthorizationException(
                'The trusted application context is invalid.',
                'AUTH_CONTEXT_INVALID',
                403,
            );
        }

        $legalEntity = $request->attributes->get('arna.dashboard.legal_entity');
        if ($legalEntity !== null && !$legalEntity instanceof LegalEntity) {
            throw new AuthorizationException(
                'The trusted legal-entity context is invalid.',
                'AUTH_CONTEXT_INVALID',
                403,
            );
        }

        $legalEntityId = null;
        $currencyCode = null;
        if ($legalEntity instanceof LegalEntity) {
            if ($tenantId === null
                || (int) $legalEntity->tenant_id !== $tenantId
                || $legalEntity->exists !== true
                || $legalEntity->status !== 'active'
                || $legalEntity->base_currency === null) {
                throw TenantException::accessDenied('The legal-entity context is not authorized.');
            }

            $legalEntityId = (int) $legalEntity->getKey();
            $currencyCode = strtoupper((string) $legalEntity->base_currency);
        }

        return new DashboardRuntimeContext(
            principalId: (int) $user->getAuthIdentifier(),
            tenantId: $tenantId,
            legalEntityId: $legalEntityId,
            currencyCode: $currencyCode,
            applicationSlug: $applicationSlug,
            resolvedAt: new DateTimeImmutable('now'),
        );
    }
}
