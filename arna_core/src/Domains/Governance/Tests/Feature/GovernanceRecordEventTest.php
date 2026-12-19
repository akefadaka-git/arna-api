<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceBody;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceRecordEvent;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceRecordEventService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class GovernanceRecordEventTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $actor;
    private int $meetingId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'record-events-' . uniqid(),
            'name_am' => 'የመዝገብ ሙከራ',
            'name_en' => 'Record Events Test',
            'domain' => 'record-events-' . uniqid() . '.test',
            'is_active' => true,
        ]);

        $this->actor = User::create([
            'email' => 'record-events-' . uniqid() . '@test.local',
            'password' => bcrypt('password'),
            'first_name_en' => 'Record',
            'father_name_en' => 'Actor',
            'default_tenant_id' => $this->tenant->id,
            'locale' => 'am',
            'is_active' => true,
        ]);
        $this->actor->tenants()->attach($this->tenant->id, ['joined_at' => now()]);

        foreach (['governance.meeting.view', 'governance.meeting.manage'] as $slug) {
            $permission = Permission::create([
                'slug' => $slug,
                'name_am' => 'የስብሰባ ፈቃድ',
                'name_en' => $slug,
                'description_am' => 'የስብሰባ ፈቃድ',
                'description_en' => $slug,
                'category' => 'governance',
                'scope' => 'tenant',
                'tenant_id' => null,
                'application_id' => null,
                'is_active' => true,
                'is_system' => true,
            ]);
            $this->actor->permissions()->attach($permission->id);
        }
        $this->actor->load('permissions');

        $body = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'RECORD-BOARD-' . strtoupper(substr(uniqid(), -5)),
            'body_type' => 'board',
            'name_am' => 'ቦርድ',
            'name_en' => 'Board',
            'is_active' => true,
        ]);

        $this->meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $body->id,
            'meeting_code' => 'RECORD-' . strtoupper(substr(uniqid(), -5)),
            'meeting_kind' => 'board',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'status' => 'scheduled',
            'created_by' => $this->actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->app->instance('tenant', $this->tenant);
        $this->app->instance('arna.tenant', $this->tenant);
        $this->app->instance('current_tenant', $this->tenant);
        Sanctum::actingAs($this->actor, ['*']);
    }

    public function test_lifecycle_transition_is_written_to_the_shared_record_history(): void
    {
        $headers = [
            'X-Tenant-ID' => (string) $this->tenant->id,
            'Idempotency-Key' => 'record-events-start-' . uniqid(),
        ];

        $this->withHeaders($headers)
            ->postJson(route('api.governance.meetings.lifecycle.start', ['meeting' => $this->meetingId]), [
                'expected_version' => 0,
            ])
            ->assertOk();

        $this->withHeaders($headers)
            ->getJson(route('api.governance.records.meeting-events.index', ['meeting' => $this->meetingId]))
            ->assertOk()
            ->assertJsonPath('data.0.record_type', 'meeting')
            ->assertJsonPath('data.0.record_id', $this->meetingId)
            ->assertJsonPath('data.0.record_version', 1)
            ->assertJsonPath('data.0.event_type', 'meeting.lifecycle.start')
            ->assertJsonPath('data.0.actor_id', $this->actor->id);
    }

    public function test_repeating_the_same_request_returns_the_original_transition_without_duplicate_events(): void
    {
        $headers = [
            'X-Tenant-ID' => (string) $this->tenant->id,
            'Idempotency-Key' => 'record-events-retry-' . uniqid(),
        ];
        $payload = ['expected_version' => 0];
        $url = route('api.governance.meetings.lifecycle.start', ['meeting' => $this->meetingId]);

        $this->withHeaders($headers)->postJson($url, $payload)
            ->assertOk()->assertJsonPath('data.version', 1);
        $this->withHeaders($headers)->postJson($url, $payload)
            ->assertOk()->assertJsonPath('data.version', 1);

        $this->assertDatabaseCount('governance_record_events', 1);
        $this->assertDatabaseCount('governance_meeting_activity', 1);
        $this->assertDatabaseHas('governance_record_events', [
            'tenant_id' => $this->tenant->id,
            'idempotency_key' => $headers['Idempotency-Key'],
        ]);
    }

    public function test_reusing_an_idempotency_key_for_a_different_request_is_rejected(): void
    {
        $headers = [
            'X-Tenant-ID' => (string) $this->tenant->id,
            'Idempotency-Key' => 'record-events-conflict-' . uniqid(),
        ];

        $this->withHeaders($headers)
            ->postJson(route('api.governance.meetings.lifecycle.start', ['meeting' => $this->meetingId]), [
                'expected_version' => 0,
            ])->assertOk();

        $this->withHeaders($headers)
            ->postJson(route('api.governance.meetings.lifecycle.cancel', ['meeting' => $this->meetingId]), [
                'expected_version' => 0,
                'reason' => 'A different operation.',
            ])->assertConflict();

        $this->assertDatabaseCount('governance_record_events', 1);
    }

    public function test_record_history_is_not_visible_across_tenant_boundaries(): void
    {
        $otherTenant = Tenant::create([
            'slug' => 'record-events-other-' . uniqid(),
            'name_am' => 'ሌላ',
            'name_en' => 'Other',
            'domain' => 'record-events-other-' . uniqid() . '.test',
            'is_active' => true,
        ]);
        $this->actor->tenants()->attach($otherTenant->id, ['joined_at' => now()]);

        $this->withHeaders(['X-Tenant-ID' => (string) $otherTenant->id])
            ->getJson(route('api.governance.records.meeting-events.index', ['meeting' => $this->meetingId]))
            ->assertNotFound();
    }

    public function test_stale_event_version_is_rejected(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];
        $this->withHeaders($headers)
            ->postJson(route('api.governance.meetings.lifecycle.start', ['meeting' => $this->meetingId]), [
                'expected_version' => 0,
            ])
            ->assertOk();

        $this->expectException(ConflictHttpException::class);
        DB::transaction(function (): void {
            app(GovernanceRecordEventService::class)->append(
                tenantId: (int) $this->tenant->id,
                recordType: 'meeting',
                recordId: $this->meetingId,
                meetingId: $this->meetingId,
                expectedVersion: 0,
                eventType: 'meeting.lifecycle.duplicate',
                actorId: (int) $this->actor->id,
                idempotencyKey: 'record-events-stale-direct-' . uniqid(),
                requestFingerprint: str_repeat('a', 64),
            );
        });
    }

    public function test_event_model_rejects_mutation(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];
        $this->withHeaders($headers)
            ->postJson(route('api.governance.meetings.lifecycle.start', ['meeting' => $this->meetingId]), [
                'expected_version' => 0,
            ])
            ->assertOk();

        $event = GovernanceRecordEvent::query()->firstOrFail();
        $this->expectException(LogicException::class);
        $event->event_type = 'rewritten';
        $event->save();
    }

    public function test_event_model_rejects_deletion(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];
        $this->withHeaders($headers)
            ->postJson(route('api.governance.meetings.lifecycle.start', ['meeting' => $this->meetingId]), [
                'expected_version' => 0,
            ])
            ->assertOk();

        $event = GovernanceRecordEvent::query()->firstOrFail();
        $this->expectException(LogicException::class);
        $event->delete();
    }

    public function test_history_endpoint_requires_meeting_view_permission(): void
    {
        $unprivileged = User::create([
            'email' => 'record-events-unprivileged-' . uniqid() . '@test.local',
            'password' => bcrypt('password'),
            'first_name_en' => 'No',
            'father_name_en' => 'Permission',
            'default_tenant_id' => $this->tenant->id,
            'locale' => 'am',
            'is_active' => true,
        ]);
        $unprivileged->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        Sanctum::actingAs($unprivileged, ['*']);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->getJson(route('api.governance.records.meeting-events.index', ['meeting' => $this->meetingId]))
            ->assertForbidden();
    }
}
