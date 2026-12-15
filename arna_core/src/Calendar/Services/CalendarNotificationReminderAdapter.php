<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Calendar\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Notifications\Services\NotificationService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;

/**
 * Read-only Calendar dashboard projection over the canonical notification
 * inbox and the Calendar reminder outbox. Delivery remains dispatcher-owned.
 */
final class CalendarNotificationReminderAdapter
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly TenantContextService $tenantContext,
    ) {
    }

    public function project(User $actor, string $to): array
    {
        $tenantId = $this->tenantContext->getTenantId();
        if ($tenantId === null) {
            return [
                'available' => false,
                'reason' => 'tenant_context_required',
                'notifications' => collect(),
                'reminders' => collect(),
            ];
        }

        $notifications = $this->notifications->recentForCategory($actor, 'calendar', 10)
            ->map(fn ($notification): array => [
                'id' => (string) $notification->id,
                'event_key' => $notification->event_key,
                'priority' => $notification->priority,
                'title' => $notification->title,
                'body' => $notification->body,
                'action_route_name' => $notification->action_route_name,
                'resource_ref' => $notification->resource_ref,
                'read_at' => $notification->read_at?->toIso8601String(),
                'created_at' => $notification->created_at?->toIso8601String(),
            ])->values();

        // The dashboard's `to` value is already an inclusive instant. Do not widen it to UTC end-of-day.
        $toUtc = Carbon::parse($to)->utc()->toDateTimeString();
        $reminders = DB::table('calendar_reminder_outbox as reminder')
            ->join('calendar_events as event', function ($join): void {
                $join->on('event.id', '=', 'reminder.event_id')
                    ->on('event.tenant_id', '=', 'reminder.tenant_id');
            })
            ->where('reminder.tenant_id', $tenantId)
            ->where('reminder.recipient_user_id', $actor->getKey())
            ->where('reminder.status', 'pending')
            ->where('reminder.deliver_at', '<=', $toUtc)
            ->where('event.status', 'scheduled')
            ->orderBy('reminder.deliver_at')
            ->limit(20)
            ->get([
                'reminder.id',
                'reminder.event_id',
                'reminder.reminder_type',
                'reminder.deliver_at',
                'reminder.status',
                'event.title',
                'event.all_day',
                'event.starts_at',
                'event.starts_on',
                'event.timezone',
            ])
            ->map(static fn ($reminder): array => [
                'id' => (string) $reminder->id,
                'event_id' => (string) $reminder->event_id,
                'reminder_type' => (string) $reminder->reminder_type,
                'deliver_at' => Carbon::parse($reminder->deliver_at)->utc()->toIso8601String(),
                'status' => (string) $reminder->status,
                'title' => (string) $reminder->title,
                'all_day' => (bool) $reminder->all_day,
                'starts_at' => $reminder->starts_at,
                'starts_on' => $reminder->starts_on,
                'timezone' => $reminder->timezone,
            ])
            ->values();

        return [
            'available' => true,
            'notifications' => $notifications,
            'reminders' => $reminders,
        ];
    }
}
