<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Audit\Traits;

use MaaleArna\Arna\Core\Audit\Models\AuditLog;
use Illuminate\Support\Facades\Log;

/**
 * Records audit events with request context and sensitive-field filtering.
 * Tenant attribution uses arna_tenant_id(), which reads verified HTTP
 * middleware context rather than client-supplied tenant input.
 */
trait LogsAudit
{
    /**
     * Log an audit event.
     *
     * @param string      $action        The action slug (e.g., 'file.uploaded').
     * @param string|null $resourceType  The type of resource affected.
     * @param string|null $resourceId    The ID of the affected resource.
     * @param array       $newValues     Key-value pairs of new values (sanitised).
     * @param array       $oldValues     Key-value pairs of old values (sanitised).
     * @return void
     */
    protected function logAudit(
        string $action,
        ?string $resourceType = null,
        ?string $resourceId = null,
        array $newValues = [],
        array $oldValues = [],
    ): void {
        // Respect the feature flag – skip logging if disabled.
        if (! config('arna.features.audit_enabled', true)) {
            return;
        }

        try {
            $request = request();

            // Capture request metadata.
            $ipAddress  = $request->ip();
            $userAgent  = $request->userAgent();
            $requestId  = $request->header('X-Request-ID');

            // Use the verified tenant helper; never trust request-supplied tenant IDs.
            $tenantId = arna_tenant_id();

            AuditLog::create([
                'action'        => $action,
                'resource_type' => $resourceType,
                'resource_id'   => $resourceId,
                'user_id'       => auth()->id(),
                'tenant_id'     => $tenantId,
                'old_values'    => $oldValues,
                'new_values'    => $this->sanitizeAudit($newValues),
                'ip_address'    => $ipAddress,
                'user_agent'    => $userAgent,
                'request_id'    => $requestId,
            ]);
        } catch (\Throwable $e) {
            // Never let audit logging failures crash the application.
            Log::error('Audit log creation failed', [
                'action' => $action,
                'error'  => $e->getMessage(),
                'trace'  => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Remove sensitive keys from audit data.
     *
     * @param array $data
     * @return array
     */
    private function sanitizeAudit(array $data): array
    {
        $sensitive = [
            'password',
            'password_confirmation',
            'token',
            'access_token',
            'refresh_token',
            'api_key',
            'secret',
            'client_secret',
            'authorization',
            'file',
            'content',
        ];
        return array_diff_key($data, array_flip($sensitive));
    }
}