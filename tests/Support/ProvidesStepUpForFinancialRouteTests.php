<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Auth\Services\AdaptiveAuthenticationPolicy;
use MaaleArna\Arna\Core\Auth\Services\AdaptiveStepUpService;
use RuntimeException;

/**
 * Supplies real, short-lived step-up grants to feature tests that exercise
 * protected financial routes. The grant is obtained through the production
 * OTP verification service; the guard itself is never bypassed.
 */
trait ProvidesStepUpForFinancialRouteTests
{
    public function postJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        $path = (string) (parse_url((string) $uri, PHP_URL_PATH) ?: $uri);
        $action = null;
        $context = $data;

        if (preg_match('#/wallets/(\d+)/payments$#', $path, $matches) === 1) {
            $action = 'wallet.payment.record';
            $context['wallet_id'] = (string) $matches[1];
        } elseif (preg_match('#/wallets/(\d+)/adjust$#', $path, $matches) === 1) {
            $action = 'wallet.balance.adjust';
            $context['wallet_id'] = (string) $matches[1];
        } elseif (preg_match('#/wallets/(\d+)/allocations/(\d+)/reverse$#', $path, $matches) === 1) {
            $action = 'wallet.payment.reverse';
            $context['wallet_id'] = (string) $matches[1];
            $context['allocation_id'] = (string) $matches[2];
        } elseif (preg_match('#/loans/(\d+)/(approve|reject|disburse)$#', $path, $matches) === 1) {
            $action = match ($matches[2]) {
                'approve' => 'loan.approve',
                'reject' => 'loan.reject',
                'disburse' => 'loan.disburse',
            };
            $context['loan_id'] = (string) $matches[1];
        }

        if ($action !== null) {
            $user = auth('sanctum')->user();
            if ($user instanceof User) {
                $tenantId = (int) (
                    $headers['X-Tenant-ID']
                    ?? $user->default_tenant_id
                    ?? (property_exists($this, 'tenant') ? $this->tenant->id : 0)
                );
                if ($tenantId > 0) {
                    $headers['X-ARNA-Step-Up-Token'] = $this->issueVerifiedStepUpGrant(
                        $user,
                        $tenantId,
                        $action,
                        $context,
                    );
                }
            }
        }

        return parent::postJson($uri, $data, $headers, $options);
    }

    private function issueVerifiedStepUpGrant(User $user, int $tenantId, string $action, array $context): string
    {
        $phone = '+251911123456';
        $password = 'step-up-test-password';
        $user->forceFill([
            'phone' => $phone,
            'phone_verified_at' => now(),
            'phone_verified_phone_hash' => hash('sha256', $phone),
            'password' => Hash::make($password),
        ])->save();

        $code = null;
        config()->set('phone-verification.gateway_url', 'https://sms.example.test/send');
        Http::fake(function ($request) use (&$code) {
            preg_match('/code is (\d{6})/', (string) ($request->data()['message'] ?? ''), $matches);
            $code = $matches[1] ?? null;

            return Http::response(['accepted' => true], 200);
        });

        $service = app(AdaptiveStepUpService::class);
        $challenge = $service->issueOtp($user, $tenantId, $action, 'sms', $context);
        if (! is_string($code) || $code === '') {
            throw new RuntimeException('The test SMS gateway did not capture the OTP code.');
        }

        $grant = $service->verify(
            $user,
            $tenantId,
            $action,
            $context,
            AdaptiveAuthenticationPolicy::OTP,
            $code,
            $challenge['challenge_token'],
            AdaptiveAuthenticationPolicy::PASSWORD,
            $password,
        );

        if (! is_string($grant) || $grant === '') {
            throw new RuntimeException('The production step-up service did not issue a verified grant for the test request.');
        }

        return $grant;
    }
}
