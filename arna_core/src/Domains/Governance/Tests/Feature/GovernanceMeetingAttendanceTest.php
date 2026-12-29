<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceBody;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class GovernanceMeetingAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;
    private User $plainUser;
    private GovernanceBody $board;
    private int $directorMembershipId;
    private int $shareholderId;
    private Permission $bodyManagePermission;
    private Permission $proxySubmitPermission;
    private Permission $proxyReviewPermission;
    private Permission $proxyApprovePermission;
    private Permission $proxyRejectPermission;
    private Permission $proxyCreateOwnPermission;
    private Permission $proxyViewOwnPermission;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'slug' => 'meeting-tenant',
            'name_am' => 'የስብሰባ ቴናንት',
            'name_en' => 'Meeting Tenant',
            'domain' => 'meeting.test',
            'is_active' => true,
        ]);

        $view = $this->createPermission('governance.body.view');
        $meetingView = $this->createPermission('governance.meeting.view');
        $meetingCreate = $this->createPermission('governance.meeting.create');
        $this->bodyManagePermission = $this->createPermission('governance.body.manage');
        $this->proxySubmitPermission = $this->createPermission('governance.proxy.submit');
        $this->proxyReviewPermission = $this->createPermission('governance.proxy.review');
        $this->proxyApprovePermission = $this->createPermission('governance.proxy.approve');
        $this->proxyRejectPermission = $this->createPermission('governance.proxy.reject');
        $this->proxyCreateOwnPermission = $this->createPermission('governance.proxy.create_own');
        $this->proxyViewOwnPermission = $this->createPermission('governance.proxy.view_own');

        $this->admin = $this->createUser('meeting-admin');
        $this->admin->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $this->admin->permissions()->attach([$view->id, $meetingView->id, $meetingCreate->id, $this->bodyManagePermission->id, $this->proxySubmitPermission->id, $this->proxyReviewPermission->id, $this->proxyApprovePermission->id, $this->proxyRejectPermission->id, $this->proxyCreateOwnPermission->id, $this->proxyViewOwnPermission->id]);
        $this->grantTenantScopedPermissions($this->admin, $this->tenant, $this->admin->permissions()->pluck('id')->all());
        $this->admin->load('permissions');

        $this->plainUser = $this->createUser('meeting-plain');
        $this->plainUser->tenants()->attach($this->tenant->id, ['joined_at' => now()]);

        $this->board = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'MEETING-BOARD',
            'body_type' => 'board',
            'name_am' => 'የማሌ ዓርና ቦርድ',
            'name_en' => 'Maale Arna Board',
            'is_active' => true,
        ]);

        $director = $this->createUser('meeting-director');
        $director->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $positionId = (int) DB::table('governance_positions')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $this->board->id,
            'code' => 'DIRECTOR',
            'name_am' => 'ዳይሬክተር',
            'name_en' => 'Director',
            'is_voting' => true,
            'is_officer' => true,
            'sort_order' => 1,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->directorMembershipId = (int) DB::table('governance_memberships')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $this->board->id,
            'governance_position_id' => $positionId,
            'user_id' => $director->id,
            'member_name_am' => 'ዳይሬክተር',
            'member_name_en' => 'Director',
            'start_date' => now()->toDateString(),
            'status' => 'active',
            'is_ex_officio' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'shareholder_number' => 'SH-000027',
            'shareholder_type' => 'individual',
            'first_name_am' => 'ባለአክሲዮን',
            'first_name_en' => 'Shareholder',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->app->instance('tenant', $this->tenant);
        $this->app->instance('arna.tenant', $this->tenant);
        $this->app->instance('current_tenant', $this->tenant);
    }

    public function test_meeting_creation_is_tenant_scoped_and_audited(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $assembly = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'MEETING-GA',
            'body_type' => 'assembly',
            'name_am' => 'ጠቅላላ ጉባኤ',
            'name_en' => 'General Assembly',
            'is_active' => true,
        ]);
        $response = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.store'), [
                'governance_body_id' => $assembly->id,
                'meeting_code' => 'GA-2019-001',
                'meeting_kind' => 'general_assembly',
                'title_am' => 'ዓመታዊ ጠቅላላ ጉባኤ',
                'starts_at' => now()->addDays(10)->setTime(9, 0)->toDateTimeString(),
            ]);

        $response->assertCreated()->assertJsonPath('success', true);
        $meetingId = (int) $response->json('data.id');
        $this->assertDatabaseHas('governance_meetings', [
            'id' => $meetingId,
            'tenant_id' => $this->tenant->id,
            'meeting_code' => 'GA-2019-001',
        ]);
        $this->assertDatabaseHas('governance_meeting_activity', [
            'meeting_id' => $meetingId,
            'tenant_id' => $this->tenant->id,
            'action' => 'meeting.created',
            'actor_id' => $this->admin->id,
        ]);
    }

    public function test_arrival_at_or_before_meeting_start_is_not_late(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $meetingId = $this->createMeeting('BOARD-ON-TIME');
        $startsAt = now()->addDays(2)->setTime(9, 0);
        $response = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.attendance.store', ['meeting' => $meetingId]), [
                'subject_type' => 'director',
                'subject_id' => $this->directorMembershipId,
                'attendance_status' => 'late',
                'arrived_at' => $startsAt->toDateTimeString(),
            ]);
        $response->assertCreated()->assertJsonPath('data.attendance_status', 'present');
    }

    public function test_late_penalty_is_flat_fifty_birr_not_hourly(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $meetingId = $this->createMeeting('BOARD-LATE');
        $startsAt = now()->addDays(2)->setTime(9, 0);

        $attendance = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.attendance.store', ['meeting' => $meetingId]), [
                'subject_type' => 'director',
                'subject_id' => $this->directorMembershipId,
                'attendance_status' => 'present',
                'arrived_at' => $startsAt->addMinutes(5)->toDateTimeString(),
            ])->assertCreated()->assertJsonPath('data.attendance_status', 'late');

        $attendanceId = (int) $attendance->json('data.id');
        $penalty = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.penalties.store', ['meeting' => $meetingId]), [
                'attendance_id' => $attendanceId,
                'penalty_type' => 'late',
            ])->assertCreated();

        $this->assertSame(5000, (int) $penalty->json('data.amount_cents'));
        $this->assertSame('ETB', $penalty->json('data.currency'));
    }

    public function test_absence_penalty_is_three_hundred_birr_and_requires_absent_status(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $assembly = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'MEETING-GA-ABSENT',
            'body_type' => 'assembly',
            'name_am' => 'ጠቅላላ ጉባኤ',
            'name_en' => 'General Assembly',
            'is_active' => true,
        ]);
        $meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $assembly->id,
            'meeting_code' => 'GA-ABSENT',
            'meeting_kind' => 'general_assembly',
            'starts_at' => now()->addDays(2)->setTime(9, 0)->toDateTimeString(),
            'status' => 'scheduled',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $attendance = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.attendance.store', ['meeting' => $meetingId]), [
                'subject_type' => 'shareholder',
                'subject_id' => $this->shareholderId,
                'attendance_status' => 'absent',
            ])->assertCreated();

        $penalty = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.penalties.store', ['meeting' => $meetingId]), [
                'attendance_id' => (int) $attendance->json('data.id'),
                'penalty_type' => 'absence',
            ])->assertCreated();

        $this->assertSame(30000, (int) $penalty->json('data.amount_cents'));
    }

    public function test_general_assembly_proxy_can_be_a_non_shareholder_without_an_arna_user_account(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $assembly = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'MEETING-GA-PROXY',
            'body_type' => 'assembly',
            'name_am' => 'ጠቅላላ ጉባኤ',
            'name_en' => 'General Assembly',
            'is_active' => true,
        ]);
        $shareholderId = $this->shareholderId;
        $meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $assembly->id,
            'meeting_code' => 'GA-EXTERNAL-PROXY',
            'meeting_kind' => 'general_assembly',
            'starts_at' => now()->addDays(5)->setTime(9, 0)->toDateTimeString(),
            'status' => 'scheduled',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.proxies.store', ['meeting' => $meetingId]), [
                'principal_type' => 'shareholder',
                'principal_id' => $shareholderId,
                'proxy_name_am' => 'ውክልና ተወካይ',
                'proxy_reference' => 'ID-EXTERNAL-01',
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.proxy_user_id', null)
            ->assertJsonPath('data.proxy_name_am', 'ውክልና ተወካይ')
            ->assertJsonPath('data.status', 'submitted');
    }

    public function test_proxy_submitter_cannot_review_own_submission_but_independent_reviewer_can(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $assembly = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'MEETING-GA-PROXY-REVIEW',
            'body_type' => 'assembly',
            'name_am' => 'ጠቅላላ ጉባኤ',
            'name_en' => 'General Assembly',
            'is_active' => true,
        ]);
        $meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $assembly->id,
            'meeting_code' => 'GA-PROXY-REVIEW',
            'meeting_kind' => 'general_assembly',
            'starts_at' => now()->addDays(5)->setTime(9, 0)->toDateTimeString(),
            'status' => 'scheduled',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $submitted = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.proxies.store', ['meeting' => $meetingId]), [
                'principal_type' => 'shareholder',
                'principal_id' => $this->shareholderId,
                'proxy_name_am' => 'ውክልና ተወካይ',
                'proxy_reference' => 'ID-SELF-REVIEW-01',
            ])->assertCreated();
        $proxyId = (int) $submitted->json('data.id');

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->patchJson(route('api.governance.proxies.review', ['proxy' => $proxyId]), [
                'decision' => 'approved',
                'reason' => 'Self-review must be rejected.',
            ])->assertConflict();

        $reviewer = $this->createUser('proxy-reviewer');
        $reviewer->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $reviewer->permissions()->attach([$this->proxyReviewPermission->id, $this->proxyApprovePermission->id]);
        $this->grantTenantScopedPermissions($reviewer, $this->tenant, $reviewer->permissions()->pluck('id')->all());
        $reviewer->load('permissions');
        Sanctum::actingAs($reviewer, ['*']);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->patchJson(route('api.governance.proxies.review', ['proxy' => $proxyId]), [
                'decision' => 'approved',
                'reason' => 'Reviewed by an independent governance officer.',
            ])->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_proxy_permission_seeder_registers_distinct_verification_and_approval_capabilities(): void
    {
        (new \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyPermissionsSeeder())->run();

        foreach ([
            'governance.proxy.view',
            'governance.proxy.view_own',
            'governance.proxy.verify_identity',
            'governance.proxy.verify_document',
            'governance.proxy.review',
            'governance.proxy.approve',
            'governance.proxy.reject',
        ] as $slug) {
            $this->assertDatabaseHas('permissions', [
                'slug' => $slug,
                'scope' => 'tenant',
                'is_active' => true,
            ]);
        }

        $before = Permission::query()->where('slug', 'like', 'governance.proxy.%')->count();
        (new \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyPermissionsSeeder())->run();
        $after = Permission::query()->where('slug', 'like', 'governance.proxy.%')->count();
        $this->assertSame($before, $after, 'Proxy permission seeding must be idempotent.');
    }

    public function test_proxy_review_permission_does_not_imply_approval_permission(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $meetingId = $this->createMeeting('BOARD-PROXY-REVIEW-ONLY');
        $submitted = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.proxies.store', ['meeting' => $meetingId]), [
                'principal_type' => 'director',
                'principal_id' => $this->directorMembershipId,
                'proxy_user_id' => $this->createDirectorUserForProxy()->id,
            ])->assertCreated();
        $proxyId = (int) $submitted->json('data.id');

        $reviewer = $this->createUser('proxy-review-only');
        $reviewer->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $reviewer->permissions()->attach($this->proxyReviewPermission->id);
        $this->grantTenantScopedPermissions($reviewer, $this->tenant, $reviewer->permissions()->pluck('id')->all());
        $reviewer->load('permissions');
        Sanctum::actingAs($reviewer, ['*']);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->patchJson(route('api.governance.proxies.review', ['proxy' => $proxyId]), [
                'decision' => 'approved',
                'reason' => 'Review permission alone must not approve.',
            ])->assertForbidden();
    }

    public function test_proxy_rejection_requires_review_and_reject_permissions_not_approval(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $meetingId = $this->createMeeting('BOARD-PROXY-REJECT');
        $submitted = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.proxies.store', ['meeting' => $meetingId]), [
                'principal_type' => 'director',
                'principal_id' => $this->directorMembershipId,
                'proxy_user_id' => $this->createDirectorUserForProxy()->id,
            ])->assertCreated();
        $proxyId = (int) $submitted->json('data.id');

        $rejector = $this->createUser('proxy-reject-only');
        $rejector->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $rejector->permissions()->attach([$this->proxyReviewPermission->id, $this->proxyRejectPermission->id]);
        $this->grantTenantScopedPermissions($rejector, $this->tenant, $rejector->permissions()->pluck('id')->all());
        $rejector->load('permissions');
        Sanctum::actingAs($rejector, ['*']);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->patchJson(route('api.governance.proxies.review', ['proxy' => $proxyId]), [
                'decision' => 'rejected',
                'reason' => 'Rejected under the separate rejection authority.',
            ])->assertOk()->assertJsonPath('data.status', 'rejected');
    }

    public function test_broad_body_manage_permission_does_not_authorize_proxy_submission(): void
    {
        $meetingId = $this->createMeeting('BOARD-PROXY-SUBMIT-BOUNDARY');
        $bodyManager = $this->createUser('body-manager-without-proxy-submit');
        $bodyManager->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $bodyManager->permissions()->attach($this->bodyManagePermission->id);
        $this->grantTenantScopedPermissions($bodyManager, $this->tenant, $bodyManager->permissions()->pluck('id')->all());
        $bodyManager->load('permissions');
        Sanctum::actingAs($bodyManager, ['*']);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.proxies.store', ['meeting' => $meetingId]), [
                'principal_type' => 'director',
                'principal_id' => $this->directorMembershipId,
                'proxy_user_id' => $this->createDirectorUserForProxy()->id,
            ])->assertForbidden();
    }

    public function test_broad_body_manage_permission_does_not_authorize_proxy_approval(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $meetingId = $this->createMeeting('BOARD-PROXY-BOUNDARY');
        $submitted = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.proxies.store', ['meeting' => $meetingId]), [
                'principal_type' => 'director',
                'principal_id' => $this->directorMembershipId,
                'proxy_user_id' => $this->createDirectorUserForProxy()->id,
            ])->assertCreated();
        $proxyId = (int) $submitted->json('data.id');

        $bodyManager = $this->createUser('body-manager-without-proxy-approval');
        $bodyManager->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $bodyManager->permissions()->attach($this->bodyManagePermission->id);
        $this->grantTenantScopedPermissions($bodyManager, $this->tenant, $bodyManager->permissions()->pluck('id')->all());
        $bodyManager->load('permissions');
        Sanctum::actingAs($bodyManager, ['*']);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->patchJson(route('api.governance.proxies.review', ['proxy' => $proxyId]), [
                'decision' => 'approved',
                'reason' => 'Broad body management is not proxy approval authority.',
            ])->assertForbidden();
    }

    public function test_proxy_identity_and_document_verification_are_not_granted_by_body_management(): void
    {
        $this->assertTrue($this->admin->permissions->contains('slug', 'governance.proxy.approve'));
        $this->assertFalse($this->admin->permissions->contains('slug', 'governance.proxy.verify_identity'));
        $this->assertFalse($this->admin->permissions->contains('slug', 'governance.proxy.verify_document'));
    }

    public function test_proxy_review_cannot_cross_tenant_boundary(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $meetingId = $this->createMeeting('BOARD-PROXY-TENANT');
        $submitted = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.proxies.store', ['meeting' => $meetingId]), [
                'principal_type' => 'director',
                'principal_id' => $this->directorMembershipId,
                'proxy_user_id' => $this->createDirectorUserForProxy()->id,
            ])->assertCreated();
        $proxyId = (int) $submitted->json('data.id');

        $otherTenant = Tenant::create([
            'slug' => 'other-proxy-tenant',
            'name_am' => 'ሌላ ቴናንት',
            'name_en' => 'Other Tenant',
            'domain' => 'other-proxy.test',
            'is_active' => true,
        ]);
        $this->admin->tenants()->attach($otherTenant->id, ['joined_at' => now()]);
        $this->grantTenantScopedPermissions($this->admin, $otherTenant, $this->admin->permissions()->pluck('id')->all());
        $this->app->instance('tenant', $otherTenant);
        $this->app->instance('arna.tenant', $otherTenant);
        $this->app->instance('current_tenant', $otherTenant);

        $this->withHeaders(['X-Tenant-ID' => (string) $otherTenant->id])
            ->patchJson(route('api.governance.proxies.review', ['proxy' => $proxyId]), [
                'decision' => 'approved',
                'reason' => 'Cross-tenant access must not resolve.',
            ])->assertNotFound();
    }


    public function test_proxy_authorization_draft_encrypts_identity_and_records_creation_event(): void
    {
        DB::table('shareholders')->where('id', $this->shareholderId)->update(['user_id' => $this->admin->id]);
        Sanctum::actingAs($this->admin, ['*']);
        $appointmentMeetingId = $this->createGeneralAssemblyMeeting('GA-PROXY-DRAFT');

        $response = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.proxy-authorizations.store'), [
                'shareholder_id' => $this->shareholderId,
                'representative_name_am' => 'የሙከራ ተወካይ',
                'representative_name_en' => 'Test Representative',
                'representative_identity_number' => 'ETH-IDENTITY-SECRET-001',
                'authority_scope' => 'limited',
                'appointment_scope_type' => 'meeting',
                'appointment_scope_id' => $appointmentMeetingId,
                'permitted_activities' => ['attend_meeting'],
                'effective_from' => now()->toDateString(),
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonMissingPath('data.representative_identity_ciphertext');
        $authorizationId = (int) $response->json('data.id');
        $ciphertext = (string) DB::table('governance_proxy_authorizations')
            ->where('id', $authorizationId)->value('representative_identity_ciphertext');
        $this->assertNotSame('ETH-IDENTITY-SECRET-001', $ciphertext);
        $this->assertSame('ETH-IDENTITY-SECRET-001', Crypt::decryptString($ciphertext));
        $this->assertDatabaseHas('governance_proxy_events', [
            'tenant_id' => $this->tenant->id,
            'authorization_id' => $authorizationId,
            'event_type' => 'created',
            'actor_id' => $this->admin->id,
        ]);
    }

    public function test_general_assembly_proxy_is_not_blocked_by_unverified_three_day_deadline(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $assembly = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'GA-NO-UNVERIFIED-DEADLINE',
            'body_type' => 'assembly',
            'name_am' => 'ጠቅላላ ጉባኤ',
            'name_en' => 'General Assembly',
            'is_active' => true,
        ]);
        $meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $assembly->id,
            'meeting_code' => 'GA-DEADLINE-NOT-VERIFIED',
            'meeting_kind' => 'general_assembly',
            'starts_at' => now()->addDays(2)->setTime(9, 0)->toDateTimeString(),
            'status' => 'scheduled',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.proxies.store', ['meeting' => $meetingId]), [
                'principal_type' => 'shareholder',
                'principal_id' => $this->shareholderId,
                'proxy_name_en' => 'External representative',
            ])->assertCreated()->assertJsonPath('data.status', 'submitted');
    }


    public function test_expiry_command_revokes_meeting_proxy_rights_and_records_system_event(): void
    {
        $authorizationId = (int) DB::table('governance_proxy_authorizations')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'shareholder_id' => $this->shareholderId,
            'representative_user_id' => null,
            'representative_name_am' => 'የተወካይ ስም',
            'representative_name_en' => 'Proxy Representative',
            'representative_identity_ciphertext' => null,
            'representative_contact' => null,
            'reference_code' => 'PX-EXPIRY-TEST-001',
            'authority_scope' => 'general',
            'appointment_scope_type' => 'meeting',
            'appointment_scope_id' => null,
            'permitted_activities' => json_encode(['attend_meeting'], JSON_THROW_ON_ERROR),
            'restrictions' => null,
            'effective_from' => now()->subDays(10)->toDateString(),
            'effective_until' => now()->subDay()->toDateString(),
            'status' => 'approved',
            'identity_verification_status' => 'verified',
            'identity_verified_by' => $this->admin->id,
            'identity_verified_at' => now()->subDays(8),
            'document_verification_status' => 'verified',
            'document_verified_by' => $this->admin->id,
            'document_verified_at' => now()->subDays(7),
            'submitted_by' => $this->admin->id,
            'submitted_at' => now()->subDays(9),
            'reviewed_by' => $this->admin->id,
            'reviewed_at' => now()->subDays(6),
            'decision_reason' => 'Approved test fixture',
            'created_by' => $this->admin->id,
            'created_at' => now()->subDays(10),
            'updated_at' => now()->subDays(6),
        ]);

        Artisan::call('governance:expire-proxy-authorizations');

        $this->assertDatabaseHas('governance_proxy_authorizations', [
            'id' => $authorizationId,
            'tenant_id' => $this->tenant->id,
            'status' => 'expired',
        ]);
        $this->assertDatabaseHas('governance_proxy_events', [
            'authorization_id' => $authorizationId,
            'event_type' => 'expired',
            'from_status' => 'approved',
            'to_status' => 'expired',
            'actor_id' => null,
        ]);
    }

    private function createDirectorUserForProxy(): User
    {
        $user = $this->createUser('meeting-proxy-director');
        $user->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        DB::table('governance_memberships')->insert([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $this->board->id,
            'governance_position_id' => DB::table('governance_positions')->where('governance_body_id', $this->board->id)->value('id'),
            'user_id' => $user->id,
            'member_name_am' => 'ሌላ ዳይሬክተር',
            'member_name_en' => 'Proxy Director',
            'start_date' => now()->toDateString(),
            'status' => 'active',
            'is_ex_officio' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return $user;
    }

    public function test_caller_without_manage_permission_cannot_record_attendance(): void
    {
        Sanctum::actingAs($this->plainUser, ['*']);
        $meetingId = $this->createMeeting('BOARD-FORBIDDEN');

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.attendance.store', ['meeting' => $meetingId]), [
                'subject_type' => 'director',
                'subject_id' => 1,
                'attendance_status' => 'absent',
            ])->assertForbidden();
    }

    public function test_attendance_correction_requires_independent_review_and_preserves_original_until_approval(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $meetingId = $this->createMeeting('BOARD-CORRECTION');
        $attendance = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.attendance.store', ['meeting' => $meetingId]), [
                'subject_type' => 'director',
                'subject_id' => $this->directorMembershipId,
                'attendance_status' => 'present',
                'arrived_at' => now()->addDays(2)->setTime(8, 55)->toDateTimeString(),
            ])->assertCreated();
        $attendanceId = (int) $attendance->json('data.id');

        $request = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.attendance.corrections.store', ['meeting' => $meetingId]), [
                'attendance_id' => $attendanceId,
                'proposed_status' => 'late',
                'proposed_arrived_at' => now()->addDays(2)->setTime(9, 5)->toDateTimeString(),
                'reason' => 'Original arrival time was entered incorrectly.',
            ])->assertCreated();

        $correctionId = (int) $request->json('data.id');
        $this->assertDatabaseHas('governance_meeting_attendance', [
            'id' => $attendanceId, 'attendance_status' => 'present',
        ]);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->patchJson(route('api.governance.attendance-corrections.review', ['correction' => $correctionId]), [
                'decision' => 'approved', 'reason' => 'Verified against the signed arrival register.',
            ])->assertConflict();

        $reviewer = $this->createUser('meeting-reviewer');
        $reviewer->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $reviewer->permissions()->attach($this->admin->permissions->pluck('id')->all());
        $this->grantTenantScopedPermissions($reviewer, $this->tenant, $reviewer->permissions()->pluck('id')->all());
        $reviewer->load('permissions');
        Sanctum::actingAs($reviewer, ['*']);
        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->patchJson(route('api.governance.attendance-corrections.review', ['correction' => $correctionId]), [
                'decision' => 'approved', 'reason' => 'Verified against the signed arrival register.',
            ])->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('governance_meeting_attendance', [
            'id' => $attendanceId, 'attendance_status' => 'late',
        ]);
    }

    public function test_penalty_dispute_blocks_settlement_until_reviewed_and_requires_independent_reviewer(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $meetingId = $this->createMeeting('BOARD-DISPUTE');
        $attendance = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.attendance.store', ['meeting' => $meetingId]), [
                'subject_type' => 'director',
                'subject_id' => $this->directorMembershipId,
                'attendance_status' => 'present',
                'arrived_at' => now()->addDays(2)->setTime(9, 5)->toDateTimeString(),
            ])->assertCreated();
        $penalty = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.penalties.store', ['meeting' => $meetingId]), [
                'attendance_id' => (int) $attendance->json('data.id'), 'penalty_type' => 'late',
            ])->assertCreated();
        $penaltyId = (int) $penalty->json('data.id');

        $dispute = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.penalties.disputes.store', ['penalty' => $penaltyId]), [
                'reason' => 'The recorded arrival time is disputed.',
                'evidence_reference' => 'attendance-register-page-2',
            ])->assertCreated();
        $disputeId = (int) $dispute->json('data.id');

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.penalties.settlements.store', ['penalty' => $penaltyId]), [
                'method' => 'cash', 'amount_cents' => 5000,
            ])->assertConflict();
        $this->assertDatabaseHas('governance_meeting_penalties', [
            'id' => $penaltyId, 'status' => 'disputed',
        ]);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->patchJson(route('api.governance.penalty-disputes.review', ['dispute' => $disputeId]), [
                'decision' => 'upheld',
                'reason' => 'The submitter cannot review their own dispute.',
            ])->assertConflict();

        $reviewer = $this->createUser('penalty-dispute-reviewer');
        $reviewer->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $reviewer->permissions()->attach($this->admin->permissions->pluck('id')->all());
        $this->grantTenantScopedPermissions($reviewer, $this->tenant, $reviewer->permissions()->pluck('id')->all());
        $reviewer->load('permissions');
        Sanctum::actingAs($reviewer, ['*']);
        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->patchJson(route('api.governance.penalty-disputes.review', ['dispute' => $disputeId]), [
                'decision' => 'upheld',
                'reason' => 'Independently reviewed against the attendance register.',
            ])->assertOk()->assertJsonPath('data.status', 'upheld');

        $this->assertDatabaseHas('governance_meeting_penalties', [
            'id' => $penaltyId, 'status' => 'assessed',
        ]);
    }

    public function test_proxy_meeting_assignment_records_one_event_and_duplicate_attempt_records_none(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $assembly = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'GA-PROXY-ATOMIC',
            'body_type' => 'assembly',
            'name_am' => 'ጠቅላላ ጉባኤ',
            'name_en' => 'General Assembly',
            'is_active' => true,
        ]);
        $meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $assembly->id,
            'meeting_code' => 'GA-PROXY-ATOMIC',
            'meeting_kind' => 'general_assembly',
            'starts_at' => now()->addDays(2)->setTime(9, 0)->toDateTimeString(),
            'status' => 'scheduled',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $authorizationId = $this->createApprovedProxyAuthorization(['appointment_scope_type' => 'meeting', 'appointment_scope_id' => $meetingId]);
        $route = route('api.governance.meetings.proxy-authorizations.assign', [
            'meeting' => $meetingId, 'authorization' => $authorizationId,
        ]);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson($route)->assertCreated();
        $this->assertSame(1, DB::table('governance_proxy_events')
            ->where('authorization_id', $authorizationId)->where('event_type', 'meeting.assigned')->count());

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson($route)->assertConflict();
        $this->assertSame(1, DB::table('governance_proxy_events')
            ->where('authorization_id', $authorizationId)->where('event_type', 'meeting.assigned')->count());
        $this->assertSame(1, DB::table('governance_meeting_proxies')
            ->where('authorization_id', $authorizationId)->where('meeting_id', $meetingId)->count());
    }

    public function test_limited_proxy_without_attend_meeting_scope_cannot_be_assigned_to_general_assembly(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $assembly = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'GA-PROXY-LIMITED',
            'body_type' => 'assembly',
            'name_am' => 'ጠቅላላ ጉባኤ',
            'name_en' => 'General Assembly',
            'is_active' => true,
        ]);
        $meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $assembly->id,
            'meeting_code' => 'GA-PROXY-LIMITED',
            'meeting_kind' => 'general_assembly',
            'starts_at' => now()->addDays(2)->setTime(9, 0)->toDateTimeString(),
            'status' => 'scheduled',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $authorizationId = $this->createApprovedProxyAuthorization([
            'appointment_scope_type' => 'meeting',
            'appointment_scope_id' => $meetingId,
            'authority_scope' => 'limited',
            'permitted_activities' => json_encode(['vote'], JSON_THROW_ON_ERROR),
        ]);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.proxy-authorizations.assign', [
                'meeting' => $meetingId, 'authorization' => $authorizationId,
            ]))->assertConflict();

        $this->assertSame(0, DB::table('governance_meeting_proxies')
            ->where('authorization_id', $authorizationId)->count());
        $this->assertSame(0, DB::table('governance_proxy_events')
            ->where('authorization_id', $authorizationId)->where('event_type', 'meeting.assigned')->count());
    }

    public function test_proxy_authorization_runs_private_evidence_and_separated_verification_review_and_approval_lifecycle(): void
    {
        DB::table('shareholders')->where('id', $this->shareholderId)
            ->update(['user_id' => $this->admin->id]);
        $updateOwnPermission = $this->createPermission('governance.proxy.update_own');
        $this->admin->permissions()->attach($updateOwnPermission->id);
        $this->grantTenantScopedPermissions($this->admin, $this->tenant, $this->admin->permissions()->pluck('id')->all());
        $this->admin->load('permissions');
        Sanctum::actingAs($this->admin, ['*']);
        $appointmentMeetingId = $this->createGeneralAssemblyMeeting('GA-PROXY-LIFECYCLE');

        $created = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.proxy-authorizations.store'), [
                'shareholder_id' => $this->shareholderId,
                'representative_name_en' => 'Lifecycle Representative',
                'representative_identity_number' => 'IDENTITY-LIFECYCLE-001',
                'authority_scope' => 'general',
            'appointment_scope_type' => 'meeting',
            'appointment_scope_id' => $appointmentMeetingId,
                'permitted_activities' => ['attend_meeting'],
                'effective_from' => now()->toDateString(),
            ])->assertCreated();
        $authorizationId = (int) $created->json('data.id');
        $this->assertDatabaseHas('platform_notifications', [
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->admin->id,
            'event_key' => 'governance.proxy.created',
        ]);

        $makeFile = function (string $name, string $mime, bool $public = false): int {
            return (int) DB::table('files')->insertGetId([
                'user_id' => $this->admin->id,
                'tenant_id' => $this->tenant->id,
                'original_name' => $name,
                'display_name_en' => $name,
                'name' => $name,
                'mime_type' => $mime,
                'extension' => $mime === 'application/pdf' ? 'pdf' : 'jpg',
                'size' => 128,
                'path' => 'proxy-evidence/' . $name,
                'disk' => 'local',
                'version' => 1,
                'parent_file_id' => null,
                'status' => 'published',
                'is_public' => $public,
                'metadata' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };
        $publicFileId = $makeFile('public-proxy.pdf', 'application/pdf', true);
        $invalidMimeFileId = $makeFile('invalid-proxy.txt', 'text/plain');
        $instrumentFileId = $makeFile('signed-instrument.pdf', 'application/pdf');
        $identityFileId = $makeFile('representative-id.jpg', 'image/jpeg');

        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];
        $attachRoute = route('api.governance.proxy-authorizations.documents.store', ['authorization' => $authorizationId]);
        $this->withHeaders($headers)->postJson($attachRoute, [
            'file_id' => $publicFileId, 'document_type' => 'signed_instrument',
        ])->assertUnprocessable();
        $this->withHeaders($headers)->postJson($attachRoute, [
            'file_id' => $invalidMimeFileId, 'document_type' => 'signed_instrument',
        ])->assertUnprocessable();

        $instrument = $this->withHeaders($headers)->postJson($attachRoute, [
            'file_id' => $instrumentFileId, 'document_type' => 'signed_instrument',
        ])->assertCreated();
        $identity = $this->withHeaders($headers)->postJson($attachRoute, [
            'file_id' => $identityFileId, 'document_type' => 'representative_identity',
        ])->assertCreated();

        $this->withHeaders($headers)
            ->postJson(route('api.governance.proxy-authorizations.submit', ['authorization' => $authorizationId]))
            ->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->assertDatabaseHas('platform_notifications', [
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->admin->id,
            'event_key' => 'governance.proxy.submitted',
        ]);

        $identityVerifier = $this->createUser('proxy-identity-verifier');
        $identityVerifier->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $identityPermission = $this->createPermission('governance.proxy.verify_identity');
        $identityVerifier->permissions()->attach($identityPermission->id);
        $this->grantTenantScopedPermissions($identityVerifier, $this->tenant, $identityVerifier->permissions()->pluck('id')->all());
        $identityVerifier->load('permissions');
        Sanctum::actingAs($identityVerifier, ['*']);
        $this->withHeaders($headers)
            ->postJson(route('api.governance.proxy-authorizations.verify-identity', ['authorization' => $authorizationId]), [
                'decision' => 'verified', 'note' => 'Identity evidence matched.',
            ])->assertOk()->assertJsonPath('data.identity_verification_status', 'verified');

        $documentVerifier = $this->createUser('proxy-document-verifier');
        $documentVerifier->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $documentPermission = $this->createPermission('governance.proxy.verify_document');
        $documentVerifier->permissions()->attach($documentPermission->id);
        $this->grantTenantScopedPermissions($documentVerifier, $this->tenant, $documentVerifier->permissions()->pluck('id')->all());
        $documentVerifier->load('permissions');
        Sanctum::actingAs($documentVerifier, ['*']);
        foreach ([$instrument, $identity] as $documentResponse) {
            $this->withHeaders($headers)
                ->postJson(route('api.governance.proxy-authorizations.verify-documents', ['authorization' => $authorizationId]), [
                    'document_id' => (int) $documentResponse->json('data.id'),
                    'decision' => 'verified',
                    'note' => 'Document checked against the original.',
                ])->assertOk();
        }
        $this->assertDatabaseHas('governance_proxy_authorizations', [
            'id' => $authorizationId,
            'document_verification_status' => 'verified',
            'document_verified_by' => $documentVerifier->id,
        ]);

        $reviewer = $this->createUser('proxy-lifecycle-reviewer');
        $reviewer->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $reviewer->permissions()->attach($this->proxyReviewPermission->id);
        $this->grantTenantScopedPermissions($reviewer, $this->tenant, $reviewer->permissions()->pluck('id')->all());
        $reviewer->load('permissions');
        Sanctum::actingAs($reviewer, ['*']);
        $this->withHeaders($headers)
            ->postJson(route('api.governance.proxy-authorizations.review', ['authorization' => $authorizationId]), [
                'decision' => 'reviewed', 'reason' => 'Identity and required evidence independently verified.',
            ])->assertOk()->assertJsonPath('data.status', 'reviewed');

        $approver = $this->createUser('proxy-lifecycle-approver');
        $approver->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $approver->permissions()->attach($this->proxyApprovePermission->id);
        $this->grantTenantScopedPermissions($approver, $this->tenant, $approver->permissions()->pluck('id')->all());
        $approver->load('permissions');
        Sanctum::actingAs($approver, ['*']);
        $this->withHeaders($headers)
            ->postJson(route('api.governance.proxy-authorizations.approve', ['authorization' => $authorizationId]), [
                'reason' => 'Independent approval after all verification stages.',
            ])->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('governance_proxy_events', [
            'authorization_id' => $authorizationId, 'event_type' => 'submitted',
        ]);
        $this->assertDatabaseHas('governance_proxy_events', [
            'authorization_id' => $authorizationId, 'event_type' => 'decision.approved',
            'actor_id' => $approver->id,
        ]);
    }

    public function test_proxy_correction_is_editable_only_by_shareholder_owner_and_tenant_isolation_is_enforced(): void
    {
        DB::table('shareholders')->where('id', $this->shareholderId)
            ->update(['user_id' => $this->admin->id]);
        $updatePermission = $this->createPermission('governance.proxy.update_own');
        $viewPermission = $this->createPermission('governance.proxy.view');
        $this->admin->permissions()->attach([$updatePermission->id, $viewPermission->id]);
        $this->grantTenantScopedPermissions($this->admin, $this->tenant, $this->admin->permissions()->pluck('id')->all());
        $this->admin->load('permissions');
        Sanctum::actingAs($this->admin, ['*']);
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];
        $appointmentMeetingId = $this->createGeneralAssemblyMeeting('GA-PROXY-CORRECTION');

        $created = $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.store'), [
            'shareholder_id' => $this->shareholderId,
            'representative_name_en' => 'Correction Candidate',
            'authority_scope' => 'general',
            'appointment_scope_type' => 'meeting',
            'appointment_scope_id' => $appointmentMeetingId,
            'permitted_activities' => ['attend_meeting'],
            'effective_from' => now()->toDateString(),
        ])->assertCreated();
        $authorizationId = (int) $created->json('data.id');

        $otherApplicant = $this->createUser('proxy-non-owner');
        $otherApplicant->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $otherApplicant->permissions()->attach($updatePermission->id);
        $this->grantTenantScopedPermissions($otherApplicant, $this->tenant, $otherApplicant->permissions()->pluck('id')->all());
        $otherApplicant->load('permissions');
        Sanctum::actingAs($otherApplicant, ['*']);
        $this->withHeaders($headers)->patchJson(route('api.governance.proxy-authorizations.update', [
            'authorization' => $authorizationId,
        ]), ['representative_name_en' => 'Unauthorized edit'])->assertForbidden();

        Sanctum::actingAs($this->admin, ['*']);
        DB::table('governance_proxy_authorizations')->where('id', $authorizationId)
            ->update(['status' => 'correction_requested']);
        $this->withHeaders($headers)->patchJson(route('api.governance.proxy-authorizations.update', [
            'authorization' => $authorizationId,
        ]), ['representative_name_en' => 'Corrected Representative'])
            ->assertOk()->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.representative_name_en', 'Corrected Representative');

        DB::table('governance_proxy_authorizations')->where('id', $authorizationId)
            ->update(['status' => 'submitted']);
        $this->withHeaders($headers)->patchJson(route('api.governance.proxy-authorizations.update', [
            'authorization' => $authorizationId,
        ]), ['representative_name_en' => 'Edit after submission'])->assertConflict();

        $otherTenant = Tenant::create([
            'slug' => 'proxy-show-isolation',
            'name_am' => 'ሌላ ቴናንት',
            'name_en' => 'Other Proxy Tenant',
            'domain' => 'proxy-show-isolation.test',
            'is_active' => true,
        ]);
        $this->admin->tenants()->attach($otherTenant->id, ['joined_at' => now()]);
        $this->app->instance('tenant', $otherTenant);
        $this->app->instance('arna.tenant', $otherTenant);
        $this->app->instance('current_tenant', $otherTenant);
        Sanctum::actingAs($this->admin, ['*']);
        $this->withHeaders(['X-Tenant-ID' => (string) $otherTenant->id])
            ->getJson(route('api.governance.proxy-authorizations.show', ['authorization' => $authorizationId]))
            ->assertNotFound();
    }

    public function test_suspension_and_revocation_propagate_to_assigned_general_assembly_proxy(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $assembly = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'GA-PROXY-STATE-CASCADE',
            'body_type' => 'assembly',
            'name_am' => 'ጠቅላላ ጉባኤ',
            'name_en' => 'General Assembly',
            'is_active' => true,
        ]);
        $meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $assembly->id,
            'meeting_code' => 'GA-PROXY-STATE-CASCADE',
            'meeting_kind' => 'general_assembly',
            'starts_at' => now()->addDays(2)->setTime(9, 0)->toDateTimeString(),
            'status' => 'scheduled',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $authorizationId = $this->createApprovedProxyAuthorization(['appointment_scope_type' => 'meeting', 'appointment_scope_id' => $meetingId]);
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];
        $this->withHeaders($headers)->postJson(route('api.governance.meetings.proxy-authorizations.assign', [
            'meeting' => $meetingId, 'authorization' => $authorizationId,
        ]))->assertCreated();

        $suspender = $this->createUser('proxy-suspender');
        $suspender->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $suspendPermission = $this->createPermission('governance.proxy.suspend');
        $suspender->permissions()->attach($suspendPermission->id);
        $this->grantTenantScopedPermissions($suspender, $this->tenant, $suspender->permissions()->pluck('id')->all());
        $suspender->load('permissions');
        Sanctum::actingAs($suspender, ['*']);
        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.suspend', [
            'authorization' => $authorizationId,
        ]), ['reason' => 'Temporary suspension pending review.'])
            ->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->assertDatabaseHas('governance_meeting_proxies', [
            'authorization_id' => $authorizationId, 'status' => 'suspended',
        ]);

        $revoker = $this->createUser('proxy-revoker');
        $revoker->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $revokePermission = $this->createPermission('governance.proxy.revoke');
        $revoker->permissions()->attach($revokePermission->id);
        $this->grantTenantScopedPermissions($revoker, $this->tenant, $revoker->permissions()->pluck('id')->all());
        $revoker->load('permissions');
        Sanctum::actingAs($revoker, ['*']);
        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.revoke', [
            'authorization' => $authorizationId,
        ]), ['reason' => 'Mandate revoked by authorized decision.'])
            ->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->assertDatabaseHas('governance_meeting_proxies', [
            'authorization_id' => $authorizationId, 'status' => 'revoked',
        ]);
    }

    public function test_suspended_or_revoked_lifecycle_proxy_cannot_authorize_represented_attendance(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $assembly = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'GA-PROXY-ATTENDANCE-STATE',
            'body_type' => 'assembly',
            'name_am' => 'ጠቅላላ ጉባኤ',
            'name_en' => 'General Assembly',
            'is_active' => true,
        ]);
        $meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $assembly->id,
            'meeting_code' => 'GA-PROXY-ATTENDANCE-STATE',
            'meeting_kind' => 'general_assembly',
            'starts_at' => now()->addDays(2)->setTime(9, 0)->toDateTimeString(),
            'status' => 'scheduled',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $authorizationId = $this->createApprovedProxyAuthorization(['appointment_scope_type' => 'meeting', 'appointment_scope_id' => $meetingId]);
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];
        $this->withHeaders($headers)->postJson(route('api.governance.meetings.proxy-authorizations.assign', [
            'meeting' => $meetingId, 'authorization' => $authorizationId,
        ]))->assertCreated();

        $suspendPermission = $this->createPermission('governance.proxy.suspend');
        $revokePermission = $this->createPermission('governance.proxy.revoke');
        $this->admin->permissions()->attach([$suspendPermission->id, $revokePermission->id]);
        $this->grantTenantScopedPermissions($this->admin, $this->tenant, $this->admin->permissions()->pluck('id')->all());
        $this->admin->load('permissions');
        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.suspend', [
            'authorization' => $authorizationId,
        ]), ['reason' => 'Suspended for attendance eligibility regression.'])->assertOk();

        $this->withHeaders($headers)->postJson(route('api.governance.meetings.attendance.store', [
            'meeting' => $meetingId,
        ]), [
            'subject_type' => 'shareholder',
            'subject_id' => $this->shareholderId,
            'attendance_status' => 'represented',
        ])->assertUnprocessable();

        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.revoke', [
            'authorization' => $authorizationId,
        ]), ['reason' => 'Revoked for attendance eligibility regression.'])->assertOk();

        $this->withHeaders($headers)->postJson(route('api.governance.meetings.attendance.store', [
            'meeting' => $meetingId,
        ]), [
            'subject_type' => 'shareholder',
            'subject_id' => $this->shareholderId,
            'attendance_status' => 'represented',
        ])->assertUnprocessable();
    }

    public function test_expired_authorization_cannot_authorize_represented_attendance_even_if_meeting_proxy_row_is_approved(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $assembly = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'GA-PROXY-ATTENDANCE-EXPIRED',
            'body_type' => 'assembly',
            'name_am' => 'ጠቅላላ ጉባኤ',
            'name_en' => 'General Assembly',
            'is_active' => true,
        ]);
        $meetingDate = now()->addDays(2)->startOfDay();
        $meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $assembly->id,
            'meeting_code' => 'GA-PROXY-ATTENDANCE-EXPIRED',
            'meeting_kind' => 'general_assembly',
            'starts_at' => $meetingDate->copy()->setTime(9, 0)->toDateTimeString(),
            'status' => 'scheduled',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $authorizationId = $this->createApprovedProxyAuthorization([
            'appointment_scope_type' => 'meeting',
            'appointment_scope_id' => $meetingId,
            'effective_until' => $meetingDate->copy()->subDay()->toDateString(),
        ]);
        DB::table('governance_meeting_proxies')->insert([
            'tenant_id' => $this->tenant->id,
            'meeting_id' => $meetingId,
            'authorization_id' => $authorizationId,
            'principal_type' => 'shareholder',
            'principal_id' => $this->shareholderId,
            'proxy_user_id' => null,
            'proxy_name_am' => 'የተወካይ ስም',
            'proxy_name_en' => 'Proxy Representative',
            'proxy_reference' => 'PX-EXPIRED-ATTENDANCE',
            'submitted_by' => $this->admin->id,
            'submitted_at' => now(),
            'deadline_at' => $meetingDate->copy()->setTime(9, 0),
            'status' => 'approved',
            'instrument_reference' => 'PX-EXPIRED-ATTENDANCE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.meetings.attendance.store', ['meeting' => $meetingId]), [
                'subject_type' => 'shareholder',
                'subject_id' => $this->shareholderId,
                'attendance_status' => 'represented',
            ])->assertUnprocessable();
    }

    public function test_proxy_verification_and_review_reject_same_actor_conflicts(): void
    {
        DB::table('shareholders')->where('id', $this->shareholderId)
            ->update(['user_id' => $this->admin->id]);
        $updateOwnPermission = $this->createPermission('governance.proxy.update_own');
        $identityPermission = $this->createPermission('governance.proxy.verify_identity');
        $documentPermission = $this->createPermission('governance.proxy.verify_document');
        $this->admin->permissions()->attach([
            $updateOwnPermission->id,
            $identityPermission->id,
            $documentPermission->id,
        ]);
        $this->grantTenantScopedPermissions($this->admin, $this->tenant, $this->admin->permissions()->pluck('id')->all());
        $this->admin->load('permissions');
        Sanctum::actingAs($this->admin, ['*']);
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];
        $appointmentMeetingId = $this->createGeneralAssemblyMeeting('GA-PROXY-INDEPENDENCE');

        $created = $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.store'), [
            'shareholder_id' => $this->shareholderId,
            'representative_name_en' => 'Independence Representative',
            'representative_identity_number' => 'IDENTITY-INDEPENDENCE-001',
            'authority_scope' => 'general',
            'appointment_scope_type' => 'meeting',
            'appointment_scope_id' => $appointmentMeetingId,
            'permitted_activities' => ['attend_meeting'],
            'effective_from' => now()->toDateString(),
        ])->assertCreated();
        $authorizationId = (int) $created->json('data.id');
        $makePrivateFile = function (string $name, string $mime): int {
            return (int) DB::table('files')->insertGetId([
                'user_id' => $this->admin->id,
                'tenant_id' => $this->tenant->id,
                'original_name' => $name,
                'display_name_en' => $name,
                'name' => $name,
                'mime_type' => $mime,
                'extension' => $mime === 'application/pdf' ? 'pdf' : 'jpg',
                'size' => 128,
                'path' => 'proxy-independence/' . $name,
                'disk' => 'local',
                'version' => 1,
                'parent_file_id' => null,
                'status' => 'published',
                'is_public' => false,
                'metadata' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };
        $attachRoute = route('api.governance.proxy-authorizations.documents.store', ['authorization' => $authorizationId]);
        $instrument = $this->withHeaders($headers)->postJson($attachRoute, [
            'file_id' => $makePrivateFile('independence-instrument.pdf', 'application/pdf'),
            'document_type' => 'signed_instrument',
        ])->assertCreated();
        $this->withHeaders($headers)->postJson($attachRoute, [
            'file_id' => $makePrivateFile('independence-identity.jpg', 'image/jpeg'),
            'document_type' => 'representative_identity',
        ])->assertCreated();

        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.submit', [
            'authorization' => $authorizationId,
        ]))->assertOk();

        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.verify-identity', [
            'authorization' => $authorizationId,
        ]), ['decision' => 'verified', 'note' => 'Submitter cannot verify.'])->assertConflict();

        $identityVerifier = $this->createUser('proxy-independence-identity');
        $identityVerifier->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $identityVerifier->permissions()->attach([$identityPermission->id, $documentPermission->id, $this->proxyReviewPermission->id]);
        $this->grantTenantScopedPermissions($identityVerifier, $this->tenant, $identityVerifier->permissions()->pluck('id')->all());
        $identityVerifier->load('permissions');
        Sanctum::actingAs($identityVerifier, ['*']);
        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.verify-identity', [
            'authorization' => $authorizationId,
        ]), ['decision' => 'verified', 'note' => 'Identity independently checked.'])->assertOk();
        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.verify-documents', [
            'authorization' => $authorizationId,
        ]), [
            'document_id' => (int) $instrument->json('data.id'),
            'decision' => 'verified',
            'note' => 'Same verifier is prohibited.',
        ])->assertConflict();

        $documentVerifier = $this->createUser('proxy-independence-document');
        $documentVerifier->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $documentVerifier->permissions()->attach($documentPermission->id);
        $this->grantTenantScopedPermissions($documentVerifier, $this->tenant, $documentVerifier->permissions()->pluck('id')->all());
        $documentVerifier->load('permissions');
        Sanctum::actingAs($documentVerifier, ['*']);
        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.verify-documents', [
            'authorization' => $authorizationId,
        ]), [
            'document_id' => (int) $instrument->json('data.id'),
            'decision' => 'verified',
            'note' => 'Documents independently checked.',
        ])->assertOk();

        Sanctum::actingAs($identityVerifier, ['*']);
        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.review', [
            'authorization' => $authorizationId,
        ]), ['decision' => 'reviewed', 'reason' => 'Verifier cannot review.'])->assertConflict();


    }

    public function test_proxy_evidence_upload_and_private_download_are_tenant_scoped_and_audited(): void
    {
        DB::table('shareholders')->where('id', $this->shareholderId)->update(['user_id' => $this->admin->id]);
        $viewPermission = $this->createPermission('governance.proxy.view');
        $updatePermission = $this->createPermission('governance.proxy.update_own');
        $uploadPermission = $this->createPermission('file.upload');
        $this->admin->permissions()->attach([$updatePermission->id, $uploadPermission->id]);
        $this->grantTenantScopedPermissions($this->admin, $this->tenant, $this->admin->permissions()->pluck('id')->all());
        $this->admin->load('permissions');
        Sanctum::actingAs($this->admin, ['*']);
        Storage::fake('local');
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];
        $appointmentMeetingId = $this->createGeneralAssemblyMeeting('GA-PROXY-EVIDENCE');

        $created = $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.store'), [
            'shareholder_id' => $this->shareholderId,
            'representative_name_en' => 'Evidence Download Representative',
            'representative_identity_number' => 'PRIVATE-IDENTITY-API-REDACTION-001',
            'authority_scope' => 'general',
            'appointment_scope_type' => 'meeting',
            'appointment_scope_id' => $appointmentMeetingId,
            'permitted_activities' => ['attend_meeting'],
            'effective_from' => now()->toDateString(),
        ])->assertCreated();
        $created->assertJsonMissingPath('data.representative_identity_ciphertext');
        $authorizationId = (int) $created->json('data.id');
        $mineResponse = $this->withHeaders($headers)->getJson(route('api.governance.proxy-authorizations.mine'))->assertOk();
        $mineResponse->assertJsonMissingPath('data.0.representative_identity_ciphertext');
        $showResponse = $this->withHeaders($headers)->getJson(route('api.governance.proxy-authorizations.show', ['authorization' => $authorizationId]))->assertOk();
        $showResponse->assertJsonMissingPath('data.representative_identity_ciphertext');
        $this->withHeaders($headers)->get(route('api.governance.proxy-authorizations.index'))->assertForbidden();

        $expectedContent = "%PDF-1.4\nARNA private evidence fixture\n%%EOF\n";
        $upload = $this->withHeaders($headers)->post(route('api.files.upload'), [
            'file' => UploadedFile::fake()->createWithContent('signed-instrument.pdf', $expectedContent),
        ]);
        $upload->assertCreated();
        $uploadedFile = $upload->json('data');
        $this->assertFalse((bool) $uploadedFile['is_public']);
        $upload->assertJsonMissingPath('data.path');
        $storedFile = \MaaleArna\Arna\Core\Domains\FileManagement\Models\File::query()->findOrFail((int) $uploadedFile['id']);
        Storage::disk($storedFile->disk)->assertExists($storedFile->path);
        $this->assertSame($expectedContent, Storage::disk($storedFile->disk)->get($storedFile->path));

        $attached = $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.documents.store', [
            'authorization' => $authorizationId,
        ]), [
            'file_id' => (int) $uploadedFile['id'],
            'document_type' => 'signed_instrument',
        ])->assertCreated();
        $documentId = (int) $attached->json('data.id');

        $response = $this->withHeaders($headers)->get(route('api.governance.proxy-authorizations.documents.download', [
            'authorization' => $authorizationId,
            'document' => $documentId,
        ]));
        $response->assertOk();
        $this->assertSame($expectedContent, $response->streamedContent());
        $response->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertDatabaseHas('governance_proxy_events', [
            'tenant_id' => $this->tenant->id,
            'authorization_id' => $authorizationId,
            'actor_id' => $this->admin->id,
            'event_type' => 'document.downloaded',
        ]);

        $this->plainUser->permissions()->attach($this->proxyViewOwnPermission->id);
        $this->grantTenantScopedPermissions($this->plainUser, $this->tenant, $this->plainUser->permissions()->pluck('id')->all());
        $this->plainUser->load('permissions');
        Sanctum::actingAs($this->plainUser, ['*']);
        $this->withHeaders($headers)->get(route('api.governance.proxy-authorizations.show', ['authorization' => $authorizationId]))->assertForbidden();
        $this->withHeaders($headers)->get(route('api.governance.proxy-authorizations.documents.download', [
            'authorization' => $authorizationId,
            'document' => $documentId,
        ]))->assertForbidden();

        $reviewer = $this->createUser('proxy-evidence-reviewer');
        $reviewer->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $reviewer->permissions()->attach($viewPermission->id);
        $this->grantTenantScopedPermissions($reviewer, $this->tenant, $reviewer->permissions()->pluck('id')->all());
        $reviewer->load('permissions');
        Sanctum::actingAs($reviewer, ['*']);
        $indexResponse = $this->withHeaders($headers)->getJson(route('api.governance.proxy-authorizations.index'))->assertOk();
        $indexResponse->assertJsonMissingPath('data.0.representative_identity_ciphertext');
        $this->withHeaders($headers)->get(route('api.governance.proxy-authorizations.documents.download', [
            'authorization' => $authorizationId,
            'document' => $documentId,
        ]))->assertOk();
    }
    public function test_proxy_representative_search_is_tenant_scoped_and_returns_minimal_active_individuals(): void
    {
        DB::table('shareholders')->where('id', $this->shareholderId)->update(['user_id' => $this->admin->id]);
        $candidateId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'shareholder_number' => 'SH-REP-0002',
            'shareholder_type' => 'individual',
            'first_name_am' => 'ሌላ',
            'father_name_am' => 'ባለአክሲዮን',
            'first_name_en' => 'Another',
            'father_name_en' => 'Shareholder',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('shareholders')->insert([
            'tenant_id' => $this->tenant->id,
            'shareholder_number' => 'SH-REP-INACTIVE',
            'shareholder_type' => 'individual',
            'first_name_en' => 'Inactive Shareholder',
            'is_active' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherTenant = Tenant::create([
            'slug' => 'other-proxy-tenant',
            'name_am' => 'ሌላ ቴናንት',
            'name_en' => 'Other Proxy Tenant',
            'domain' => 'other-proxy.test',
            'is_active' => true,
        ]);
        DB::table('shareholders')->insert([
            'tenant_id' => $otherTenant->id,
            'shareholder_number' => 'SH-OTHER-TENANT',
            'shareholder_type' => 'individual',
            'first_name_en' => 'Another Shareholder',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->admin, ['*']);
        $response = $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->getJson(route('api.governance.proxy-authorizations.shareholder-search') . '?search=Shareholder&principal_shareholder_id=' . $this->shareholderId);

        $response->assertOk()
            ->assertJsonFragment(['id' => $candidateId, 'shareholder_number' => 'SH-REP-0002', 'name_en' => 'Another Shareholder'])
            ->assertJsonFragment(['id' => $candidateId, 'name_am' => 'ሌላ ባለአክሲዮን'])
            ->assertJsonMissingPath('data.0.national_id')
            ->assertJsonMissingPath('data.0.phone')
            ->assertJsonMissingPath('data.0.holdings');
        $this->assertCount(1, $response->json('data'));

        $searchUrl = route('api.governance.proxy-authorizations.shareholder-search')
            . '?principal_shareholder_id=' . $this->shareholderId . '&search=';
        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->getJson($searchUrl . '%20%20')->assertUnprocessable();
        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->getJson($searchUrl . '%25%25')->assertUnprocessable();
    }

    public function test_proxy_can_select_another_shareholder_as_representative_and_cannot_select_self(): void
    {
        DB::table('shareholders')->where('id', $this->shareholderId)->update(['user_id' => $this->admin->id]);
        $representativeId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'shareholder_number' => 'SH-REP-0003',
            'shareholder_type' => 'individual',
            'first_name_am' => 'ተወካይ',
            'father_name_am' => 'ባለአክሲዮን',
            'first_name_en' => 'Proxy',
            'father_name_en' => 'Shareholder',
            'user_id' => $this->plainUser->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $meetingId = $this->createGeneralAssemblyMeeting('GA-SHAREHOLDER-PROXY');
        Sanctum::actingAs($this->admin, ['*']);
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];

        $created = $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.store'), [
            'shareholder_id' => $this->shareholderId,
            'representative_shareholder_id' => $representativeId,
            'authority_scope' => 'general',
            'appointment_scope_type' => 'meeting',
            'appointment_scope_id' => $meetingId,
            'permitted_activities' => ['attend_meeting'],
            'effective_from' => now()->toDateString(),
        ])->assertCreated();

        $authorizationId = (int) $created->json('data.id');
        $this->assertDatabaseHas('governance_proxy_authorizations', [
            'id' => $authorizationId,
            'representative_shareholder_id' => $representativeId,
            'representative_user_id' => $this->plainUser->id,
            'representative_name_am' => 'ተወካይ ባለአክሲዮን',
            'representative_name_en' => 'Proxy Shareholder',
        ]);

        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.store'), [
            'shareholder_id' => $this->shareholderId,
            'representative_shareholder_id' => $this->shareholderId,
            'authority_scope' => 'general',
            'appointment_scope_type' => 'meeting',
            'appointment_scope_id' => $meetingId,
            'permitted_activities' => ['attend_meeting'],
            'effective_from' => now()->toDateString(),
        ])->assertUnprocessable();
    }

    private function createGeneralAssemblyMeeting(string $code): int
    {
        $body = GovernanceBody::create([
            'tenant_id' => $this->tenant->id,
            'code' => 'GA-' . strtoupper(substr(uniqid(), -8)),
            'body_type' => 'assembly',
            'name_am' => 'ጠቅላላ ጉባኤ',
            'name_en' => 'General Assembly',
            'is_active' => true,
        ]);

        return (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $body->id,
            'meeting_code' => $code . '-' . strtoupper(substr(uniqid(), -6)),
            'meeting_kind' => 'general_assembly',
            'starts_at' => now()->addDays(5)->setTime(9, 0)->toDateTimeString(),
            'status' => 'scheduled',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createApprovedProxyAuthorization(array $overrides = []): int
    {
        $now = now();
        return (int) DB::table('governance_proxy_authorizations')->insertGetId(array_merge([
            'tenant_id' => $this->tenant->id,
            'shareholder_id' => $this->shareholderId,
            'representative_user_id' => null,
            'representative_name_am' => 'የተወካይ ስም',
            'representative_name_en' => 'Proxy Representative',
            'representative_identity_ciphertext' => null,
            'representative_contact' => null,
            'reference_code' => 'PX-ACCEPT-' . strtoupper(bin2hex(random_bytes(4))),
            'authority_scope' => 'general',
            'permitted_activities' => json_encode(['attend_meeting'], JSON_THROW_ON_ERROR),
            'restrictions' => null,
            'effective_from' => $now->toDateString(),
            'effective_until' => $now->copy()->addDays(10)->toDateString(),
            'status' => 'approved',
            'identity_verification_status' => 'verified',
            'identity_verified_by' => $this->admin->id,
            'identity_verified_at' => $now,
            'document_verification_status' => 'verified',
            'document_verified_by' => $this->plainUser->id,
            'document_verified_at' => $now,
            'submitted_by' => $this->admin->id,
            'submitted_at' => $now,
            'reviewed_by' => $this->plainUser->id,
            'reviewed_at' => $now,
            'decision_reason' => 'Acceptance fixture',
            'created_by' => $this->admin->id,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function createMeeting(string $code): int
    {
        return (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'governance_body_id' => $this->board->id,
            'meeting_code' => $code,
            'meeting_kind' => 'board',
            'starts_at' => now()->addDays(2)->setTime(9, 0)->toDateTimeString(),
            'status' => 'scheduled',
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createUser(string $prefix): User
    {
        return User::create([
            'email' => $prefix . '-' . uniqid() . '@meeting.test',
            'password' => bcrypt('password'),
            'first_name_en' => 'Meeting',
            'father_name_en' => ucfirst($prefix),
            'default_tenant_id' => $this->tenant->id,
            'locale' => 'am',
            'is_active' => true,
        ]);
    }

    private function createPermission(string $slug): Permission
    {
        return Permission::create([
            'slug' => $slug,
            'name_am' => $slug,
            'name_en' => $slug,
            'description_am' => $slug,
            'description_en' => $slug,
            'category' => 'governance',
            'scope' => 'tenant',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
            'is_system' => true,
        ]);
    }

    public function test_proxy_correction_resubmission_resets_all_prior_verification_and_review_evidence(): void
    {
        DB::table('shareholders')->where('id', $this->shareholderId)->update(['user_id' => $this->admin->id]);
        $updatePermission = $this->createPermission('governance.proxy.update_own');
        $this->admin->permissions()->attach($updatePermission->id);
        $this->grantTenantScopedPermissions($this->admin, $this->tenant, $this->admin->permissions()->pluck('id')->all());
        $this->admin->load('permissions');
        Sanctum::actingAs($this->admin, ['*']);
        $headers = ['X-Tenant-ID' => (string) $this->tenant->id];
        $meetingId = $this->createGeneralAssemblyMeeting('GA-PROXY-RESUBMIT');

        $created = $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.store'), [
            'shareholder_id' => $this->shareholderId,
            'representative_name_en' => 'Resubmission Candidate',
            'authority_scope' => 'general',
            'appointment_scope_type' => 'meeting',
            'appointment_scope_id' => $meetingId,
            'permitted_activities' => ['attend_meeting'],
            'effective_from' => now()->toDateString(),
        ])->assertCreated();
        $authorizationId = (int) $created->json('data.id');

        $makePrivateFile = function (string $name, string $mime): int {
            return (int) DB::table('files')->insertGetId([
                'user_id' => $this->admin->id,
                'tenant_id' => $this->tenant->id,
                'original_name' => $name,
                'display_name_en' => $name,
                'name' => $name,
                'mime_type' => $mime,
                'extension' => $mime === 'application/pdf' ? 'pdf' : 'jpg',
                'size' => 128,
                'path' => 'proxy-resubmission/' . $name,
                'disk' => 'local',
                'version' => 1,
                'parent_file_id' => null,
                'status' => 'published',
                'is_public' => false,
                'metadata' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };

        foreach ([
            ['signed_instrument', 'resubmission-instrument.pdf', 'application/pdf'],
            ['representative_identity', 'resubmission-identity.jpg', 'image/jpeg'],
        ] as [$type, $name, $mime]) {
            $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.documents.store', [
                'authorization' => $authorizationId,
            ]), [
                'file_id' => $makePrivateFile($name, $mime),
                'document_type' => $type,
            ])->assertCreated();
        }

        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.submit', [
            'authorization' => $authorizationId,
        ]))->assertOk();

        DB::table('governance_proxy_authorizations')->where('tenant_id', $this->tenant->id)
            ->where('id', $authorizationId)->update([
                'status' => 'correction_requested',
                'identity_verification_status' => 'failed',
                'identity_verified_by' => $this->plainUser->id,
                'identity_verified_at' => now(),
                'document_verification_status' => 'failed',
                'document_verified_by' => $this->plainUser->id,
                'document_verified_at' => now(),
                'reviewed_by' => $this->plainUser->id,
                'reviewed_at' => now(),
                'decision_reason' => 'Correct the representative evidence and resubmit.',
            ]);
        DB::table('governance_proxy_documents')->where('tenant_id', $this->tenant->id)
            ->where('authorization_id', $authorizationId)->update([
                'verification_status' => 'failed',
                'verified_by' => $this->plainUser->id,
                'verified_at' => now(),
                'verification_note' => 'Prior review must not carry forward.',
            ]);

        $this->withHeaders($headers)->patchJson(route('api.governance.proxy-authorizations.update', [
            'authorization' => $authorizationId,
        ]), ['representative_name_en' => 'Corrected Representative'])
            ->assertOk()->assertJsonPath('data.status', 'draft');

        $this->withHeaders($headers)->postJson(route('api.governance.proxy-authorizations.submit', [
            'authorization' => $authorizationId,
        ]))->assertOk()->assertJsonPath('data.status', 'submitted');

        $this->assertDatabaseHas('governance_proxy_authorizations', [
            'id' => $authorizationId,
            'status' => 'submitted',
            'identity_verification_status' => 'pending',
            'identity_verified_by' => null,
            'identity_verified_at' => null,
            'document_verification_status' => 'pending',
            'document_verified_by' => null,
            'document_verified_at' => null,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'decision_reason' => null,
        ]);
        $this->assertSame(2, DB::table('governance_proxy_documents')
            ->where('tenant_id', $this->tenant->id)->where('authorization_id', $authorizationId)
            ->where('verification_status', 'pending')->whereNull('verified_by')
            ->whereNull('verified_at')->whereNull('verification_note')->count());
    }

    public function test_canonical_proxy_rejection_route_requires_reject_permission_and_records_rejection(): void
    {
        $authorizationId = $this->createApprovedProxyAuthorization(['status' => 'reviewed']);
        $rejectPermission = $this->proxyRejectPermission;
        $rejector = $this->createUser('canonical-proxy-rejector');
        $rejector->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $rejector->permissions()->attach($rejectPermission->id);
        $this->grantTenantScopedPermissions($rejector, $this->tenant, $rejector->permissions()->pluck('id')->all());
        $rejector->load('permissions');
        Sanctum::actingAs($rejector, ['*']);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.proxy-authorizations.reject', [
                'authorization' => $authorizationId,
            ]), ['reason' => 'Rejected through the canonical rejection endpoint.'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->assertDatabaseHas('governance_proxy_events', [
            'tenant_id' => $this->tenant->id,
            'authorization_id' => $authorizationId,
            'actor_id' => $rejector->id,
            'event_type' => 'decision.rejected',
            'from_status' => 'reviewed',
            'to_status' => 'rejected',
        ]);

        $secondAuthorizationId = $this->createApprovedProxyAuthorization(['status' => 'reviewed']);
        $approvePermission = $this->proxyApprovePermission;
        $approverOnly = $this->createUser('canonical-proxy-approver-only');
        $approverOnly->tenants()->attach($this->tenant->id, ['joined_at' => now()]);
        $approverOnly->permissions()->attach($approvePermission->id);
        $this->grantTenantScopedPermissions($approverOnly, $this->tenant, $approverOnly->permissions()->pluck('id')->all());
        $approverOnly->load('permissions');
        Sanctum::actingAs($approverOnly, ['*']);

        $this->withHeaders(['X-Tenant-ID' => (string) $this->tenant->id])
            ->postJson(route('api.governance.proxy-authorizations.reject', [
                'authorization' => $secondAuthorizationId,
            ]), ['reason' => 'Approval authority must not imply rejection authority.'])
            ->assertForbidden();

        $this->assertDatabaseHas('governance_proxy_authorizations', [
            'id' => $secondAuthorizationId,
            'status' => 'reviewed',
        ]);
    }

}
