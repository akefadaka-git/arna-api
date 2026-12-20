<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\Data\RolePermissionGrants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Notifications\Models\PlatformNotification;
use MaaleArna\Arna\Core\Tenancy\Middleware\TenantMembershipMiddleware;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use MaaleArna\Arna\Core\Tenancy\Services\RequestTenantResolver;
use Tests\TestCase;

final class CommunicationConversationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('arna.tenant.context_resolver', RequestTenantResolver::class);
        Config::set('arna.tenant.isolation_enabled', true);
        $this->app['router']->aliasMiddleware('tenant.membership', TenantMembershipMiddleware::class);
    }

    public function test_all_six_approved_roles_have_isolated_workspace_conversation_access(): void
    {
        $tenant = Tenant::factory()->create();
        $roles = ['shareholder', 'board', 'ceo', 'tenant_admin', 'platform_admin', 'super_admin'];

        foreach ($roles as $slug) {
            if ($slug !== 'super_admin') {
                $this->assertContains('notifications.view', RolePermissionGrants::MAP[$slug]);
                foreach (['communications.conversation.create', 'communications.message.send', 'communications.group.manage'] as $permission) {
                    $this->assertContains($permission, RolePermissionGrants::MAP[$slug]);
                }
            } else {
                $this->assertSame(['*'], RolePermissionGrants::MAP[$slug]);
            }
            [$user] = $this->roleUser($tenant, $slug);
            $this->tenantRequest($user, $tenant)->getJson('/api/conversations')
                ->assertOk()
                ->assertJsonPath('success', true);
        }
    }

    public function test_group_messages_publish_to_only_active_conversation_participants(): void
    {
        $tenant = Tenant::factory()->create();
        [$sender] = $this->roleUser($tenant, 'ceo');
        [$recipient] = $this->roleUser($tenant, 'shareholder');
        [$outsider] = $this->roleUser($tenant, 'board');

        $created = $this->tenantRequest($sender, $tenant)->postJson('/api/conversations', [
            'kind' => 'group',
            'title' => 'Board working group',
            'participant_ids' => [$sender->id, $recipient->id],
        ])->assertCreated()->assertJsonPath('data.kind', 'group');
        $conversationId = $created->json('data.id');

        $this->tenantRequest($sender, $tenant)->postJson("/api/conversations/{$conversationId}/messages", [
            'body' => 'Agenda and supporting documents are ready.',
        ])->assertCreated();

        $this->assertDatabaseHas('communication_messages', [
            'conversation_id' => $conversationId, 'sender_id' => $sender->id,
            'body' => 'Agenda and supporting documents are ready.',
        ]);
        $this->assertSame(1, PlatformNotification::query()->where('tenant_id', $tenant->id)
            ->where('user_id', $recipient->id)->where('event_key', 'communication.message.created')->count());
        $this->assertSame(0, PlatformNotification::query()->where('tenant_id', $tenant->id)
            ->where('user_id', $outsider->id)->where('event_key', 'communication.message.created')->count());

        $this->tenantRequest($recipient, $tenant)->getJson("/api/conversations/{$conversationId}")
            ->assertOk()->assertJsonPath('data.messages.0.body', 'Agenda and supporting documents are ready.');

        [$newMember] = $this->roleUser($tenant, 'manager');
        $this->tenantRequest($sender, $tenant)->postJson("/api/conversations/{$conversationId}/participants", [
            'participant_ids' => [$newMember->id],
        ])->assertOk()->assertJsonPath('data.added', 1);
        $this->tenantRequest($newMember, $tenant)->getJson("/api/conversations/{$conversationId}")->assertOk();
        $this->tenantRequest($newMember, $tenant)->postJson("/api/conversations/{$conversationId}/leave")->assertOk();
        $this->tenantRequest($newMember, $tenant)->getJson("/api/conversations/{$conversationId}")->assertNotFound();

        $this->tenantRequest($outsider, $tenant)->getJson("/api/conversations/{$conversationId}")
            ->assertNotFound();
    }

    public function test_direct_conversation_requires_exactly_two_active_tenant_members(): void
    {
        $tenant = Tenant::factory()->create();
        [$sender] = $this->roleUser($tenant, 'ceo');
        [$recipient] = $this->roleUser($tenant, 'shareholder');
        $foreignTenant = Tenant::factory()->create();
        [$foreign] = $this->roleUser($foreignTenant, 'board');

        $this->tenantRequest($sender, $tenant)->postJson('/api/conversations', [
            'kind' => 'direct', 'participant_ids' => [$sender->id, $recipient->id],
        ])->assertCreated();

        $directId = $this->tenantRequest($sender, $tenant)->postJson('/api/conversations', [
            'kind' => 'direct', 'participant_ids' => [$sender->id, $recipient->id],
        ])->assertCreated()->json('data.id');

        $this->tenantRequest($sender, $tenant)->postJson("/api/conversations/{$directId}/participants", [
            'participant_ids' => [$foreign->id],
        ])->assertStatus(409);

        $this->tenantRequest($sender, $tenant)->postJson('/api/conversations', [
            'kind' => 'direct', 'participant_ids' => [$sender->id, $recipient->id, $foreign->id],
        ])->assertUnprocessable();

        $this->assertSame(1, DB::table('communication_conversations')->where('tenant_id', $tenant->id)->count());
    }

    public function test_conversation_routes_require_notifications_view_and_tenant_membership(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);

        $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/conversations')->assertForbidden()
            ->assertJsonPath('error.code', 'AUTH_PERMISSION_DENIED');
    }

    public function test_notification_read_permission_alone_does_not_grant_messaging_mutations(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $permission = Permission::updateOrCreate(['slug' => 'notifications.view'], [
            'name_am' => 'View notifications', 'name_en' => 'View notifications',
            'description_am' => 'Read only', 'description_en' => 'Read only',
            'category' => 'notifications', 'scope' => 'tenant', 'tenant_id' => null,
            'application_id' => null, 'is_active' => true, 'is_system' => false,
        ]);
        $role = Role::create([
            'name_en' => 'Read only acceptance role', 'slug' => 'communications-read-only-'.$user->id,
            'scope' => 'tenant', 'tenant_id' => $tenant->id, 'application_id' => null, 'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        $user->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => $user->id]);

        $this->tenantRequest($user, $tenant)->getJson('/api/conversations')->assertOk();
        $this->tenantRequest($user, $tenant)->postJson('/api/conversations', [
            'kind' => 'group', 'participant_ids' => [$user->id, $user->id + 1],
        ])->assertForbidden()->assertJsonPath('error.code', 'AUTH_PERMISSION_DENIED');

        [$peer] = $this->roleUser($tenant, 'ceo');
        $conversationId = $this->tenantRequest($peer, $tenant)->postJson('/api/conversations', [
            'kind' => 'direct', 'participant_ids' => [$peer->id, $user->id],
        ])->assertCreated()->json('data.id');
        $this->tenantRequest($user, $tenant)->getJson("/api/conversations/{$conversationId}")->assertOk();
        $this->tenantRequest($user, $tenant)->postJson("/api/conversations/{$conversationId}/messages", [
            'body' => 'This read-only identity must not send.',
        ])->assertForbidden()->assertJsonPath('error.code', 'AUTH_PERMISSION_DENIED');
    }

    public function test_user_cannot_read_or_send_to_a_conversation_in_another_tenant(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        [$owner] = $this->roleUser($tenantA, 'ceo');
        [$member] = $this->roleUser($tenantA, 'shareholder');
        [$intruder] = $this->roleUser($tenantB, 'board');

        $conversationId = $this->tenantRequest($owner, $tenantA)->postJson('/api/conversations', [
            'kind' => 'direct', 'participant_ids' => [$owner->id, $member->id],
        ])->assertCreated()->json('data.id');

        $this->tenantRequest($intruder, $tenantB)->getJson("/api/conversations/{$conversationId}")
            ->assertNotFound();
        $this->tenantRequest($intruder, $tenantB)->postJson("/api/conversations/{$conversationId}/messages", [
            'body' => 'Cross-tenant attempt',
        ])->assertNotFound();
    }

    private function roleUser(Tenant $tenant, string $roleSlug): array
    {
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id, ['status' => TenantMembership::STATUS_ACTIVE]);
        $permission = Permission::updateOrCreate(['slug' => 'notifications.view'], [
            'name_am' => 'ማሳወቂያዎችን ማየት', 'name_en' => 'View Personal Notifications',
            'description_am' => 'Test communication access', 'description_en' => 'Test communication access',
            'category' => 'notifications', 'scope' => 'tenant', 'tenant_id' => null,
            'application_id' => null, 'is_active' => true, 'is_system' => false,
        ]);
        $role = Role::create([
            'name_en' => 'Acceptance '.$roleSlug,
            'slug' => $roleSlug,
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'application_id' => null,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        foreach (['communications.conversation.create', 'communications.message.send', 'communications.group.manage'] as $permissionSlug) {
            $additionalPermission = Permission::updateOrCreate(['slug' => $permissionSlug], [
                'name_am' => $permissionSlug, 'name_en' => $permissionSlug,
                'description_am' => 'Test communications capability', 'description_en' => 'Test communications capability',
                'category' => 'communications', 'scope' => 'tenant', 'tenant_id' => null,
                'application_id' => null, 'is_active' => true, 'is_system' => false,
            ]);
            $role->permissions()->attach($additionalPermission->id, ['assigned_at' => now()]);
        }
        $user->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => $user->id]);
        return [$user, $role];
    }

    private function tenantRequest(User $user, Tenant $tenant): static
    {
        return $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenant->id);
    }
}
