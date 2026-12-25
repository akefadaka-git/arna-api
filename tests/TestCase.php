<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Auth\Services\AdaptiveStepUpContext;

abstract class TestCase extends BaseTestCase
{
    /**
     * Arm a single request with a synthetic, context-bound step-up grant.
     *
     * This is deliberately opt-in per request. It does not bypass the guard:
     * the real guard still checks user, tenant, action, context, expiry and
     * one-time consumption. Dedicated AdaptiveStepUp tests exercise the
     * actual OTP/TOTP proof and grant-issuance path.
     */
    protected function grantStepUpForNextRequest(int $tenantId): void
    {
        // The pending fixture is cleared before dispatch so a failed request
        // cannot leak its token into the next HTTP operation in the test.
        $this->nextStepUpFixtureTenantId = $tenantId;
    }

    private ?int $nextStepUpFixtureTenantId = null;

    public function postJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        if ($this->nextStepUpFixtureTenantId !== null) {
            $tenantId = $this->nextStepUpFixtureTenantId;
            $this->nextStepUpFixtureTenantId = null;

            $user = auth()->user();
            if (! $user instanceof User) {
                throw new \LogicException('A step-up fixture grant requires an authenticated test user.');
            }

            $path = (string) parse_url((string) $uri, PHP_URL_PATH);
            $routeParameters = [];
            if (preg_match('#/loans/(\d+)/(approve|reject|disburse)$#', $path, $matches) === 1) {
                $action = 'loan.'.$matches[2];
                $routeParameters['loan'] = $matches[1];
            } elseif (preg_match('#/wallets/(\d+)/payments$#', $path, $matches) === 1) {
                $action = 'wallet.payment.record';
                $routeParameters['wallet'] = $matches[1];
            } elseif (preg_match('#/wallets/(\d+)/allocations/(\d+)/reverse$#', $path, $matches) === 1) {
                $action = 'wallet.payment.reverse';
                $routeParameters['wallet'] = $matches[1];
                $routeParameters['allocation'] = $matches[2];
            } elseif (preg_match('#/wallets/(\d+)/adjust$#', $path, $matches) === 1) {
                $action = 'wallet.balance.adjust';
                $routeParameters['wallet'] = $matches[1];
            } else {
                throw new \LogicException('No step-up fixture route mapping exists for ['.$path.'].');
            }

            $request = \Illuminate\Http\Request::create((string) $uri, 'POST', $data);
            $request->setRouteResolver(static fn () => new class($routeParameters) {
                public function __construct(private readonly array $parameters) {}
                public function parameter(string $key): mixed
                {
                    return $this->parameters[$key] ?? null;
                }
            });
            $context = app(AdaptiveStepUpContext::class)->fromRequest($action, $request);
            $grant = bin2hex(random_bytes(32));
            $now = now();

            DB::table('auth_step_up_grants')->insert([
                'user_id' => $user->getKey(),
                'tenant_id' => $tenantId,
                'action' => $action,
                'grant_hash' => hash('sha256', $grant),
                'context_hash' => app(AdaptiveStepUpContext::class)->fingerprint($action, $context),
                'verified_factor_groups' => json_encode(['knowledge', 'possession'], JSON_THROW_ON_ERROR),
                'expires_at' => $now->copy()->addMinutes(5),
                'consumed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $headers['X-ARNA-Step-Up-Token'] = $grant;
        }

        return parent::postJson($uri, $data, $headers, $options);
    }
    /**
     * Assign a collection of tenant-scoped permissions using the same guarded fixture path.
     *
     * @param array<int, Permission|int> $permissions
     */
    protected function grantTenantPermissionsFixture(
        User $user,
        array $permissions,
        int $tenantId,
        string $reason = 'Feature-test fixture: explicit tenant-scoped permission grant.',
    ): void {
        foreach ($permissions as $permission) {
            $this->grantTenantPermissionFixture($user, $permission, $tenantId, $reason);
        }
    }

    /**
     * Create an explicit tenant-scoped direct permission grant for a feature-test fixture.
     * This helper refuses cross-tenant or inactive-membership fixtures instead of
     * silently creating a grant the production resolver must reject.
     */
    /**
     * Assign a collection of tenant-scoped permissions using the same guarded fixture path.
     *
     * @param array<int, Permission|int> $permissions
     */
    protected function grantTenantPermissionsFixture(
        User $user,
        array $permissions,
        int $tenantId,
        string $reason = 'Feature-test fixture: explicit tenant-scoped permission grant.',
    ): void {
        foreach ($permissions as $permission) {
            $this->grantTenantPermissionFixture($user, $permission, $tenantId, $reason);
        }
    }

    protected function grantTenantPermissionFixture(
        User $user,
        Permission|int $permission,
        int $tenantId,
        string $reason = 'Feature-test fixture: explicit tenant-scoped permission grant.',
    ): void {
        $permission = $permission instanceof Permission ? $permission : Permission::query()->findOrFail($permission);
        if ((int) $permission->tenant_id !== $tenantId) {
            throw new \LogicException('Tenant permission fixtures must use a permission owned by the same tenant.');
        }

        $activeMembership = DB::table('tenant_memberships')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->getKey())
            ->where('status', 'active')
            ->exists();

        if (! $activeMembership) {
            throw new \LogicException('Tenant permission fixtures require an active membership in the same tenant.');
        }

        $now = now();
        DB::table('scoped_permission_assignments')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'subject_type' => 'user',
            'subject_id' => (int) $user->getKey(),
            'permission_id' => (int) $permission->getKey(),
            'scope_type' => 'tenant',
            'status' => 'active',
            'assigned_at' => $now,
            'assigned_by' => null,
            'reason' => $reason,
            'valid_from' => $now,
            'valid_until' => null,
            'revoked_at' => null,
            'revoked_by' => null,
            'revocation_reason' => null,
            'expired_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

}
