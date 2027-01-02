<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Services;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Audit\Models\AuditLog;
use Throwable;

/**
 * Best-effort audit writer for explicitly approved Shareholder sensitive reads.
 *
 * The persisted row intentionally contains only actor, tenant, action,
 * resource identity, request correlation ID and result count. It does not
 * capture IP address, user agent, filters, or response payloads.
 *
 * Ordinary read auditing is best-effort: an audit-store failure must not
 * turn an otherwise authorized read into an application failure.
 */
final class ShareholderReadAuditService
{
    /**
     * Optional persistence seam for deterministic failure-path tests.
     *
     * @param Closure(array<string, mixed>): void|null $persist
     */
    public function __construct(
        private readonly ?Closure $persist = null,
    ) {
    }

    public function record(
        Request $request,
        int $tenantId,
        string $action,
        string $resourceType,
        int|string $resourceId,
        int $resultCount,
    ): void {
        $requestId = $request->header('X-Request-ID')
            ?? $request->header('X-Correlation-ID');

        $requestId = is_string($requestId) ? trim($requestId) : '';
        $requestId = $requestId === '' ? null : substr($requestId, 0, 64);

        $attributes = [
            'user_id' => $request->user()?->getAuthIdentifier(),
            'tenant_id' => $tenantId,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => (string) $resourceId,
            'request_id' => $requestId,
            'metadata' => ['result_count' => max(0, $resultCount)],
        ];

        try {
            if ($this->persist !== null) {
                ($this->persist)($attributes);
                return;
            }

            AuditLog::query()->create($attributes);
        } catch (Throwable $exception) {
            // Deliberately omit exception messages: database errors can
            // contain SQL bindings or sensitive application values.
            Log::warning('Shareholder sensitive-read audit persistence failed.', [
                'action' => $action,
                'exception' => class_basename($exception),
            ]);
        }
    }
}
