<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ConversationApiTest extends TestCase
{
    use RefreshDatabase;

    private function actorWithPermission(Tenant $tenant): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $user->tenants()->attach($tenant->id);
        $permission = Permission::query()->where('slug', 'ai.conversation.use')->firstOrFail();
        $role = Role::create([
            'name_am' => 'AI fixture',
            'name_en' => 'AI fixture',
            'slug' => 'ai_fixture_' . $user->id,
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);

        return $user;
    }

    #[Test]
    public function conversation_and_message_are_persisted_with_execution_disabled_and_idempotency(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = $this->actorWithPermission($tenant);
        $headers = ['X-Tenant-ID' => (string) $tenant->id];

        $created = $this->actingAs($actor, 'sanctum')->withHeaders($headers)
            ->postJson('/api/ai/conversations', ['agent_key' => 'executive_intelligence', 'title' => 'Quarterly review'])
            ->assertCreated()
            ->assertJsonPath('data.execution.status', 'disabled');
        $conversationId = $created->json('data.conversation.id');

        $key = (string) \Illuminate\Support\Str::uuid();
        $payload = ['content' => 'Summarize the approved operating metrics.', 'idempotency_key' => $key];
        $first = $this->withHeaders($headers)->postJson("/api/ai/conversations/{$conversationId}/messages", $payload)
            ->assertCreated()->assertJsonPath('data.execution.status', 'disabled');
        $second = $this->withHeaders($headers)->postJson("/api/ai/conversations/{$conversationId}/messages", $payload)
            ->assertCreated()->assertJsonPath('data.message.id', $first->json('data.message.id'));

        $this->assertDatabaseCount('arna_ai_messages', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai.conversation.created', 'tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai.message.stored', 'tenant_id' => $tenant->id]);
    }

    #[Test]
    public function another_actor_and_another_tenant_cannot_read_or_mutate_a_conversation(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $owner = $this->actorWithPermission($tenantA);
        $otherActor = $this->actorWithPermission($tenantA);
        $otherTenantActor = $this->actorWithPermission($tenantB);

        $created = $this->actingAs($owner, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenantA->id)
            ->postJson('/api/ai/conversations', ['agent_key' => 'executive_intelligence'])
            ->assertCreated();
        $id = $created->json('data.conversation.id');

        $this->actingAs($otherActor, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenantA->id)
            ->getJson("/api/ai/conversations/{$id}")->assertNotFound();
        $this->actingAs($otherTenantActor, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenantB->id)
            ->postJson("/api/ai/conversations/{$id}/archive")->assertNotFound();
    }

    #[Test]
    public function unauthenticated_and_unpermitted_requests_are_denied(): void
    {
        $this->getJson('/api/ai/conversations')->assertUnauthorized();

        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $user->tenants()->attach($tenant->id);

        $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/ai/conversations')->assertForbidden();
    }

    #[Test]
    public function client_supplied_tenant_and_actor_ids_do_not_change_server_resolved_ownership(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $actor = $this->actorWithPermission($tenantA);

        $response = $this->actingAs($actor, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenantA->id)
            ->postJson('/api/ai/conversations', [
                'agent_key' => 'executive_intelligence',
                'tenant_id' => $tenantB->id,
                'actor_id' => 999999,
                'user_id' => 999999,
            ])->assertCreated();

        $id = $response->json('data.conversation.id');
        $this->assertDatabaseHas('arna_ai_conversations', [
            'id' => $id,
            'tenant_id' => $tenantA->id,
            'user_id' => $actor->id,
        ]);
        $this->assertDatabaseMissing('arna_ai_conversations', [
            'id' => $id,
            'tenant_id' => $tenantB->id,
        ]);
    }

    #[Test]
    public function archived_conversations_reject_new_messages(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = $this->actorWithPermission($tenant);
        $headers = ['X-Tenant-ID' => (string) $tenant->id];

        $created = $this->actingAs($actor, 'sanctum')->withHeaders($headers)
            ->postJson('/api/ai/conversations', ['agent_key' => 'executive_intelligence'])
            ->assertCreated();
        $id = $created->json('data.conversation.id');

        $this->withHeaders($headers)->postJson("/api/ai/conversations/{$id}/archive")
            ->assertOk()
            ->assertJsonPath('data.conversation.status', 'archived');

        $this->withHeaders($headers)->postJson("/api/ai/conversations/{$id}/messages", [
            'content' => 'This must not be stored.',
        ])->assertStatus(422);

        $this->assertDatabaseCount('arna_ai_messages', 0);
    }

}
