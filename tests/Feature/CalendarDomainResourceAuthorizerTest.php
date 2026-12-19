<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Calendar\Services\CalendarDomainResourceAuthorizer;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceBody;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceMeeting;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\People\Models\PersonTenantAccess;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

final class CalendarDomainResourceAuthorizerTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_domain_resource_types_fail_closed(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        app(TenantContextService::class)->setTenantById($tenant->getKey());
        $actor = User::factory()->create();

        $this->expectException(NotFoundHttpException::class);
        app(CalendarDomainResourceAuthorizer::class)->resolveAndAuthorize(
            $actor, 1, 'finance', 'arbitrary_model', '1',
        );
    }

    public function test_person_reference_uses_canonical_read_policy_without_people_manage_permission(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        app(TenantContextService::class)->setTenantById($tenant->getKey());
        $this->grantTenantMembership($tenant, $actor);

        $person = Person::query()->create([
            'first_name_am' => 'ሙከራ',
            'first_name_en' => 'Test',
        ]);
        PersonTenantAccess::query()->create([
            'person_id' => $person->getKey(),
            'tenant_id' => $tenant->getKey(),
            'created_by' => $actor->getKey(),
            'status' => 'active',
        ]);

        $resolved = app(CalendarDomainResourceAuthorizer::class)->resolveAndAuthorize(
            $actor, $tenant->getKey(), 'people', 'person', (string) $person->getKey(),
        );

        $this->assertSame($person->getKey(), $resolved->getKey());
        $this->assertTrue(Gate::forUser($actor)->allows('viewAny', Person::class));
        $this->assertFalse($actor->permissions()->where('slug', 'people.manage')->exists());
    }

    public function test_person_reference_is_denied_without_active_tenant_membership(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        app(TenantContextService::class)->setTenantById($tenant->getKey());
        $person = Person::query()->create(['first_name_en' => 'Tenant member required']);
        PersonTenantAccess::query()->create([
            'person_id' => $person->getKey(),
            'tenant_id' => $tenant->getKey(),
            'created_by' => $actor->getKey(),
            'status' => 'active',
        ]);

        $this->expectException(AuthorizationException::class);
        app(CalendarDomainResourceAuthorizer::class)->resolveAndAuthorize(
            $actor, $tenant->getKey(), 'people', 'person', (string) $person->getKey(),
        );
    }

    public function test_person_reference_without_tenant_access_is_not_resolvable(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        app(TenantContextService::class)->setTenantById($tenant->getKey());
        $this->grantTenantMembership($tenant, $actor);
        $person = Person::query()->create(['first_name_en' => 'Outside tenant']);

        $this->expectException(NotFoundHttpException::class);
        app(CalendarDomainResourceAuthorizer::class)->resolveAndAuthorize(
            $actor, $tenant->getKey(), 'people', 'person', (string) $person->getKey(),
        );
    }

    public function test_resource_authorization_rejects_a_tenant_context_mismatch(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        app(TenantContextService::class)->setTenantById($otherTenant->getKey());

        $this->expectException(NotFoundHttpException::class);
        app(CalendarDomainResourceAuthorizer::class)->resolveAndAuthorize(
            $actor, $tenant->getKey(), 'finance', 'legal_entity', '1',
        );
    }

    public function test_governance_meeting_link_requires_governance_view_permission_and_is_tenant_scoped(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        app(TenantContextService::class)->setTenantById($tenant->getKey());
        $this->grantTenantMembership($tenant, $actor);

        $body = GovernanceBody::query()->create([
            'tenant_id' => $tenant->getKey(),
            'code' => 'BOARD',
            'body_type' => 'board',
            'name_en' => 'Board of Directors',
            'is_active' => true,
        ]);
        $meeting = GovernanceMeeting::query()->create([
            'tenant_id' => $tenant->getKey(),
            'governance_body_id' => $body->getKey(),
            'meeting_code' => 'BOARD-2026-001',
            'meeting_kind' => 'board',
            'title_en' => 'Board meeting',
            'starts_at' => now(),
            'created_by' => $actor->getKey(),
        ]);

        try {
            app(CalendarDomainResourceAuthorizer::class)->resolveAndAuthorize(
                $actor, $tenant->getKey(), 'governance', 'meeting', (string) $meeting->getKey(),
            );
            $this->fail('A Calendar link must not expose a Governance meeting without governance.meeting.view.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'governance.meeting.view'],
            [
                'name_am' => 'ስብሰባዎችን ማየት',
                'name_en' => 'View Governance Meetings',
                'category' => 'governance',
                'scope' => 'tenant',
                'tenant_id' => $tenant->getKey(),
                'is_active' => true,
                'is_system' => false,
            ],
        );
        $actor->permissions()->syncWithoutDetaching([
            $permission->getKey() => ['assigned_at' => now()],
        ]);
        // The first denial is cached; mirror the canonical grant mutation contract.
        app(AuthorizationService::class)->clearUserCache($actor);

        $resolved = app(CalendarDomainResourceAuthorizer::class)->resolveAndAuthorize(
            $actor, $tenant->getKey(), 'governance', 'meeting', (string) $meeting->getKey(),
        );
        $this->assertSame($meeting->getKey(), $resolved->getKey());

        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $this->expectException(NotFoundHttpException::class);
        app(CalendarDomainResourceAuthorizer::class)->resolveAndAuthorize(
            $actor, $otherTenant->getKey(), 'governance', 'meeting', (string) $meeting->getKey(),
        );
    }

    private function grantTenantMembership(Tenant $tenant, User $actor): void
    {
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $tenant->getKey(),
            'user_id' => $actor->getKey(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
