<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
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

    /**
     * Give an API test actor the application-entry capability independently
     * of the domain/page permissions under test. Register the application
     * fixture too, because AuthorizationService rejects unregistered apps.
     */
    protected function grantApplicationAccess(User $user, string $applicationSlug): void
    {
        $application = PlatformApplication::query()->firstOrCreate(
            ['slug' => $applicationSlug],
            [
                'name_am' => $applicationSlug,
                'name_en' => ucfirst($applicationSlug),
                'domain' => $applicationSlug . '.example.test',
                'is_active' => true,
                'is_frontend_ready' => true,
                'display_order' => 100,
            ],
        );

        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'app.' . $applicationSlug . '.access'],
            [
                'name_am' => 'Access ' . ucfirst($applicationSlug),
                'name_en' => 'Access ' . ucfirst($applicationSlug),
                'category' => 'app_access',
                'scope' => 'application',
                'tenant_id' => null,
                'application_id' => $application->id,
                'is_active' => true,
                'is_system' => true,
            ],
        );

        if ($permission->application_id !== $application->id) {
            $permission->forceFill([
                'scope' => 'application',
                'tenant_id' => null,
                'application_id' => $application->id,
            ])->save();
        }

        $user->permissions()->syncWithoutDetaching([
            $permission->id => [
                'assigned_at' => now(),
                'assigned_by' => $user->id,
            ],
        ]);
    }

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
}
