<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Config;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Notifications\Models\PlatformNotification;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareholderNotificationDeliveryService;
use MaaleArna\Arna\Core\Tenancy\Middleware\TenantMembershipMiddleware;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use MaaleArna\Arna\Core\Tenancy\Services\RequestTenantResolver;
use Tests\TestCase;

final class ShareholderLifecycleNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('arna.tenant.context_resolver', RequestTenantResolver::class);
        Config::set('arna.tenant.isolation_enabled', true);
        $this->app['router']->aliasMiddleware('tenant.membership', TenantMembershipMiddleware::class);
    }

    public function test_registration_notifies_permissioned_shareholder_governance_finance_and_admin_audiences(): void
    {
        $this->assertArrayHasKey('shareholder:retry-notification-deliveries', Artisan::all());

        $tenant = Tenant::factory()->create();
        $operator = User::factory()->create(['default_tenant_id' => $tenant->id]);
        $operator->tenants()->attach($tenant->id, [
            'status' => TenantMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        foreach ([
            'shareholder.create',
            'shareholder.view',
            'notifications.view',
            'governance.body.view',
            'finance.entity.view',
            'platform.overview.read',
            'audit.view',
        ] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name_am' => $slug,
                    'name_en' => $slug,
                    'description_am' => $slug,
                    'description_en' => $slug,
                    'category' => 'test',
                    'scope' => 'tenant',
                    'tenant_id' => $tenant->id,
                    'is_active' => true,
                    'is_system' => false,
                ],
            );

            $this->grantTenantPermission($operator, $tenant, $permission);
        }

        $response = $this->actingAs($operator, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson(route('api.shareholders.store'), [
                'shareholder_type' => 'individual',
                'first_name_am' => 'ሙከራ',
                'father_name_am' => 'ተፈራ',
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.shareholder_number', 'SH-000001');

        foreach (['shareholder', 'governance', 'finance', 'administration', 'audit'] as $category) {
            $this->assertDatabaseHas('platform_notifications', [
                'tenant_id' => $tenant->id,
                'user_id' => $operator->id,
                'event_key' => 'shareholder.registered',
                'category' => $category,
            ]);
        }

        $this->assertSame(
            5,
            PlatformNotification::query()
                ->where('tenant_id', $tenant->id)
                ->where('user_id', $operator->id)
                ->where('event_key', 'shareholder.registered')
                ->count(),
        );

        $delivery = DB::table('shareholder_notification_deliveries')
            ->where('tenant_id', $tenant->id)
            ->where('recipient_user_id', $operator->id)
            ->where('event_key', 'shareholder.registered')
            ->first();
        $this->assertNotNull($delivery);
        $this->assertSame('delivered', $delivery->status);

        DB::table('shareholder_notification_deliveries')->where('id', $delivery->id)
            ->update(['status' => 'failed', 'last_error' => 'synthetic retry test']);
        $attempted = app(ShareholderNotificationDeliveryService::class)->retryPending(10);
        $this->assertGreaterThanOrEqual(1, $attempted);
        $this->assertSame('delivered', DB::table('shareholder_notification_deliveries')
            ->where('id', $delivery->id)->value('status'));
        $this->assertSame(5, PlatformNotification::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $operator->id)
            ->where('event_key', 'shareholder.registered')
            ->count(), 'Outbox replay must not duplicate inbox notifications.');
    }

    public function test_linked_self_service_shareholder_receives_portal_deep_link(): void
    {
        $tenant = Tenant::factory()->create();
        $operator = User::factory()->create(['default_tenant_id' => $tenant->id]);
        $shareholderUser = User::factory()->create(['default_tenant_id' => $tenant->id]);

        foreach ([$operator, $shareholderUser] as $user) {
            $user->tenants()->attach($tenant->id, [
                'status' => TenantMembership::STATUS_ACTIVE,
                'joined_at' => now(),
            ]);
        }

        foreach (['shareholder.create', 'shareholder.view', 'notifications.view'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name_am' => $slug,
                    'name_en' => $slug,
                    'description_am' => $slug,
                    'description_en' => $slug,
                    'category' => 'test',
                    'scope' => 'tenant',
                    'tenant_id' => $tenant->id,
                    'is_active' => true,
                    'is_system' => false,
                ],
            );
            $this->grantTenantPermission($operator, $tenant, $permission);
        }

        foreach (['shareholder.view_own', 'notifications.view'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name_am' => $slug,
                    'name_en' => $slug,
                    'description_am' => $slug,
                    'description_en' => $slug,
                    'category' => 'test',
                    'scope' => 'tenant',
                    'tenant_id' => $tenant->id,
                    'is_active' => true,
                    'is_system' => false,
                ],
            );
            $this->grantTenantPermission($shareholderUser, $tenant, $permission);
        }

        $this->actingAs($operator, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson(route('api.shareholders.store'), [
                'shareholder_type' => 'individual',
                'first_name_am' => 'የፖርታል',
                'user_id' => $shareholderUser->id,
            ])->assertCreated();

        $this->assertDatabaseHas('platform_notifications', [
            'tenant_id' => $tenant->id,
            'user_id' => $shareholderUser->id,
            'event_key' => 'shareholder.registered',
            'category' => 'shareholder',
            'action_route_name' => 'portal-my-holdings',
        ]);

        $delivery = DB::table('shareholder_notification_deliveries')
            ->where('tenant_id', $tenant->id)
            ->where('recipient_user_id', $shareholderUser->id)
            ->where('audience', 'shareholder')
            ->first();
        $this->assertNotNull($delivery);

        $viewOwnPermissionId = Permission::query()->where('slug', 'shareholder.view_own')->value('id');
        $shareholderUser->permissions()->detach($viewOwnPermissionId);
        DB::table('scoped_permission_assignments')
            ->where('tenant_id', $tenant->id)
            ->where('subject_type', 'user')
            ->where('subject_id', $shareholderUser->id)
            ->where('permission_id', $viewOwnPermissionId)
            ->update([
                'status' => 'revoked',
                'revoked_at' => now(),
                'revoked_by' => $operator->id,
                'revocation_reason' => 'Notification regression permission revocation',
                'updated_at' => now(),
            ]);
        app(AuthorizationService::class)->clearUserCache($shareholderUser);
        DB::table('shareholder_notification_deliveries')->where('id', $delivery->id)
            ->update(['status' => 'failed']);

        app(ShareholderNotificationDeliveryService::class)->retryPending(10);

        $this->assertSame('suppressed', DB::table('shareholder_notification_deliveries')
            ->where('id', $delivery->id)->value('status'));
    }

    public function test_registration_does_not_notify_tenant_members_without_notification_permission(): void
    {
        $tenant = Tenant::factory()->create();
        $operator = User::factory()->create(['default_tenant_id' => $tenant->id]);
        $observer = User::factory()->create(['default_tenant_id' => $tenant->id]);

        foreach ([$operator, $observer] as $user) {
            $user->tenants()->attach($tenant->id, [
                'status' => TenantMembership::STATUS_ACTIVE,
                'joined_at' => now(),
            ]);
        }

        foreach (['shareholder.create', 'shareholder.view'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name_am' => $slug,
                    'name_en' => $slug,
                    'description_am' => $slug,
                    'description_en' => $slug,
                    'category' => 'test',
                    'scope' => 'tenant',
                    'tenant_id' => $tenant->id,
                    'is_active' => true,
                    'is_system' => false,
                ],
            );
            $this->grantTenantPermission($operator, $tenant, $permission);
        }

        $this->actingAs($operator, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson(route('api.shareholders.store'), [
                'shareholder_type' => 'individual',
                'first_name_am' => 'ሙከራ',
            ])->assertCreated();

        $this->assertSame(
            0,
            PlatformNotification::query()->where('tenant_id', $tenant->id)->count(),
            'A domain permission alone must not bypass the personal notification inbox permission.',
        );
    }
    private function grantTenantPermission(User $user, Tenant $tenant, Permission $permission): void
    {
        $user->permissions()->syncWithoutDetaching([
            $permission->id => ['assigned_at' => now()],
        ]);

        DB::table('scoped_permission_assignments')->insertOrIgnore([
            'tenant_id' => $tenant->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'permission_id' => $permission->id,
            'scope_type' => 'tenant',
            'status' => 'active',
            'assigned_at' => now(),
            'assigned_by' => $user->id,
            'reason' => 'Shareholder notification test fixture',
            'valid_from' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(AuthorizationService::class)->clearUserCache($user);
    }

}
