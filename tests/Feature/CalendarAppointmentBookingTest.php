<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Calendar\Services\CalendarReminderDispatcher;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\RequestTenantResolver;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class CalendarAppointmentBookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep the fixed November 2026 booking fixtures future-dated and
        // deterministic regardless of when CI runs.
        Carbon::setTestNow('2026-11-25 00:00:00');
        Config::set('arna.tenant.isolation_enabled', true);
        Config::set('arna.tenant.context_resolver', RequestTenantResolver::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tenant(): Tenant
    {
        return Tenant::factory()->create(['is_active' => true]);
    }

    private function member(Tenant $tenant): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenant->id, ['status' => 'active']);

        return $user;
    }

    private function grant(User $user, Tenant $tenant, string ...$slugs): void
    {
        foreach ($slugs as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name_en' => $slug,
                    'category' => 'calendar',
                    'scope' => 'tenant',
                    'tenant_id' => $tenant->id,
                    'is_active' => true,
                    'is_system' => false,
                ],
            );
            $assignedAt = now();
            DB::table('scoped_permission_assignments')->insert([
                'tenant_id' => $tenant->id,
                'subject_type' => 'user',
                'subject_id' => $user->id,
                'permission_id' => $permission->id,
                'scope_type' => 'tenant',
                'status' => 'active',
                'assigned_at' => $assignedAt,
                'assigned_by' => $user->id,
                'reason' => 'Calendar booking tenant permission fixture.',
                'valid_from' => $assignedAt,
                'valid_until' => null,
                'revoked_at' => null,
                'revoked_by' => null,
                'revocation_reason' => null,
                'expired_at' => null,
                'created_at' => $assignedAt,
                'updated_at' => $assignedAt,
            ]);
        }
    }

    private function calendar(Tenant $tenant, User $requester): string
    {
        $this->grant($requester, $tenant, 'calendar.view', 'calendar.create', 'calendar.update');
        Sanctum::actingAs($requester);

        return (string) $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/calendars', [
                'name' => 'Shared appointment calendar',
                'visibility' => 'tenant',
                'timezone' => 'Africa/Addis_Ababa',
            ])
            ->assertCreated()
            ->json('data.id');
    }

    private function bookingPayload(string $calendarId, User $host, array $extra = []): array
    {
        return array_merge([
            'calendar_id' => $calendarId,
            'appointment_scope' => 'personal',
            'host_user_id' => $host->id,
            'title' => 'Consultation appointment',
            'description' => 'Shared appointment booking test',
            'starts_at' => '2026-11-26T10:00:00+03:00',
            'ends_at' => '2026-11-26T11:00:00+03:00',
            'timezone' => 'Africa/Addis_Ababa',
        ], $extra);
    }

    #[Test]
    public function shared_personal_appointment_can_be_requested_confirmed_and_cancelled(): void
    {
        $tenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $attendee = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requester);
        $this->grant($host, $tenant, 'calendar.view', 'calendar.update');

        Sanctum::actingAs($requester);
        $payload = $this->bookingPayload($calendarId, $host, [
            'attendee_user_ids' => [$attendee->id],
        ]);

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/availability', $payload)
            ->assertOk()
            ->assertJsonPath('data.available', true);

        $created = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'requested')
            ->assertJsonPath('data.appointment_scope', 'personal')
            ->assertJsonPath('data.event.event_type', 'appointment');

        $appointmentId = $created->json('data.id');
        $eventId = $created->json('data.event_id');

        $this->assertDatabaseHas('calendar_appointments', [
            'id' => $appointmentId,
            'tenant_id' => $tenant->id,
            'event_id' => $eventId,
            'requested_by_user_id' => $requester->id,
            'host_user_id' => $host->id,
            'status' => 'requested',
        ]);
        $this->assertDatabaseHas('calendar_attendees', [
            'event_id' => $eventId,
            'user_id' => $host->id,
            'response' => 'pending',
        ]);

        Sanctum::actingAs($host);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/confirm')
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        Sanctum::actingAs($requester);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/calendar/appointments')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $appointmentId);

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('calendar_events', ['id' => $eventId, 'status' => 'cancelled']);
        $this->assertSame(0, DB::table('calendar_reminder_outbox')
            ->where('event_id', $eventId)->where('status', 'pending')->count());
    }

    #[Test]
    public function appointment_availability_detects_participant_conflicts_and_booking_fails_closed(): void
    {
        $tenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requester);

        Sanctum::actingAs($requester);
        $payload = $this->bookingPayload($calendarId, $host);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $payload)
            ->assertCreated();

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/availability', $payload)
            ->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('data.participant_conflict_count', 1);

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $payload)
            ->assertStatus(409);

        $this->assertSame(1, DB::table('calendar_appointments')->where('tenant_id', $tenant->id)->count());
    }

    #[Test]
    public function host_can_decline_and_foreign_tenant_members_cannot_be_invited(): void
    {
        $tenant = $this->tenant();
        $foreignTenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $foreign = $this->member($foreignTenant);
        $calendarId = $this->calendar($tenant, $requester);
        $this->grant($host, $tenant, 'calendar.update');

        Sanctum::actingAs($requester);
        $payload = $this->bookingPayload($calendarId, $host);
        $created = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $payload)
            ->assertCreated();
        $appointmentId = $created->json('data.id');

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $this->bookingPayload($calendarId, $host, [
                'attendee_user_ids' => [$foreign->id],
                'starts_at' => '2026-11-27T10:00:00+03:00',
                'ends_at' => '2026-11-27T11:00:00+03:00',
            ]))
            ->assertStatus(400);

        Sanctum::actingAs($host);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/decline')
            ->assertOk()
            ->assertJsonPath('data.status', 'declined');
    }

    #[Test]
    public function all_day_calendar_holds_block_overlapping_appointment_requests(): void
    {
        $tenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requester);

        Sanctum::actingAs($requester);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/events', [
                'calendar_id' => $calendarId,
                'title' => 'Host all-day commitment',
                'all_day' => true,
                'starts_on' => '2026-11-26',
                'ends_on' => '2026-11-26',
                'attendee_user_ids' => [$host->id],
            ])
            ->assertCreated();

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/availability', $this->bookingPayload($calendarId, $host))
            ->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('data.participant_conflict_count', 1);
    }


    #[Test]
    public function appointment_reminder_offsets_enforce_distinct_seven_day_bounds_and_ten_item_limit(): void
    {
        $tenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requester);

        Sanctum::actingAs($requester);
        $base = $this->bookingPayload($calendarId, $host);

        foreach ([[0], [10081], [15, 15], [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11]] as $invalidOffsets) {
            $this->withHeader('X-Tenant-ID', (string) $tenant->id)
                ->postJson('/api/calendar/appointments', array_merge($base, [
                    'reminders' => $invalidOffsets,
                ]))
                ->assertUnprocessable();
        }

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', array_merge($base, [
                'reminders' => [1, 10080],
            ]))
            ->assertCreated();
    }

    #[Test]
    public function selected_resource_and_reminder_offsets_are_persisted_and_dispatched(): void
    {
        $tenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requester);
        $this->grant($host, $tenant, 'calendar.view', 'calendar.update');

        Sanctum::actingAs($requester);
        $resourceId = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/resources', [
                'name' => 'APT-03 acceptance room',
                'resource_type' => 'room',
                'capacity' => 6,
            ])->assertCreated()->json('data.id');

        $payload = $this->bookingPayload($calendarId, $host, [
            'resource_ids' => [$resourceId],
            'reminders' => [15, 60, 1440],
        ]);

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/availability', $payload)
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.resource_conflict_count', 0);

        $created = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $payload)
            ->assertCreated();
        $appointmentId = $created->json('data.id');
        $eventId = $created->json('data.event_id');

        $this->assertDatabaseHas('calendar_reservations', [
            'tenant_id' => $tenant->id,
            'event_id' => $eventId,
            'resource_id' => $resourceId,
        ]);

        Sanctum::actingAs($host);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/confirm')
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        app(CalendarReminderDispatcher::class)->dispatch(100);

        foreach ([15, 60, 1440] as $offset) {
            $this->assertDatabaseHas('calendar_reminder_outbox', [
                'tenant_id' => $tenant->id,
                'event_id' => $eventId,
                'recipient_user_id' => $host->id,
                'reminder_type' => 'event_start_'.$offset.'m',
                'idempotency_key' => $eventId.':'.$host->id.':event_start_'.$offset.'m',
                'status' => 'pending',
            ]);
        }
    }

    #[Test]
    public function resource_overlap_is_checked_across_personal_and_corporate_bookings(): void
    {
        $tenant = $this->tenant();
        $requesterA = $this->member($tenant);
        $hostA = $this->member($tenant);
        $requesterB = $this->member($tenant);
        $hostB = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requesterA);
        $this->grant($requesterB, $tenant, 'calendar.view', 'calendar.create', 'calendar.update');

        Sanctum::actingAs($requesterA);
        $resourceId = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/resources', [
                'name' => 'Consultation room',
                'resource_type' => 'room',
                'capacity' => 1,
            ])
            ->assertCreated()
            ->json('data.id');

        $firstPayload = $this->bookingPayload($calendarId, $hostA, [
            'resource_ids' => [$resourceId],
        ]);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $firstPayload)
            ->assertCreated();

        Sanctum::actingAs($requesterB);
        $secondPayload = $this->bookingPayload($calendarId, $hostB, [
            'resource_ids' => [$resourceId],
            'appointment_scope' => 'corporate',
            'starts_at' => '2026-11-26T10:15:00+03:00',
            'ends_at' => '2026-11-26T11:15:00+03:00',
        ]);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/availability', $secondPayload)
            ->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('data.participant_conflict_count', 0)
            ->assertJsonPath('data.resource_conflict_count', 1);

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $secondPayload)
            ->assertStatus(409);
        $this->assertSame(1, DB::table('calendar_appointments')->where('tenant_id', $tenant->id)->count());
    }

    #[Test]
    public function corporate_appointments_require_a_tenant_visible_calendar(): void
    {
        $tenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $this->grant($requester, $tenant, 'calendar.view', 'calendar.create', 'calendar.update');
        Sanctum::actingAs($requester);

        $privateCalendar = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/calendars', [
                'name' => 'Private appointment calendar',
                'visibility' => 'private',
            ])
            ->assertCreated()
            ->json('data.id');

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $this->bookingPayload($privateCalendar, $host, [
                'appointment_scope' => 'corporate',
            ]))
            ->assertStatus(400);

        $this->assertSame(0, DB::table('calendar_appointments')->where('tenant_id', $tenant->id)->count());
    }

    #[Test]
    public function confirmed_appointment_can_be_rescheduled_by_proposal_and_counterparty_acceptance(): void
    {
        $tenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $attendee = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requester);
        $this->grant($host, $tenant, 'calendar.view', 'calendar.update');

        Sanctum::actingAs($requester);
        $created = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $this->bookingPayload($calendarId, $host, [
                'attendee_user_ids' => [$attendee->id],
                'reminders' => [15, 60],
            ]))->assertCreated();
        $appointmentId = $created->json('data.id');
        $eventId = $created->json('data.event_id');

        Sanctum::actingAs($host);
        $confirmed = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/confirm')
            ->assertOk()->assertJsonPath('data.status', 'confirmed');
        $appointmentVersion = $confirmed->json('data.version');
        $eventVersion = $confirmed->json('data.event.version');
        $originalStart = DB::table('calendar_events')->where('id', $eventId)->value('starts_at');

        Sanctum::actingAs($requester);
        $proposal = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals', [
                'starts_at' => '2026-11-28T10:00:00+03:00',
                'ends_at' => '2026-11-28T11:00:00+03:00',
                'expected_appointment_version' => $appointmentVersion,
                'expected_event_version' => $eventVersion,
                'reason' => 'Schedule adjustment',
            ])->assertCreated()->assertJsonPath('data.status', 'pending');
        $proposalId = $proposal->json('data.id');

        $this->assertSame(3, DB::table('calendar_appointment_notification_outbox')
            ->where('proposal_id', $proposalId)->where('action', 'proposed')->where('status', 'pending')->count());
        $persistedStart = DB::table('calendar_events')->where('id', $eventId)->value('starts_at');
        $this->assertTrue(
            \Carbon\Carbon::parse($persistedStart)->equalTo(\Carbon\Carbon::parse($originalStart)),
            'The rejected reschedule must preserve the original instant, independent of database timestamp formatting.',
        );
        $this->assertDatabaseHas('calendar_appointment_reschedule_proposals', [
            'id' => $proposalId, 'appointment_id' => $appointmentId, 'status' => 'pending',
        ]);

        Sanctum::actingAs($host);
        $accepted = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals/'.$proposalId.'/accept')
            ->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertSame($eventId, $accepted->json('data.event_id'));
        $this->assertSame(3, (int) $accepted->json('data.version'));
        $this->assertSame(2, (int) $accepted->json('data.event.version'));
        $this->assertSame('2026-11-28T07:00:00.000000Z', $accepted->json('data.event.starts_at'));

        $this->assertDatabaseHas('calendar_appointment_reschedule_proposals', [
            'id' => $proposalId, 'status' => 'accepted', 'responded_by_user_id' => $host->id,
        ]);
        $this->assertSame(3, DB::table('calendar_appointment_notification_outbox')
            ->where('proposal_id', $proposalId)->where('action', 'accepted')->where('status', 'pending')->count());
        $dispatch = app(CalendarReminderDispatcher::class)->dispatch(100);
        $this->assertSame(6, $dispatch['delivered']);
        $this->assertSame(6, DB::table('calendar_appointment_notification_outbox')
            ->where('proposal_id', $proposalId)->where('status', 'delivered')->count());
        $this->assertSame(0, DB::table('calendar_reminder_outbox')->where('event_id', $eventId)
            ->where('status', 'pending')->where('idempotency_key', $eventId.':'.$host->id.':event_start_15m')->count());
        $this->assertGreaterThan(0, DB::table('calendar_reminder_outbox')->where('event_id', $eventId)
            ->where('status', 'pending')->where('idempotency_key', 'like', '%:reschedule:v2')->count());
    }

    #[Test]
    public function only_one_pending_proposal_is_allowed_and_declined_or_withdrawn_proposals_preserve_the_booking(): void
    {
        $tenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requester);
        $this->grant($host, $tenant, 'calendar.view', 'calendar.update');

        Sanctum::actingAs($requester);
        $created = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $this->bookingPayload($calendarId, $host))
            ->assertCreated();
        $appointmentId = $created->json('data.id');
        $eventId = $created->json('data.event_id');

        Sanctum::actingAs($host);
        $confirmed = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/confirm')->assertOk();
        $appointmentVersion = $confirmed->json('data.version');
        $eventVersion = $confirmed->json('data.event.version');

        Sanctum::actingAs($requester);
        $payload = [
            'starts_at' => '2026-11-29T10:00:00+03:00',
            'ends_at' => '2026-11-29T11:00:00+03:00',
            'expected_appointment_version' => $appointmentVersion,
            'expected_event_version' => $eventVersion,
        ];
        $proposal = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals', $payload)
            ->assertCreated();
        $proposalId = $proposal->json('data.id');

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals', $payload)
            ->assertStatus(409);

        Sanctum::actingAs($host);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals/'.$proposalId.'/decline')
            ->assertOk()->assertJsonPath('data.status', 'declined');

        Sanctum::actingAs($requester);
        $second = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals', $payload)
            ->assertCreated();
        $secondId = $second->json('data.id');
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals/'.$secondId.'/withdraw')
            ->assertOk()->assertJsonPath('data.status', 'withdrawn');

        $this->assertDatabaseHas('calendar_appointments', ['id' => $appointmentId, 'status' => 'confirmed']);
        $this->assertDatabaseHas('calendar_events', ['id' => $eventId, 'starts_at' => '2026-11-26 07:00:00']);
    }

    #[Test]
    public function stale_proposal_cannot_overwrite_a_changed_calendar_event(): void
    {
        $tenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requester);
        $this->grant($host, $tenant, 'calendar.view', 'calendar.update');

        Sanctum::actingAs($requester);
        $created = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $this->bookingPayload($calendarId, $host))
            ->assertCreated();
        $appointmentId = $created->json('data.id');
        $eventId = $created->json('data.event_id');

        Sanctum::actingAs($host);
        $confirmed = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/confirm')->assertOk();
        $appointmentVersion = $confirmed->json('data.version');
        $eventVersion = $confirmed->json('data.event.version');

        Sanctum::actingAs($requester);
        $proposal = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals', [
                'starts_at' => '2026-11-30T10:00:00+03:00',
                'ends_at' => '2026-11-30T11:00:00+03:00',
                'expected_appointment_version' => $appointmentVersion,
                'expected_event_version' => $eventVersion,
            ])->assertCreated();
        $proposalId = $proposal->json('data.id');
        $oldStart = DB::table('calendar_events')->where('id', $eventId)->value('starts_at');

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->patchJson('/api/calendar/events/'.$eventId, [
                'version' => $eventVersion,
                'title' => 'Updated appointment title',
            ])->assertOk();

        Sanctum::actingAs($host);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals/'.$proposalId.'/accept')
            ->assertStatus(409);

        $this->assertDatabaseHas('calendar_events', ['id' => $eventId, 'starts_at' => $oldStart]);
        $this->assertDatabaseHas('calendar_appointment_reschedule_proposals', ['id' => $proposalId, 'status' => 'pending']);
    }


    #[Test]
    public function accepted_reschedule_preserves_reservation_identity_and_moves_its_interval_atomically(): void
    {
        $tenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requester);
        $this->grant($host, $tenant, 'calendar.view', 'calendar.update');

        Sanctum::actingAs($requester);
        $resourceId = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/resources', [
                'name' => 'APT-02 move room',
                'resource_type' => 'room',
                'capacity' => 1,
            ])->assertCreated()->json('data.id');
        $created = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $this->bookingPayload($calendarId, $host, [
                'resource_ids' => [$resourceId],
            ]))->assertCreated();
        $appointmentId = $created->json('data.id');
        $eventId = $created->json('data.event_id');
        $reservation = DB::table('calendar_reservations')->where('event_id', $eventId)->first();

        Sanctum::actingAs($host);
        $confirmed = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/confirm')->assertOk();
        Sanctum::actingAs($requester);
        $proposal = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals', [
                'starts_at' => '2026-11-28T10:00:00+03:00',
                'ends_at' => '2026-11-28T11:00:00+03:00',
                'expected_appointment_version' => $confirmed->json('data.version'),
                'expected_event_version' => $confirmed->json('data.event.version'),
            ])->assertCreated();
        $proposalId = $proposal->json('data.id');

        Sanctum::actingAs($host);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals/'.$proposalId.'/accept')
            ->assertOk();

        $moved = DB::table('calendar_reservations')->where('event_id', $eventId)->first();
        $this->assertSame($reservation->id, $moved->id);
        $this->assertSame('2026-11-28 07:00:00', $moved->starts_at);
        $this->assertSame('2026-11-28 08:00:00', $moved->ends_at);
        $this->assertSame(2, (int) $moved->version);
    }

    #[Test]
    public function acceptance_rechecks_resource_conflicts_and_preserves_original_schedule_on_conflict(): void
    {
        $tenant = $this->tenant();
        $requesterA = $this->member($tenant);
        $hostA = $this->member($tenant);
        $requesterB = $this->member($tenant);
        $hostB = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requesterA);
        $this->grant($hostA, $tenant, 'calendar.view', 'calendar.update');
        $this->grant($requesterB, $tenant, 'calendar.view', 'calendar.create', 'calendar.update');
        $this->grant($hostB, $tenant, 'calendar.view', 'calendar.update');

        Sanctum::actingAs($requesterA);
        $resourceId = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/resources', [
                'name' => 'APT-02 contested room',
                'resource_type' => 'room',
                'capacity' => 1,
            ])->assertCreated()->json('data.id');
        $first = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $this->bookingPayload($calendarId, $hostA, [
                'resource_ids' => [$resourceId],
            ]))->assertCreated();
        $appointmentId = $first->json('data.id');
        $eventId = $first->json('data.event_id');

        Sanctum::actingAs($hostA);
        $confirmed = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/confirm')->assertOk();
        Sanctum::actingAs($requesterA);
        $proposal = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals', [
                'starts_at' => '2026-11-28T10:00:00+03:00',
                'ends_at' => '2026-11-28T11:00:00+03:00',
                'expected_appointment_version' => $confirmed->json('data.version'),
                'expected_event_version' => $confirmed->json('data.event.version'),
            ])->assertCreated();
        $proposalId = $proposal->json('data.id');
        $originalStart = DB::table('calendar_events')->where('id', $eventId)->value('starts_at');
        $originalReservation = DB::table('calendar_reservations')->where('event_id', $eventId)->first();

        Sanctum::actingAs($requesterB);
        $secondPayload = $this->bookingPayload($calendarId, $hostB, [
            'resource_ids' => [$resourceId],
            'starts_at' => '2026-11-28T10:00:00+03:00',
            'ends_at' => '2026-11-28T11:00:00+03:00',
        ]);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $secondPayload)->assertCreated();

        Sanctum::actingAs($hostA);
        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals/'.$proposalId.'/accept')
            ->assertStatus(409);

        $persistedStart = DB::table('calendar_events')->where('id', $eventId)->value('starts_at');
        $this->assertTrue(
            Carbon::parse($originalStart, 'UTC')->equalTo(Carbon::parse($persistedStart, 'UTC')),
            'A rejected reschedule must preserve the original event instant.',
        );
        $unchangedReservation = DB::table('calendar_reservations')->where('id', $originalReservation->id)->first();
        $this->assertSame($originalReservation->starts_at, $unchangedReservation->starts_at);
        $this->assertSame($originalReservation->ends_at, $unchangedReservation->ends_at);
        $this->assertDatabaseHas('calendar_appointment_reschedule_proposals', ['id' => $proposalId, 'status' => 'pending']);
    }

    #[Test]
    public function cancelling_an_appointment_with_a_pending_proposal_withdraws_and_notifies_parties(): void
    {
        $tenant = $this->tenant();
        $requester = $this->member($tenant);
        $host = $this->member($tenant);
        $calendarId = $this->calendar($tenant, $requester);
        $this->grant($host, $tenant, 'calendar.view', 'calendar.update');

        Sanctum::actingAs($requester);
        $created = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments', $this->bookingPayload($calendarId, $host))
            ->assertCreated();
        $appointmentId = $created->json('data.id');
        Sanctum::actingAs($host);
        $confirmed = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/confirm')->assertOk();

        Sanctum::actingAs($requester);
        $proposal = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/reschedule-proposals', [
                'starts_at' => '2026-11-28T10:00:00+03:00',
                'ends_at' => '2026-11-28T11:00:00+03:00',
                'expected_appointment_version' => $confirmed->json('data.version'),
                'expected_event_version' => $confirmed->json('data.event.version'),
            ])->assertCreated();
        $proposalId = $proposal->json('data.id');

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/calendar/appointments/'.$appointmentId.'/cancel')
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('calendar_appointment_reschedule_proposals', [
            'id' => $proposalId, 'status' => 'withdrawn', 'responded_by_user_id' => $requester->id,
        ]);
        $this->assertSame(2, DB::table('calendar_appointment_notification_outbox')
            ->where('proposal_id', $proposalId)->where('action', 'withdrawn')->count());
    }

}
