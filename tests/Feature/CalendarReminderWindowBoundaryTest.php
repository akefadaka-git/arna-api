<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Carbon;
use Illuminate\\Support\\Facades\\DB;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Calendar\\Services\\CalendarNotificationReminderAdapter;
use MaaleArna\\Arna\\Core\\Calendar\\Services\\CalendarService;
use MaaleArna\\Arna\\Core\\Notifications\\Services\\NotificationService;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\TenantMembership;
use MaaleArna\\Arna\\Core\\Tenancy\\Services\\TenantContextService;
use Tests\\TestCase;

final class CalendarReminderWindowBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_dashboard_reminders_after_exact_end_instant_are_excluded(): void
    {
        Carbon::setTestNow('2026-11-01 06:00:00');
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $recipient = User::factory()->create(['is_active' => true]);
        $recipient->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        app(TenantContextService::class)->setTenantById($tenant->id);

        $calendar = app(CalendarService::class)->createCalendar($recipient, ['name' => 'Reminder window']);
        $inside = app(CalendarService::class)->createEvent($recipient, [
            'calendar_id' => $calendar->id,
            'title' => 'Reminder inside requested window',
            'starts_at' => '2026-11-01T06:20:00+00:00',
            'ends_at' => '2026-11-01T06:30:00+00:00',
            'timezone' => 'UTC',
            'attendee_user_ids' => [$recipient->id],
            'reminders' => [15],
        ]);
        $outside = app(CalendarService::class)->createEvent($recipient, [
            'calendar_id' => $calendar->id,
            'title' => 'Reminder after requested window',
            'starts_at' => '2026-11-01T07:00:00+00:00',
            'ends_at' => '2026-11-01T07:30:00+00:00',
            'timezone' => 'UTC',
            'attendee_user_ids' => [$recipient->id],
            'reminders' => [15],
        ]);

        $this->assertSame('2026-11-01 06:05:00', DB::table('calendar_reminder_outbox')
            ->where('event_id', $inside->id)->value('deliver_at'));
        $this->assertSame('2026-11-01 06:45:00', DB::table('calendar_reminder_outbox')
            ->where('event_id', $outside->id)->value('deliver_at'));

        $projection = app(CalendarNotificationReminderAdapter::class)
            ->project($recipient, '2026-11-01T06:10:00+00:00');

        $this->assertTrue($projection['available']);
        $this->assertSame(
            [(string) $inside->id],
            $projection['reminders']->pluck('event_id')->all(),
            'A reminder after the exact dashboard end instant must not leak into the window.',
        );
    }
}
