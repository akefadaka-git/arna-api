<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Listeners;

use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Events\AuthorizationFailureEvent;
use MaaleArna\Arna\Core\Security\Services\SecurityEventService;

/**
 * LogAuthorizationFailureListener
 *
 * Listens for every AuthorizationFailureEvent emitted by the platform and
 * persists a corresponding entry in the `security_events` table via the
 * SecurityEventService.
 *
 * =============================================================================
 * Historical changes are recorded in Git.
 * @package MaaleArna\Arna\Core\Listeners
 * @version 1.0.1
 */
final class LogAuthorizationFailureListener
{
    /**
     * Event type used in the `security_events` table for every denial.
     */
    public const EVENT_TYPE = 'authorization.denied';

    /**
     * Severity assigned to denials involving system-level roles.
     */
    public const SEVERITY_CRITICAL = 'critical';

    /**
     * Severity assigned to all other denials.
     */
    public const SEVERITY_WARNING = 'warning';

    /**
     * Role slugs that indicate a system-level privilege.
     *
     * @var array<int, string>
     */
    private const SYSTEM_ROLE_SLUGS = [
        'super_admin',
        'platform_admin',
        'system_admin',
    ];

    /**
     * Permission slug prefixes that indicate administrative scope.
     *
     * @var array<int, string>
     */
    private const SYSTEM_PERMISSION_PREFIXES = [
        'admin.',
        'system.',
    ];

    /**
     * The security event service used to persist the entry.
     *
     * @var SecurityEventService
     */
    private SecurityEventService $securityEvents;

    /**
     * Create a new listener instance.
     *
     * @param SecurityEventService $securityEvents
     */
    public function __construct(SecurityEventService $securityEvents)
    {
        $this->securityEvents = $securityEvents;
    }

    /** Persist the authorization-denial event when the audit listener is enabled. */
    public function handle(AuthorizationFailureEvent $event): void
    {
        // The audit flag gates this listener's persistence copy; default to enabled.
        if (!config('arna.features.audit_enabled', true)) {
            return;
        }

        try {
            $severity = $this->determineSeverity($event);
            $description = $this->buildDescription($event);

            $data = $this->buildEventData($event);

            $this->securityEvents->log(
                eventType: self::EVENT_TYPE,
                data: $data,
                severity: $severity,
                description: $description,
            );
        } catch (\Throwable $e) {
            // Logging failures must never interrupt the authorization response.
            Log::error('Failed to persist authorization failure security event', [
                'error'      => $e->getMessage(),
                'check_type' => $event->checkType,
                'check_value' => $event->checkValue,
                'user_id'    => $event->userId,
                'tenant_id'  => $event->tenantId,
            ]);
        }
    }

    /**
     * Determine the severity level for a given failure event.
     *
     * @param AuthorizationFailureEvent $event
     *
     * @return string
     */
    private function determineSeverity(AuthorizationFailureEvent $event): string
    {
        // A denial involving a system-level role is always critical.
        if ($event->checkType === 'role'
            && in_array($event->checkValue, self::SYSTEM_ROLE_SLUGS, true)
        ) {
            return self::SEVERITY_CRITICAL;
        }

        // A denial involving a system-scoped permission is critical.
        if ($event->checkType === 'permission') {
            foreach (self::SYSTEM_PERMISSION_PREFIXES as $prefix) {
                if (str_starts_with($event->checkValue, $prefix)) {
                    return self::SEVERITY_CRITICAL;
                }
            }
        }

        // Every other denial is a warning.
        return self::SEVERITY_WARNING;
    }

    /**
     * Build the denial payload; omit null and empty-string values at both levels.
     *
     * @param AuthorizationFailureEvent $event
     * @return array<string, mixed>
     */
    private function buildEventData(AuthorizationFailureEvent $event): array
    {
        // Filter the nested authorization payload first, so the outer
        // wrapper sees an already-clean array. See the method docblock for
        // the rationale.
        $authorization = array_filter(
            $event->toSecurityEventData(),
            static fn (mixed $value): bool => $value !== null && $value !== ''
        );

        return array_filter(
            [
                'user_id'       => $event->userId,
                'tenant_id'     => $event->tenantId,
                'request_id'    => $event->requestId,
                'ip'            => $event->ip,
                'user_agent'    => $event->userAgent,
                'authorization' => $authorization,
            ],
            static fn (mixed $value): bool => $value !== null && $value !== ''
        );
    }

    /** Build a stable, non-sensitive event description for later localization. */
    private function buildDescription(AuthorizationFailureEvent $event): string
    {
        $parts = [$event->description()];

        if ($event->application !== null) {
            $parts[] = sprintf('application=%s', $event->application);
        }

        if ($event->resourceType !== null) {
            $resource = $event->resourceType;
            if ($event->resourceId !== null) {
                $resource .= '#' . $event->resourceId;
            }
            $parts[] = sprintf('resource=%s', $resource);
        }

        return implode(' | ', $parts);
    }
}