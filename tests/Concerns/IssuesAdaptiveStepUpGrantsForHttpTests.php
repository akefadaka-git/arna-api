<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Auth\Services\AdaptiveAuthenticationPolicy;
use MaaleArna\Arna\Core\Auth\Services\AdaptiveStepUpContext;
use MaaleArna\Arna\Core\Auth\Services\AdaptiveStepUpService;
use RuntimeException;

/**
 * Issues genuine context-bound step-up grants for protected endpoint tests.
 * OTP delivery, verification and grant consumption remain production paths.
 */
trait IssuesAdaptiveStepUpGrantsForHttpTests
{
    public function postJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        $headers = $this->addContextBoundStepUpGrant($uri, $data, $headers);

        return parent::postJson($uri, $data, $headers, $options);
    }

    private function addContextBoundStepUpGrant(string $uri, array $data, array $headers): array
    {
        $request = Request::create($uri, 'POST', $data);
        try {
            $route = $this->app['router']->getRoutes()->match($request);
        } catch (\Throwable) {
            return $headers;
        }

        $action = match ($route->getName()) {
            'api.loans.approve' => 'loan.approve',
            'api.loans.reject' => 'loan.reject',
            'api.loans.disburse' => 'loan.disburse',
            'api.wallets.allocations.reverse' => 'wallet.payment.reverse',
            'api.wallets.payments.store' => 'wallet.payment.record',
            'api.wallets.adjust' => 'wallet.balance.adjust',
            default => null,
        };
        if ($action === null) {
            return $headers;
        }

        $effectiveHeaders = array_merge($this->defaultHeaders, $headers);
        $tenantId = (int) ($effectiveHeaders['X-Tenant-ID'] ?? $effectiveHeaders['x-tenant-id'] ?? 0);
        if ($tenantId < 1 && isset($this->tenant)) {
            $tenantId = (int) $this->tenant->id;
        }

        $user = $this->app['auth']->guard('sanctum')->user()
            ?? $this->app['auth']->user();
        if (! $user instanceof User || $tenantId < 1) {
            return $headers;
        }

        $phone = '+2519'.str_pad((string) $user->getKey(), 8, '0', STR_PAD_LEFT);
        $user->forceFill([
            'phone' => $phone,
            'phone_verified_at' => now(),
            'phone_verified_phone_hash' => hash('sha256', $phone),
        ])->save();

        Config::set('phone-verification.gateway_url', 'https://sms.example.test/send');
        $sentCode = null;
        Http::fake(function ($outbound) use (&$sentCode) {
            preg_match('/code is (\d{6})/', (string) ($outbound->data()['message'] ?? ''), $matches);
            $sentCode = $matches[1] ?? null;
            return Http::response(['accepted' => true], 200);
        });

        $request->setUserResolver(static fn () => $user);
        $request->setRouteResolver(static fn () => $route);
        $context = app(AdaptiveStepUpContext::class)->fromRequest($action, $request);
        $stepUp = app(AdaptiveStepUpService::class);
        $challenge = $stepUp->issueOtp($user, $tenantId, $action, 'sms', $context);

        if (! is_string($sentCode) || ! preg_match('/^\d{6}$/', $sentCode)) {
            throw new RuntimeException('The test SMS gateway did not capture the OTP code.');
        }

        $grant = $stepUp->verify(
            $user,
            $tenantId,
            $action,
            $context,
            AdaptiveAuthenticationPolicy::OTP,
            $sentCode,
            $challenge['challenge_token'],
            AdaptiveAuthenticationPolicy::PASSWORD,
            'password',
        );
        if (! is_string($grant)) {
            throw new RuntimeException('The production step-up policy did not issue a valid test grant.');
        }

        $headers['X-ARNA-Step-Up-Token'] = $grant;
        return $headers;
    }
}
