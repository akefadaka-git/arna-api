<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceBody;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class GovernanceMeetingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $actor;
    private User $unprivileged;
    private int $meetingId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'meeting-lifecycle-' . uniqid(),
            'name_am' => 'የስብሰባ ሙከራ',
            'name_en' => 'Meeting Lifecycle Test',
            'domain' => 'meeting-lifecycle.test',
            'is_active' => true,
        ]);

        $this->actor = User::create([
            'email' => 'lifecycle-' . uniqid() . '@meeting.test',
            'password' => bcrypt('password'),
            'first_name_en' => 'Lifecycle',
            'father_name_en' => 'Actor',
            'default_tenant_id' => $this->tenant->id,
            'locale' => 'am',
            'is_active' => true,
        ]);
        $this->actor->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $appPermission = Permission::firstOrCreate(
            ['slug' => 'app.governance.access'],
            [
                'name_en' => 'Access Governance',
                'category' => 'app_access',
                'scope' => 'application',
                'tenant_id' => null,
                'application_id' => null,
                'is_active' => true,
                'is_system' => true,
            ],
        );
        if (! $this->actor->permissions()->whereKey($appPermission->id)->exists()) {
            $this->actor->permissions()->attach($appPermission->id, ['assigned_at' => now()]);
        }
        $this->grantApplicationAccess($this->actor, 'governance');
        $this->grantApplicationAccess($this->actor, 'governance');

        $permission = Permission::create([
            'slug' => 'governance.meeting.manage',
            'name_am' => 'ስብሰባዎችን ማስተዳደር',
            'name_en' => 'Manage meetings',
            'description_am' => 'ስብሰባዎችን ማስተዳደር',
            'description_en' => 'Manage meetings',
            'category' => 'governance',
            'scope' => 'tenant',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
            'is_system' => true,
        ]);
        $this->actor->permissions()->attach($permission->id);
        $this->actor->load('permissions');

        $this->unprivileged = User::create([
            'email' => 'unprivileged-' . uniqid() . '@meeting.test',
            'password' => bcrypt('password'),
            'first_name_en' => 'Unprivileged',
            'father_name_en' => 'Actor',
            'default_tenant_id' => $this->tenant->id,
            'locale' => 'am',
            'is_active' => true,
        ]);
        $this->unprivileged->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $appPermission = Permission::firstOrCreate(
            ['slug' => 'app.governance.access'],
            [
                'name_en' => 'Access Governance',
                'category' => 'app_access',
                'scope' => 'application',
                'tenant_id' => null,
                'application_id' => null,
                'is_active' => true,
                'is_system' => true,
            ],
        );
        if (! $this->unprivileged->permissions()->whereKey($appPermission->id)->exists()) {
            $this->unprivileged->permissions()->attach($appPermission->id, ['assigned_at' => now()]);
        }
        $this->grantApplicationAccess($this->unprivileged, 'governance');
        $this->grantApplicationAccess($this->unprivileged, 'governance');

        $body = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'LIFECYCLE-' . strtoupper(substr(uniqid(), -6)),
            'body_type' => 'board',
            'name_am' => 'ቦርድ',
            'name_en' => 'Board',
            'is_active' => true,
        ]);

        $this->meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $body->id,
            'meeting_code' => 'LIFE-' . strtoupper(substr(uniqid(), -6)),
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

    public function test_meeting_lifecycle_start_adjourn_resume_complete_is_versioned_and_audited(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];

        $this->withHeaders($headers)->postJson($this->endpoint('start'), ['expected_version' => 0])
            ->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.version', 1);

        $this->withHeaders($headers)->postJson($this->endpoint('adjourn'), ['expected_version' => 1])
            ->assertOk()->assertJsonPath('data.status', 'adjourned')->assertJsonPath('data.version', 2);

        $this->withHeaders($headers)->postJson($this->endpoint('resume'), ['expected_version' => 2])
            ->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.version', 3);

        $this->withHeaders($headers)->postJson($this->endpoint('complete'), ['expected_version' => 3])
            ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.version', 4);

        $this->assertDatabaseHas('governance_meetings', [
            'id' => $this->meetingId,
            'tenant_id' => $this->tenant->id,
            'version' => 4,
        ]);
        $meeting = DB::table('governance_meetings')->where('id', $this->meetingId)->first();
        $this->assertNotNull($meeting->actual_started_at);
        $this->assertNotNull($meeting->actual_ended_at);
        $this->assertDatabaseHas('governance_meeting_activity', [
            'meeting_id' => $this->meetingId,
            'action' => 'meeting.complete',
            'actor_id' => $this->actor->id,
        ]);
    }

    public function test_stale_version_and_invalid_transition_are_rejected_without_mutation(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];

        $this->withHeaders($headers)->postJson($this->endpoint('start'), ['expected_version' => 0])->assertOk();
        $this->withHeaders($headers)->postJson($this->endpoint('complete'), ['expected_version' => 0])->assertConflict();
        $this->withHeaders($headers)->postJson($this->endpoint('start'), ['expected_version' => 1])->assertConflict();

        $this->assertDatabaseHas('governance_meetings', [
            'id' => $this->meetingId,
            'status' => 'in_progress',
            'version' => 1,
        ]);
    }

    public function test_cancellation_requires_reason_and_records_actor(): void
    {
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];

        $this->withHeaders($headers)->postJson($this->endpoint('cancel'), [
            'expected_version' => 0,
        ])->assertUnprocessable();

        $this->withHeaders($headers)->postJson($this->endpoint('cancel'), [
            'expected_version' => 0,
            'reason' => 'Meeting withdrawn by the authorized body.',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('governance_meetings', [
            'id' => $this->meetingId,
            'cancelled_by' => $this->actor->id,
            'cancellation_reason' => 'Meeting withdrawn by the authorized body.',
            'version' => 1,
        ]);
    }


    public function test_lifecycle_requires_dedicated_meeting_manage_permission(): void
    {
        Sanctum::actingAs($this->unprivileged, ['*']);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson($this->endpoint('start'), ['expected_version' => 0])
            ->assertForbidden();

        $this->assertDatabaseHas('governance_meetings', [
            'id' => $this->meetingId,
            'status' => 'scheduled',
            'version' => 0,
        ]);
    }

    public function test_lifecycle_cannot_access_meeting_through_another_tenant_context(): void
    {
        $otherTenant = Tenant::create([
            'slug' => 'meeting-other-' . uniqid(),
            'name_am' => 'ሌላ ቴናንት',
            'name_en' => 'Other Tenant',
            'domain' => 'meeting-other-' . uniqid() . '.test',
            'is_active' => true,
        ]);
        $this->actor->tenants()->attach($otherTenant->id, ['joined_at' => now()]);

        $this->withHeaders(['X-Tenant-ID' => (string) $otherTenant->id])
            ->postJson($this->endpoint('start'), ['expected_version' => 0])
            ->assertNotFound();

        $this->assertDatabaseHas('governance_meetings', [
            'id' => $this->meetingId,
            'tenant_id' => $this->tenant->id,
            'status' => 'scheduled',
        ]);
    }

    private function endpoint(string $action): string
    {
        return route('api.governance.meetings.lifecycle.' . $action, ['meeting' => $this->meetingId]);
    }
}
