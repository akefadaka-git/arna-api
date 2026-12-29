<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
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
     * Create authoritative ledger grants for a set of tenant-scoped permission IDs.
     *
     * @param array<int>|int $permissionIds
     */
    protected function grantTenantScopedPermissions(User $user, Tenant $tenant, array|int $permissionIds, string $reason = 'Test fixture: explicit tenant permission grant'): void
    {
        $ids = array_values(array_unique(array_map('intval', is_array($permissionIds) ? $permissionIds : [$permissionIds])));
        foreach (Permission::query()->whereIn('id', $ids)->where('scope', 'tenant')->get() as $permission) {
            $this->grantTenantScopedPermission($user, $tenant, $permission, $reason);
        }
    }

    /**
     * Create a tenant-scoped permission grant in the authoritative lifecycle
     * ledger for tests. Legacy user_has_permissions rows may be retained by a
     * test for relation/presentation assertions, but they are not authority
     * for tenant-scoped requests.
     */
    protected function grantTenantScopedPermission(User $user, Tenant $tenant, Permission $permission, string $reason = 'Test fixture: explicit tenant permission grant'): void
    {
        if ($permission->scope !== 'tenant'
            || ($permission->tenant_id !== null && (int) $permission->tenant_id !== (int) $tenant->id)) {
            throw new \LogicException('A tenant-scoped permission fixture must use a shared or same-tenant permission.');
        }

        $membership = DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->exists();

        if (! $membership) {
            throw new \LogicException('A tenant-scoped permission fixture requires active membership in the same tenant.');
        }

        $query = DB::table('scoped_permission_assignments')
            ->where('tenant_id', $tenant->id)
            ->where('subject_type', 'user')
            ->where('subject_id', $user->id)
            ->where('permission_id', $permission->id)
            ->where('scope_type', 'tenant')
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->whereNull('expired_at');

        if ($query->exists()) {
            app(\\MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService::class)
                ->clearUserCache($user);
            return;
        }

        $now = now();
        DB::table('scoped_permission_assignments')->insert([
            'tenant_id' => $tenant->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'permission_id' => $permission->id,
            'scope_type' => 'tenant',
            'status' => 'active',
            'assigned_at' => $now,
            'assigned_by' => $user->id,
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

        // The authorization cache is keyed by user ID and survives between
        // RefreshDatabase test methods; invalidate it after every fixture grant.
        app(\\MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService::class)
            ->clearUserCache($user);
    }
}
