<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Listeners;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Shareholder\Events\ShareholderRegistered;
use MaaleArna\Arna\Core\Domains\Shareholder\Events\ShareholderUpdated;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareholderNotificationDeliveryService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use Throwable;

/**
 * Publishes minimal shareholder lifecycle signals to the existing tenant inbox.
 *
 * Shareholder owns the identity write. Governance, Finance and Administration
 * receive permission-filtered signals and must reconcile through their own
 * APIs; this listener never mutates their records.
 */
final class NotifyShareholderLifecycleEvent
{
    /**
     * Domain audiences are deliberately permission-based, not role-name based.
     * Each recipient must also have an active membership in the shareholder's
     * tenant. Missing optional domain permissions simply produce no delivery.
     *
     * @var array<string, list<string>>
     */
    private const AUDIENCES = [
        'shareholder' => [
            'shareholder.view',
        ],
        'governance' => [
            'governance.body.view',
        ],
        'finance' => [
            'finance.entity.view',
        ],
        'administration' => [
            'platform.overview.read',
        ],
        'audit' => [
            'audit.view',
        ],
    ];

    /** @var array<string, string> */
    private const ACTION_ROUTES = [
        'shareholder' => 'shareholder-detail',
        'governance' => 'governance-people',
        'finance' => 'finance-workspace',
        'administration' => 'admin-home',
        'audit' => 'admin-audit-security',
    ];

    public function __construct(
        private readonly ShareholderNotificationDeliveryService $deliveries,
        private readonly AuthorizationService $authorization,
    ) {
    }

