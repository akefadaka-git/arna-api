<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Security;

use DateTimeImmutable;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Exceptions\AuthenticationException;
use MaaleArna\Arna\Core\Exceptions\AuthorizationException;
use MaaleArna\Arna\Core\Exceptions\TenantException;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;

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
    public function __construct(private readonly TenantContextService $tenantContext)
    {
    }

    public function resolve(Request $request): DashboardRuntimeContext
    {
        $user = $request->user();
        if (!$user instanceof User || !$user->is_active || $user->trashed()) {
            throw AuthenticationException::unauthenticated();
        }

        $tenantId = $user->default_tenant_id === null ? null : (int) $user->default_tenant_id;
        $trustedTenantId = $this->tenantContext->getTenantId();

        // The authenticated user's default tenant is only a candidate scope.
        // The active request scope must independently match trusted middleware
        // context; never populate or mutate the shared tenant singleton here.
        $tenantContextMatches = $tenantId === null
            ? $trustedTenantId === null
            : $trustedTenantId !== null && (string) $trustedTenantId === (string) $tenantId;

        if (!$tenantContextMatches) {
            throw TenantException::accessDenied('The trusted tenant context does not match the authenticated user context.');
        }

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

        if ($applicationSlug !== null && !PlatformApplication::query()
            ->where('slug', $applicationSlug)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists()) {
            throw new AuthorizationException(
                'The trusted application context is unavailable.',
                'AUTH_CONTEXT_INVALID',
                403,
            );
        }

        $legalEntityAttribute = $request->attributes->get('arna.dashboard.legal_entity');
        if ($legalEntityAttribute !== null && !$legalEntityAttribute instanceof LegalEntity) {
            throw new AuthorizationException(
                'The trusted legal-entity context is invalid.',
                'AUTH_CONTEXT_INVALID',
                403,
            );
        }

        $legalEntityId = null;
        $currencyCode = null;
        if ($legalEntityAttribute instanceof LegalEntity) {
            if ($tenantId === null) {
                throw TenantException::accessDenied('A legal entity requires an authorized tenant context.');
            }

            // Treat the trusted middleware's model as an identifier only;
            // re-read current state to avoid stale/deactivated entity data.
            $legalEntity = LegalEntity::query()
                ->whereKey($legalEntityAttribute->getKey())
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->first(['id', 'tenant_id', 'base_currency']);

            if ($legalEntity === null || !is_string($legalEntity->base_currency)
                || preg_match('/^[A-Z]{3}$/D', strtoupper($legalEntity->base_currency)) !== 1) {
                throw TenantException::accessDenied('The legal-entity context is not authorized.');
            }

            $legalEntityId = (int) $legalEntity->getKey();
            $currencyCode = strtoupper($legalEntity->base_currency);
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
