<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Audit\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Audit\Services\AuditService;
use MaaleArna\Arna\Core\Auth\Models\User;
use Throwable;

/** Writes successful-login audit records separately from security events. */
final class LogSuccessfulLogin
{
    private AuditService $auditService;

    public function __construct(AuditService $auditService)
    {
        $this->auditService = $auditService;
    }

    /** Record successful authentication for the ARNA user. */
    public function handle(Login $event): void
    {
        try {
            $user = $event->user;

            // Audit only ARNA User instances; ignore other Authenticatable implementations.
            if (!$user instanceof User) {
                return;
            }

            // Record login-specific metadata; request metadata is supplied below.
            $this->auditService->log(
                action: 'auth.login.succeeded',
                data: [
                    'source' => 'event-listener',
                    'event'  => Login::class,
                ],
                user: $user,
                tenantId: $user->default_tenant_id,
                resourceType: 'User',
                resourceId: (string) $user->getKey(),
                newValues: [
                    'guard'    => $event->guard,
                    'remember' => $event->remember,
                    'email'    => $user->email,
                ],
                ipAddress: request()->ip(),
                userAgent: request()->userAgent(),
                requestId: $this->resolveRequestId(),
            );
        } catch (Throwable $e) {
            // Audit failure must not turn a successful authentication into an error.
            Log::error('LogSuccessfulLogin listener failed', [
                'error'   => $e->getMessage(),
                'user_id' => $event->user?->getKey(),
            ]);
        }
    }

    /** Resolve the shared request correlation ID or generate a UUID. */
    private function resolveRequestId(): string
    {
        $request = request();

        foreach (['X-Request-ID', 'X-Correlation-ID'] as $header) {
            $value = $request->header($header);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        // UUID v4 fallback using random_bytes, identical in construction
        // to the fallback used by the canonical renderer.
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); // version 4
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); // variant 10

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}