    public function handle(object $event): void
    {
        if (!$event instanceof ShareholderRegistered && !$event instanceof ShareholderUpdated) {
            return;
        }

        $shareholder = $event->shareholder;
        $tenantId = (int) $shareholder->tenant_id;

        try {
            $tenant = Tenant::query()->find($tenantId);
            if ($tenant === null || !$tenant->is_active) {
                return;
            }

            $members = TenantMembership::query()
                ->where('tenant_id', $tenantId)
                ->where('status', TenantMembership::STATUS_ACTIVE)
                ->with('user')
                ->get()
                ->map(static fn (TenantMembership $membership) => $membership->user)
                ->filter(static fn ($user): bool => $user instanceof User && $user->is_active)
                ->unique('id')
                ->values();

            if ($members->isEmpty()) {
                return;
            }

            $linkedUserIds = array_values(array_filter([
                $shareholder->user_id === null ? null : (int) $shareholder->user_id,
                $shareholder->representative_user_id === null ? null : (int) $shareholder->representative_user_id,
            ]));

            $registered = $event instanceof ShareholderRegistered;
            $eventKey = $registered ? 'shareholder.registered' : 'shareholder.profile.updated';
            $changedFields = $registered
                ? []
                : array_values(array_diff(array_keys($shareholder->getChanges()), ['updated_at']));

            $request = request();
            $correlationId = $request->header('X-Request-ID') ?: $request->header('X-Correlation-ID');
            $fingerprint = hash('sha256', json_encode([
                'event' => $eventKey,
                'tenant_id' => $tenantId,
                'shareholder_id' => (int) $shareholder->getKey(),
                'actor_id' => Auth::id(),
                'correlation_id' => is_string($correlationId) ? $correlationId : null,
                'updated_at' => $shareholder->updated_at?->format('Y-m-d H:i:s.u'),
                'changed_fields' => $changedFields,
            ], JSON_THROW_ON_ERROR));

            foreach (self::AUDIENCES as $audience => $permissions) {
                $recipients = $members->filter(function (User $user) use (
                    $audience,
                    $linkedUserIds,
                    $permissions,
                    $tenantId,
                ): bool {
                    if (!$this->authorization->hasPermission('notifications.view', $user, $tenantId)) {
                        return false;
                    }

                    if ($audience === 'shareholder' && in_array((int) $user->getKey(), $linkedUserIds, true)) {
                        return $this->authorization->hasPermission('shareholder.view_own', $user, $tenantId)
                            || $this->authorization->hasPermission('shareholder.view', $user, $tenantId);
                    }

                    foreach ($permissions as $permission) {
                        if ($this->authorization->hasPermission($permission, $user, $tenantId)) {
                            return true;
                        }
                    }

                    return false;
                })->values()->all();

                if ($recipients === []) {
                    continue;
                }

                [$title, $body] = $this->localizedMessage($audience, $registered, (string) $shareholder->shareholder_number);
                $resourceRef = [
                    'type' => 'shareholder',
                    'id' => (int) $shareholder->getKey(),
                    'domain' => 'shareholder',
                    'shareholder_id' => (int) $shareholder->getKey(),
                    'shareholder_number' => (string) $shareholder->shareholder_number,
                ];

                if ($audience === 'shareholder') {
                    $portalRecipients = array_values(array_filter(
                        $recipients,
                        fn (User $user): bool => in_array((int) $user->getKey(), $linkedUserIds, true)
                            && $this->authorization->hasPermission('shareholder.view_own', $user, $tenantId)
                            && !$this->authorization->hasPermission('shareholder.view', $user, $tenantId),
                    ));
                    $portalIds = array_map(static fn (User $user): int => (int) $user->getKey(), $portalRecipients);
                    $workspaceRecipients = array_values(array_filter(
                        $recipients,
                        static fn (User $user): bool => !in_array((int) $user->getKey(), $portalIds, true),
                    ));

                    if ($workspaceRecipients !== []) {
                        $this->enqueue($tenant, (int) $shareholder->getKey(), $workspaceRecipients, [
                            'event_key' => $eventKey,
                            'category' => $audience,
                            'priority' => $registered ? 'normal' : 'high',
                            'title' => $title,
                            'body' => $body,
                            'action_route_name' => 'shareholder-detail',
                            'resource_ref' => $resourceRef,
                            'dedupe_key' => 'shd:' . $fingerprint . ':shareholder:workspace',
                        ]);
                    }
                    if ($portalRecipients !== []) {
                        $this->enqueue($tenant, (int) $shareholder->getKey(), $portalRecipients, [
                            'event_key' => $eventKey,
                            'category' => $audience,
                            'priority' => $registered ? 'normal' : 'high',
                            'title' => $title,
                            'body' => $body,
                            'action_route_name' => 'portal-my-holdings',
                            'resource_ref' => $resourceRef,
                            'dedupe_key' => 'shd:' . $fingerprint . ':shareholder:portal',
                        ]);
                    }

                    continue;
                }

                $this->enqueue($tenant, (int) $shareholder->getKey(), $recipients, [
                    'event_key' => $eventKey,
                    'category' => $audience,
                    'priority' => $registered ? 'normal' : 'high',
                    'title' => $title,
                    'body' => $body,
                    'action_route_name' => self::ACTION_ROUTES[$audience] ?? null,
                    'resource_ref' => $resourceRef,
                    'dedupe_key' => 'shd:' . $fingerprint . ':' . $audience,
                ]);

            }
        } catch (Throwable $exception) {
            // The shareholder transaction has already committed. Notification
            // delivery must never make a successful identity mutation appear
            // to have rolled back; keep the failure observable for operations.
            Log::error('Shareholder lifecycle notification delivery failed', [
                'event_key' => $event instanceof ShareholderRegistered
                    ? 'shareholder.registered'
                    : 'shareholder.profile.updated',
                'tenant_id' => $tenantId,
                'shareholder_id' => (int) $shareholder->getKey(),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param list<User> $recipients
     * @param array<string,mixed> $payload
     */
    private function enqueue(Tenant $tenant, int $shareholderId, array $recipients, array $payload): void
    {
        foreach ($recipients as $recipient) {
            $this->deliveries->enqueueAndDeliver($tenant, $shareholderId, $recipient, $payload);
        }
    }

    /**
     * @return array{0: array{am:string,en:string},1: array{am:string,en:string}}
     */
    private function localizedMessage(string $audience, bool $registered, string $number): array
    {
        $verbAm = $registered ? 'ተመዝግቧል' : 'ተዘምኗል';
        $verbEn = $registered ? 'was registered' : 'was updated';

        $titles = [
            'shareholder' => ['am' => 'የባለአክሲዮን መዝገብ ማሳወቂያ', 'en' => 'Shareholder register update'],
            'governance' => ['am' => 'የአስተዳደር መዝገብ ማሳወቂያ', 'en' => 'Governance reconciliation notice'],
            'finance' => ['am' => 'የፋይናንስ መዝገብ ማሳወቂያ', 'en' => 'Finance reconciliation notice'],
            'administration' => ['am' => 'የአስተዳደር ሥራ ማሳወቂያ', 'en' => 'Administration notice'],
            'audit' => ['am' => 'የኦዲት መዝገብ ማሳወቂያ', 'en' => 'Audit review notice'],
        ];

        return [
            $titles[$audience] ?? $titles['shareholder'],
            [
                'am' => sprintf('የባለአክሲዮን ቁጥር %s %s። እባክዎ በተፈቀደው የሥራ ቦታ ይመልከቱ።', $number, $verbAm),
                'en' => sprintf('Shareholder %s %s. Review it in the authorized workspace.', $number, $verbEn),
            ],
        ];
    }
}
