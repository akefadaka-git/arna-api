<?php

declare(strict_types=1);

namespace Tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Listeners\InvalidateTenantAccessAssignmentCache;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use MaaleArna\Arna\Core\Tenancy\Events\TenantAccessAssignmentChanged;
use MaaleArna\Arna\Core\Security\Models\SecurityEvent;
use MaaleArna\Arna\Core\Tenancy\Services\TenantMembershipService;
use RuntimeException;
use Tests\TestCase;

final class TenantMembershipLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_suspending_a_membership_removes_tenant_access_and_records_security_event(): void
    {
        [$tenant, $member, $actor] = $this->createMembership();

        app(TenantMembershipService::class)->suspend(
            (int) $tenant->id,
            (int) $member->id,
            $actor,
            'Owner-directed suspension',
        );

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'status' => TenantMembership::STATUS_SUSPENDED,
        ]);

        $this->assertFalse(
            $member->activeTenants()->where('tenants.id', $tenant->id)->exists(),
        );

        $event = SecurityEvent::query()
            ->where('event_type', 'tenant.membership.status_changed')
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $actor->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame(TenantMembership::STATUS_ACTIVE, $event->event_data['previous_status']);
        $this->assertSame(TenantMembership::STATUS_SUSPENDED, $event->event_data['new_status']);
        $this->assertSame($member->id, $event->event_data['member_user_id']);
        $this->assertSame($actor->id, $event->event_data['actor_user_id']);
    }

    public function test_suspended_membership_can_be_reactivated(): void
    {
        [$tenant, $member, $actor] = $this->createMembership(TenantMembership::STATUS_SUSPENDED);

        app(TenantMembershipService::class)->reactivate(
            (int) $tenant->id,
            (int) $member->id,
            $actor,
            'Suspension reviewed',
        );

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'status' => TenantMembership::STATUS_ACTIVE,
        ]);

        $this->assertTrue(
            $member->activeTenants()->where('tenants.id', $tenant->id)->exists(),
        );
    }

    public function test_revoked_membership_cannot_be_reactivated(): void
    {
        [$tenant, $member, $actor] = $this->createMembership(TenantMembership::STATUS_REVOKED);

        $this->expectException(DomainException::class);

        app(TenantMembershipService::class)->reactivate(
            (int) $tenant->id,
            (int) $member->id,
            $actor,
            'Attempted reactivation',
        );
    }

    public function test_membership_transition_rolls_back_when_security_event_cannot_be_persisted(): void
    {
        [$tenant, $member] = $this->createMembership();

        // The security_events.user_id foreign key rejects this nonexistent
        // actor. SecurityEventService catches the DB error and returns null;
        // the lifecycle service must then abort the enclosing transaction.
        try {
            app(TenantMembershipService::class)->suspend(
                (int) $tenant->id,
                (int) $member->id,
                999999999,
                'Invalid actor must not produce an unaudited transition',
            );

            $this->fail('A transition without a durable security event must fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('security event could not be persisted', $exception->getMessage());
        }

        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'status' => TenantMembership::STATUS_ACTIVE,
        ]);

        $this->assertDatabaseMissing('security_events', [
            'event_type' => 'tenant.membership.status_changed',
            'tenant_id' => $tenant->id,
        ]);
    }

    public function test_transition_fails_when_membership_does_not_exist(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $member = User::factory()->create(['is_active' => true]);

        $this->expectException(RuntimeException::class);

        app(TenantMembershipService::class)->suspend(
            (int) $tenant->id,
            (int) $member->id,
        );
    }

    public function test_membership_transitions_dispatch_cache_invalidation_for_the_affected_user(): void
    {
        [$tenant, $member, $actor] = $this->createMembership();

        $permission = Permission::query()->create([
            'name_en' => 'Membership Cache Probe',
            'slug' => 'membership.cache.probe.'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Membership Cache Role',
            'slug' => 'membership-cache-role-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'role_id' => $role->id,
            'assigned_by' => $actor->id,
            'status' => 'active',
            'reason' => 'Membership cache invalidation regression',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $authorization = app(AuthorizationService::class);
        $listener = new InvalidateTenantAccessAssignmentCache($authorization);
        Event::fake([TenantAccessAssignmentChanged::class]);

        self::assertTrue($authorization->hasPermission($permission->slug, $member, $tenant->id));

        $service = app(TenantMembershipService::class);
        $service->suspend((int) $tenant->id, (int) $member->id, $actor, 'Suspend membership');
        Event::assertDispatched(TenantAccessAssignmentChanged::class, fn ($event): bool =>
            $event->tenantId === (int) $tenant->id
            && $event->subjectType === 'user'
            && $event->subjectId === (int) $member->id
        );
        self::assertFalse(
            $authorization->hasPermission($permission->slug, $member, $tenant->id),
            'The membership fingerprint must reject a cached tenant-role grant even before listener delivery.',
        );
        $listener->handle(new TenantAccessAssignmentChanged((int) $tenant->id, 'user', (int) $member->id));
        self::assertFalse($authorization->hasPermission($permission->slug, $member, $tenant->id));

        $service->reactivate((int) $tenant->id, (int) $member->id, $actor, 'Restore membership');
        $listener->handle(new TenantAccessAssignmentChanged((int) $tenant->id, 'user', (int) $member->id));
        self::assertTrue($authorization->hasPermission($permission->slug, $member, $tenant->id));

        $service->revoke((int) $tenant->id, (int) $member->id, $actor, 'Revoke membership');
        $listener->handle(new TenantAccessAssignmentChanged((int) $tenant->id, 'user', (int) $member->id));
        self::assertFalse($authorization->hasPermission($permission->slug, $member, $tenant->id));
    }

    /** @return array{Tenant, User, User} */
    private function createMembership(string $status = TenantMembership::STATUS_ACTIVE): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $member = User::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);

        $member->tenants()->attach($tenant->id, [
            'joined_at' => now(),
            'status' => $status,
        ]);

        return [$tenant, $member, $actor];
    }
}
