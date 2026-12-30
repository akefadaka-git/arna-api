<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Tenancy\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use MaaleArna\Arna\Core\Platform\Contracts\TenantContextResolverInterface;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Exceptions\TenantException;
use Symfony\Component\HttpFoundation\Response;

/**
 * TenantContextMiddleware
 *
 * Resolves the current tenant from the request and binds it into the
 * TenantContextService for the duration of the request.
 *
 * Responsibilities:
 *   1. Ask TenantContextResolverInterface to resolve a tenant identifier.
 *   2. Load the tenant by primary key, or by slug only for a validated tenant subdomain.
 *   3. Clear stale or invalid context.
 *   4. Optionally require a tenant via the $requireTenant middleware argument.
 *
 * This middleware does NOT verify user membership. TenantMembershipMiddleware
 * owns membership enforcement for tenant-scoped routes.
 *
 * Route example:
 *     Route::middleware('tenant.context:true')->group(...);
 *
 * @package MaaleArna\Arna\Core\Tenancy\Middleware
 */
final class TenantContextMiddleware
{
    /** @var list<string> Platform subdomains that must never identify tenants. */
    private const RESERVED_TENANT_SUBDOMAINS = [
        'www', 'api', 'auth', 'app', 'portal', 'finance',
        'hr', 'admin', 'arna', 'ai', 'file', 'launcher',
    ];

    public function __construct(
        private readonly TenantContextResolverInterface $resolver,
        private readonly TenantContextService $tenantContext,
    ) {
    }

    /**
     * @throws TenantException
     */
    public function handle(
        Request $request,
        Closure $next,
        string|bool $requireTenant = false,
    ): mixed {
        // Middleware aliases pass strings. Invalid configuration must not
        // silently downgrade a required-tenant route to optional tenancy.
        $requireTenant = filter_var(
            $requireTenant,
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE,
        );

        if ($requireTenant === null) {
            throw new InvalidArgumentException(
                'The tenant.context middleware argument must be true, false, 1, or 0.'
            );
        }

        // The context service is a singleton; clear state left by a previous
        // request before resolving this request (including under long-lived workers).
        $this->tenantContext->clearTenant();

        try {
            $tenantId = $this->resolver->resolve($request);
        } catch (\Throwable $e) {
            Log::error('Tenant resolver threw an exception', [
                'exception' => $e::class,
                'path' => $request->path(),
            ]);

            $this->tenantContext->clearTenant();

            if ($requireTenant) {
                throw new TenantException(
                    'Unable to resolve tenant context.',
                    'TENANT_RESOLUTION_FAILED',
                    400,
                );
            }

            return $next($request);
        }

        if ($tenantId === null) {
            $this->tenantContext->clearTenant();

            Log::debug('Tenant context cleared (no tenant requested)', [
                'path' => $request->path(),
                'ip' => $request->ip(),
            ]);

            if ($requireTenant) {
                throw new TenantException(
                    'No tenant context could be resolved for this request.',
                    'TENANT_REQUIRED',
                    400,
                );
            }

            return $next($request);
        }

        // A non-empty X-Tenant-ID is an explicit primary-key contract.
        // Only when that header is absent may a validated platform subdomain
        // be interpreted as a tenant slug.
        $headerTenant = $request->header('X-Tenant-ID');
        $host = strtolower($request->getHost());
        $suffix = '.maalearna.com.et';
        $subdomain = str_ends_with($host, $suffix)
            ? substr($host, 0, -strlen($suffix))
            : null;

        $isSubdomainSlug = ($headerTenant === null || $headerTenant === '')
            && $subdomain !== null
            && $tenantId === $subdomain
            && preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $subdomain) === 1
            && !in_array($subdomain, self::RESERVED_TENANT_SUBDOMAINS, true);

        $tenantIdentifierKey = $isSubdomainSlug ? 'tenant_slug' : 'tenant_id';

        try {
            $tenant = $isSubdomainSlug
                ? $this->tenantContext->setTenantBySlug($subdomain)
                : $this->tenantContext->setTenantById($tenantId);
        } catch (TenantException $e) {
            // Preserve typed infrastructure failures (notably HTTP 503) from
            // TenantContextService; do not relabel them as tenant-not-found.
            $this->tenantContext->clearTenant();
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Failed to set tenant context', [
                $tenantIdentifierKey => $tenantId,
                'exception' => $e::class,
                'path' => $request->path(),
            ]);

            $this->tenantContext->clearTenant();

            if ($requireTenant) {
                throw new TenantException(
                    'Failed to load the requested tenant.',
                    'TENANT_LOAD_FAILED',
                    404,
                );
            }

            return $next($request);
        }

        if ($tenant === null) {
            Log::warning('Tenant resolution failed: tenant not found or inactive', [
                $tenantIdentifierKey => $tenantId,
                'ip' => $request->ip(),
                'path' => $request->path(),
            ]);

            $this->tenantContext->clearTenant();

            if ($requireTenant) {
                throw new TenantException(
                    'The requested tenant does not exist or is inactive.',
                    'TENANT_NOT_FOUND',
                    404,
                );
            }

            return $next($request);
        }

        Log::debug('Tenant context set', [
            'tenant_id' => $tenant->id,
            'tenant_slug' => $tenant->slug ?? null,
            // Do not log fullUrl(): query strings can contain credentials or tokens.
            'host' => $host,
            'path' => $request->path(),
        ]);

        // Membership is deliberately not checked here. Tenant-scoped routes
        // must also run TenantMembershipMiddleware after authentication.
        return $next($request);
    }

    /**
     * Clear the mutable tenant context after the response has been sent.
     *
     * The start-of-request clear above remains defense in depth for requests
     * that abort before termination; this hook prevents state from remaining
     * visible to subsequent work in a long-lived HTTP worker.
     */
    public function terminate(Request $request, Response $response): void
    {
        $this->tenantContext->clearTenant();
    }
}
