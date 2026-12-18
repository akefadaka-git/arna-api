<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Notifications\Models\PlatformNotification;
use MaaleArna\Arna\Core\Notifications\Services\NotificationService;
use MaaleArna\Arna\Core\Tenancy\Middleware\TenantMembershipMiddleware;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use MaaleArna\Arna\Core\Tenancy\Services\RequestTenantResolver;
use Tests\TestCase;

final class CentralNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('arna.tenant.context_resolver', RequestTenantResolver::class);
        Config::set('arna.tenant.isolation_enabled', true);
        $this->app['router']->aliasMiddleware('tenant.membership', TenantMembershipMiddleware::class);
    }

    private function grantWelcomeAccess(User $user, Tenant $tenant): void
    {
        foreach ([
            'app.app.access' => ['category' => 'app_access', 'scope' => 'application', 'tenant_id' => null],
            'announcement.view' => ['category' => 'announcements', 'scope' => 'tenant', 'tenant_id' => $tenant->id],
        ] as $slug => $attributes) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name_am' => $slug,
                    'name_en' => $slug,
                    ...$attributes,
                    'is_active' => true,
                    'is_system' => false,
                ],
            );
            $user->permissions()->syncWithoutDetaching([
                $permission->id => ['assigned_at' => now()],
            ]);
        }

        $this->grantNotificationView($user, $tenant);
    }

    private function grantNotificationView(User $user, Tenant $tenant): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'notifications.view'],
            [
                'name_am' => 'ማሳወቂያዎችን ማየት',
                'name_en' => 'View Personal Notifications',
                'category' => 'notifications',
                'scope' => 'tenant',
                'tenant_id' => $tenant->id,
                'is_active' => true,
                'is_system' => false,
            ],
        );

        $user->permissions()->syncWithoutDetaching([
            $permission->id => ['assigned_at' => now()],
        ]);
    }

    public function test_inbox_is_scoped_to_authenticated_user_and_active_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();
        $recipient = User::factory()->create();
        $otherUser = User::factory()->create();

        $recipient->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $otherUser->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $otherUser->tenants()->attach($otherTenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $this->grantNotificationView($recipient, $tenant);

        app(NotificationService::class)->publish($tenant, [$recipient, $otherUser], [
            'event_key' => 'test.event',
            'category' => 'system',
            'title' => ['am' => 'ሙከራ', 'en' => 'Test'],
            'dedupe_key' => 'test-event-1',
        ]);

        $response = $this->actingAs($recipient, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/notifications');

        $response->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.unread_count', 1)
            ->assertJsonPath('data.items.0.title.en', 'Test')
            ->assertJsonPath('data.items.0.event_key', 'test.event');
    }

    public function test_notification_routes_require_the_canonical_view_permission(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/notifications')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'AUTH_PERMISSION_DENIED');
    }

    public function test_user_cannot_mark_another_users_notification_as_read(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $intruder = User::factory()->create();

        $owner->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $intruder->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $this->grantNotificationView($intruder, $tenant);

        $notification = app(NotificationService::class)->publish($tenant, [$owner], [
            'event_key' => 'test.private',
            'category' => 'system',
            'title' => ['en' => 'Private'],
        ])[0];

        $this->actingAs($intruder, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/notifications/'.$notification->id.'/read')
            ->assertNotFound();
    }

    public function test_mixed_valid_and_invalid_recipients_roll_back_the_entire_publication(): void
    {
        $tenant = Tenant::factory()->create();
        $validRecipient = User::factory()->create();
        $nonMemberRecipient = User::factory()->create();
        $validRecipient->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);

        try {
            app(NotificationService::class)->publish($tenant, [$validRecipient, $nonMemberRecipient], [
                'event_key' => 'test.atomic',
                'category' => 'system',
                'title' => ['en' => 'Atomic publication'],
            ]);
            $this->fail('Publishing to a non-member recipient must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Every notification recipient must be an active member of the target tenant.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(
            0,
            PlatformNotification::query()->where('tenant_id', $tenant->id)->count(),
            'The valid recipient must not retain a notification when a later recipient fails validation.',
        );
    }

    public function test_mark_all_read_changes_only_the_authenticated_users_notifications(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $owner->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $otherUser->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $this->grantNotificationView($owner, $tenant);

        app(NotificationService::class)->publish($tenant, [$owner], [
            'event_key' => 'test.owner',
            'category' => 'system',
            'title' => ['en' => 'Owner notification'],
        ]);
        app(NotificationService::class)->publish($tenant, [$otherUser], [
            'event_key' => 'test.other',
            'category' => 'system',
            'title' => ['en' => 'Other notification'],
        ]);

        $this->actingAs($owner, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.updated', 1);

        $this->assertNotNull(PlatformNotification::query()->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->value('read_at'));
        $this->assertNull(PlatformNotification::query()->where('tenant_id', $tenant->id)->where('user_id', $otherUser->id)->value('read_at'));
    }

    public function test_notification_from_another_tenant_cannot_be_marked_read(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $owner->tenants()->attach($tenantA->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $intruder->tenants()->attach($tenantB->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $this->grantNotificationView($intruder, $tenantB);

        $notification = app(NotificationService::class)->publish($tenantA, [$owner], [
            'event_key' => 'test.cross-tenant',
            'category' => 'system',
            'title' => ['en' => 'Tenant A only'],
        ])[0];

        $this->actingAs($intruder, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenantB->id)
            ->postJson('/api/notifications/'.$notification->id.'/read')
            ->assertNotFound();

        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_notification_endpoints_require_a_resolved_tenant(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/notifications/unread-count')
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'TENANT_REQUIRED');
    }

    public function test_publish_rejects_stale_tenant_instance_after_deactivation(): void
    {
        $tenant = Tenant::factory()->create();
        $recipient = User::factory()->create();
        $recipient->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $staleTenant = clone $tenant;
        $tenant->forceFill(['is_active' => false])->save();

        $this->expectException(\InvalidArgumentException::class);
        app(NotificationService::class)->publish($staleTenant, [$recipient], [
            'event_key' => 'test.stale-tenant', 'category' => 'system', 'title' => ['en' => 'Must not publish'],
        ]);
    }

    public function test_publish_rejects_stale_recipient_instance_after_deactivation(): void
    {
        $tenant = Tenant::factory()->create();
        $recipient = User::factory()->create();
        $recipient->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $staleRecipient = clone $recipient;
        $recipient->forceFill(['is_active' => false])->save();

        $this->expectException(\InvalidArgumentException::class);
        app(NotificationService::class)->publish($tenant, [$staleRecipient], [
            'event_key' => 'test.stale-recipient', 'category' => 'system', 'title' => ['en' => 'Must not publish'],
        ]);
    }

    public function test_publish_rejects_inactive_tenant(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => false]);
        $recipient = User::factory()->create();
        $recipient->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);

        $this->expectException(\InvalidArgumentException::class);
        app(NotificationService::class)->publish($tenant, [$recipient], [
            'event_key' => 'test.inactive-tenant', 'category' => 'system', 'title' => ['en' => 'Must not publish'],
        ]);
    }

    public function test_publish_rejects_inactive_recipient(): void
    {
        $tenant = Tenant::factory()->create();
        $recipient = User::factory()->create(['is_active' => false]);
        $recipient->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);

        $this->expectException(\InvalidArgumentException::class);
        app(NotificationService::class)->publish($tenant, [$recipient], [
            'event_key' => 'test.inactive-recipient', 'category' => 'system', 'title' => ['en' => 'Must not publish'],
        ]);
    }


    public function test_welcome_feed_returns_only_the_authenticated_recipients_notifications(): void
    {
        $tenant = Tenant::factory()->create();
        $recipient = User::factory()->create();
        $otherUser = User::factory()->create();
        $recipient->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $otherUser->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $this->grantWelcomeAccess($recipient, $tenant);

        app(NotificationService::class)->publish($tenant, [$recipient, $otherUser], [
            'event_key' => 'welcome.feed.test',
            'category' => 'system',
            'title' => ['am' => 'የWelcome ሙከራ', 'en' => 'Welcome feed test'],
            'dedupe_key' => 'welcome-feed-recipient-scope',
        ]);

        $insertAnnouncement = function (User $target, string $reference, ?string $expiresAt, ?string $deliveredAt) use ($tenant): void {
            $announcementId = (string) Str::uuid();
            $now = now();
            DB::table('communication_announcements')->insert([
                'id' => $announcementId,
                'tenant_id' => $tenant->id,
                'created_by' => $target->id,
                'reference' => $reference,
                'title' => json_encode(['am' => 'ማስታወቂያ', 'en' => 'Company update'], JSON_THROW_ON_ERROR),
                'content' => 'Welcome content body',
                'content_locale' => 'en',
                'priority' => 'normal',
                'status' => 'published',
                'requires_acknowledgement' => true,
                'published_at' => $now,
                'expires_at' => $expiresAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('communication_announcement_recipients')->insert([
                'id' => (string) Str::uuid(),
                'announcement_id' => $announcementId,
                'tenant_id' => $tenant->id,
                'user_id' => $target->id,
                'delivered_at' => $deliveredAt,
                'read_at' => null,
                'acknowledged_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        };

        $insertAnnouncement($recipient, 'ANN-WELCOME-1', null, now()->toDateTimeString());
        $insertAnnouncement($recipient, 'ANN-EXPIRED', now()->subDay()->toDateTimeString(), now()->toDateTimeString());
        $insertAnnouncement($recipient, 'ANN-NOT-DELIVERED', null, null);
        $insertAnnouncement($otherUser, 'ANN-OTHER-USER', null, now()->toDateTimeString());

        $response = $this->actingAs($recipient, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/welcome');

        $response->assertOk()
            ->assertJsonPath('data.notifications.unread_count', 1)
            ->assertJsonPath('data.notifications.items.0.title.en', 'Welcome feed test')
            ->assertJsonPath('data.notifications.items.0.event_key', 'welcome.feed.test')
            ->assertJsonCount(1, 'data.updates')
            ->assertJsonPath('data.updates.0.reference', 'ANN-WELCOME-1')
            ->assertJsonPath('data.updates.0.content', 'Welcome content body')
            ->assertJsonPath('data.updates.0.content_locale', 'en')
            ->assertJsonPath('data.updates.0.acknowledged_at', null);

        // Cache-Control directives are semantically unordered; Symfony may normalize their order.
        $cacheControlDirectives = array_map(
            'trim',
            explode(',', (string) $response->headers->get('Cache-Control')),
        );
        sort($cacheControlDirectives);

        $this->assertSame(['no-store', 'private'], $cacheControlDirectives);
    }


}
