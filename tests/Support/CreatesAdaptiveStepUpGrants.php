<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Auth\Services\AdaptiveAuthenticationPolicy;
use MaaleArna\Arna\Core\Auth\Services\AdaptiveStepUpContext;

/**
 * Supplies a previously verified step-up grant to downstream domain tests.
 *
 * The adaptive-authentication issuance and factor-verification path is tested
 * separately by the dedicated step-up feature tests. These domain suites
 * exercise the protected business operation while retaining the real guard's
 * user, tenant, action, request-context, expiry and one-time-consumption checks.
 */
trait CreatesAdaptiveStepUpGrants
{
    public function postJson($uri, array $data = [], array $headers = [], $options = 0): TestResponse
    {
        $user = auth()->user();

        if ($user instanceof User) {
            $request = Request::create((string) $uri, 'POST', $data);

            try {
                $route = app('router')->getRoutes()->match($request);
                $route->bind($request);
                $request->setRouteResolver(static fn () => $route);

                $action = $this->stepUpActionForRoute($route->getControllerClass(), $route->getActionMethod());
                $tenantId = isset($this->tenant) && is_object($this->tenant)
                    ? (int) $this->tenant->id
                    : (int) ($user->default_tenant_id ?? 0);

                if ($action !== null && $tenantId > 0) {
                    $contextService = app(AdaptiveStepUpContext::class);
                    $context = $contextService->fromRequest($action, $request);
                    $requirements = app(AdaptiveAuthenticationPolicy::class)->requirementsFor($action);
                    $groups = $requirements['required_factor_count'] >= 2
                        ? ['knowledge', 'possession']
                        : ['possession'];
                    $grant = bin2hex(random_bytes(32));
                    $now = now();

                    DB::table('auth_step_up_grants')->insert([
                        'user_id' => $user->getKey(),
                        'tenant_id' => $tenantId,
                        'action' => $action,
                        'grant_hash' => hash('sha256', $grant),
                        'context_hash' => $contextService->fingerprint($action, $context),
                        'verified_factor_groups' => json_encode($groups, JSON_THROW_ON_ERROR),
                        'expires_at' => $now->copy()->addMinutes(5),
                        'consumed_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $headers['X-ARNA-Step-Up-Token'] = $grant;
                }
            } catch (\Symfony\Component\Routing\Exception\RouteNotFoundException|\Symfony\Component\Routing\Exception\MethodNotAllowedException|\Symfony\Component\Routing\Exception\ResourceNotFoundException) {
                // Non-step-up routes retain their original test behavior.
            }
        }

        return parent::postJson($uri, $data, $headers, $options);
    }

    private function stepUpActionForRoute(?string $controller, string $method): ?string
    {
        if ($controller === null) {
            return null;
        }

        if (str_ends_with($controller, '\\LoanController')) {
            return match ($method) {
                'approve' => 'loan.approve',
                'reject' => 'loan.reject',
                'disburse' => 'loan.disburse',
                'restructure' => 'loan.restructure',
                'writeoff' => 'loan.writeoff',
                default => null,
            };
        }

        if (str_ends_with($controller, '\\WalletController') && $method === 'adjust') {
            return 'wallet.balance.adjust';
        }

        if (str_ends_with($controller, '\\AllocationController') && $method === 'reverse') {
            return 'wallet.payment.reverse';
        }

        if (str_ends_with($controller, '\\PaymentController') && $method === 'store') {
            return 'wallet.payment.record';
        }

        return null;
    }
}
