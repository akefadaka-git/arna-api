<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Audit\Listeners;

use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Audit\Services\AuditService;
use MaaleArna\Arna\Core\Auth\Models\User;
use Throwable;

/** Writes logout audit records from the framework Logout event. */
final class LogLogout
{
    private AuditService $auditService;

    public function __construct(AuditService $auditService)
    {
        $this->auditService = $auditService;
    }

    /** Record logout after token revocation completes. */
    public function handle(Logout $event): void
    {
        try {
            $user = $event->user;

            // Audit only ARNA User instances; ignore other Authenticatable implementations.
            if (!$user instanceof User) {
                return;
            }

            // Prefer the user's default tenant; fall back to verified request context.
            $tenantId = $user->default_tenant_id;
            if ($tenantId === null && function_exists('arna_tenant_id')) {
                $tenantId = arna_tenant_id();
            }

            // Write the audit entry.
            $this->auditService->log(
                action: 'auth.logout',
                data: [
                    'source' => 'event-listener',
                    'event'  => Logout::class,
                    'guard'  => $event->guard,
                ],
                user: $user,
                tenantId: $tenantId,
                resourceType: 'User',
                resourceId: (string) $user->getKey(),
                newValues: [
                    'guard' => $event->guard,
                    'email' => $user->email,
                ],
                ipAddress: request()->ip(),
                userAgent: request()->userAgent(),
                requestId: $this->resolveRequestId(),
            );
        } catch (Throwable $e) {
            // Audit failure must not change the successful logout response.
            Log::error('LogLogout listener failed', [
                'error'   => $e->getMessage(),
                'user_id' => $event->user?->getKey(),
            ]);
        }
    }

    /** Resolve a request correlation ID from headers or generate a UUID. */
    private function resolveRequestId(): string
    {
        $request = request();

        foreach (['X-Request-ID', 'X-Correlation-ID'] as $header) {
            $value = $request->header($header);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); // version 4
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); // variant 10

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}