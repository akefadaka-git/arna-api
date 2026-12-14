<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ConversationEvidenceApiTest extends TestCase
{
    use RefreshDatabase;

    private function actor(Tenant $tenant, bool $withPeoplePermission): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $user->tenants()->attach($tenant->id);

        $conversationPermission = Permission::query()->where('slug', 'ai.conversation.use')->firstOrFail();
        $role = Role::create([
            'name_am' => 'Evidence fixture',
            'name_en' => 'Evidence fixture',
            'slug' => 'evidence_fixture_' . $user->id,
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $permissionIds = [$conversationPermission->id];

        if ($withPeoplePermission) {
            $peoplePermission = Permission::query()->firstOrCreate(
                ['slug' => 'people.workforce.view'],
                [
                    'name_am' => 'የሠራተኛ ኃይል እይታ',
                    'name_en' => 'View workforce',
                    'description_am' => 'የሠራተኛ ኃይል ድምር መረጃን ይመልከቱ።',
                    'description_en' => 'View aggregate workforce evidence.',
                    'category' => 'people',
                    'scope' => 'tenant',
                    'tenant_id' => null,
                    'application_id' => null,
                    'is_active' => true,
                ],
            );
            $permissionIds[] = $peoplePermission->id;
        }

        $role->permissions()->attach($permissionIds);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function createConversation(Tenant $tenant, User $actor): string
    {
        $response = $this->actingAs($actor, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson('/api/ai/conversations', ['agent_key' => 'people_intelligence'])
            ->assertCreated();

        return (string) $response->json('data.conversation.id');
    }

    #[Test]
    public function authorized_people_reader_receives_a_sanitized_source_backed_evidence_card(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = $this->actor($tenant, true);
        DB::table('employees')->insert([
            'tenant_id' => $tenant->id,
            'employee_number' => 'PRIVATE-EMPLOYEE-001',
            'user_id' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => null,
        ]);

        $conversationId = $this->createConversation($tenant, $actor);

        $response = $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson("/api/ai/conversations/{$conversationId}/evidence?domain=people&metric=active_workforce")
            ->assertOk()
            ->assertJsonPath('data.status', 'available')
            ->assertJsonPath('data.items.0.source.reference', 'people://workforce/active')
            ->assertJsonPath('data.items.0.metric', 'active_workforce')
            ->assertJsonPath('data.items.0.values.active', 1)
            ->assertJsonPath('data.items.0.summary', 'Active workforce count: 1.');

        self::assertStringNotContainsString('PRIVATE-EMPLOYEE-001', $response->getContent());
        self::assertStringNotContainsString('"tenant_id"', $response->getContent());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'ai.evidence.retrieved',
            'tenant_id' => $tenant->id,
            'resource_id' => $conversationId,
        ]);
    }

    #[Test]
    public function conversation_permission_alone_does_not_grant_people_evidence_access(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = $this->actor($tenant, false);
        $conversationId = $this->createConversation($tenant, $actor);

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson("/api/ai/conversations/{$conversationId}/evidence?domain=people&metric=active_workforce")
            ->assertForbidden();

        $this->assertDatabaseMissing('audit_logs', [
            'action' => 'ai.evidence.retrieved',
            'tenant_id' => $tenant->id,
            'resource_id' => $conversationId,
        ]);
    }

    #[Test]
    public function another_actor_cannot_attach_evidence_to_a_conversation_they_do_not_own(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $owner = $this->actor($tenant, true);
        $otherActor = $this->actor($tenant, true);
        $conversationId = $this->createConversation($tenant, $owner);

        $this->actingAs($otherActor, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson("/api/ai/conversations/{$conversationId}/evidence?domain=people&metric=active_workforce")
            ->assertNotFound();
    }

    #[Test]
    public function client_cannot_select_an_unregistered_domain_or_metric(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = $this->actor($tenant, true);
        $conversationId = $this->createConversation($tenant, $actor);

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson("/api/ai/conversations/{$conversationId}/evidence?domain=finance&metric=ledger")
            ->assertUnprocessable();
    }

    #[Test]
    public function client_supplied_actor_and_tenant_ids_are_ignored(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $actor = $this->actor($tenant, true);
        $conversationId = $this->createConversation($tenant, $actor);

        $this->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson("/api/ai/conversations/{$conversationId}/evidence?domain=people&metric=active_workforce&tenant_id={$otherTenant->id}&actor_id=999999")
            ->assertOk()
            ->assertJsonPath('data.status', 'available');
    }
}
