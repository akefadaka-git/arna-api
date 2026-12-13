<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\AI\Services\PermissionAwareRetrievalService;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

final class PeopleWorkforceEvidenceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function authorized_actor_receives_only_tenant_scoped_workforce_aggregate_with_source_lineage(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $actor->tenants()->attach($tenant->id);

        $permission = Permission::factory()->create([
            'slug' => 'people.workforce.view',
            'scope' => 'tenant',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $actor->permissions()->attach($permission->id);

        foreach ([
            [$tenant->id, 'EMP-PRIVATE-1', true, null],
            [$tenant->id, 'EMP-PRIVATE-2', true, null],
            [$tenant->id, 'EMP-INACTIVE', false, null],
            [$tenant->id, 'EMP-DELETED', true, now()],
            [$otherTenant->id, 'EMP-OTHER-TENANT', true, null],
        ] as [$tenantId, $number, $active, $deletedAt]) {
            DB::table('employees')->insert([
                'tenant_id' => $tenantId,
                'employee_number' => $number,
                'user_id' => null,
                'is_active' => $active,
                'created_at' => now(),
                'updated_at' => now(),
                'deleted_at' => $deletedAt,
            ]);
        }

        app(TenantContextService::class)->setTenantById($tenant->id);
        $this->actingAs($actor, 'sanctum');

        $evidence = app(PermissionAwareRetrievalService::class)->retrieve(
            'people.workforce.active.read',
            ['tenant_id' => $tenant->id, 'actor_id' => $actor->id],
            ['domain' => 'people', 'metric' => 'active_workforce']
        );

        self::assertCount(1, $evidence);
        self::assertSame($tenant->id, $evidence[0]['tenant_id']);
        self::assertSame('people://workforce/active', $evidence[0]['source_ref']);
        self::assertStringStartsWith('people.workforce.active:tenant-'.$tenant->id.':', $evidence[0]['evidence_id']);
        self::assertSame(['active' => 2], $evidence[0]['value']);
        self::assertStringContainsString('Active workforce count: 2.', $evidence[0]['content']);
        self::assertStringNotContainsString('EMP-', $evidence[0]['content']);
    }

    #[Test]
    public function retrieval_denies_missing_permission_wrong_actor_and_untrusted_tenant_scope(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $actor->tenants()->attach($tenant->id);
        app(TenantContextService::class)->setTenantById($tenant->id);
        $this->actingAs($actor, 'sanctum');

        $service = app(PermissionAwareRetrievalService::class);

        foreach ([
            [
                'people.workforce.active.read',
                ['tenant_id' => $tenant->id, 'actor_id' => $actor->id],
            ],
            [
                'people.workforce.active.read',
                ['tenant_id' => $tenant->id, 'actor_id' => $actor->id + 1000],
            ],
            [
                'people.workforce.active.read',
                ['tenant_id' => $otherTenant->id, 'actor_id' => $actor->id],
            ],
            [
                'unregistered.tool',
                ['tenant_id' => $tenant->id, 'actor_id' => $actor->id],
            ],
        ] as [$tool, $scope]) {
            try {
                $service->retrieve($tool, $scope, ['domain' => 'people', 'metric' => 'active_workforce']);
                self::fail('Unauthorized or unregistered AI retrieval must throw an access-denied exception.');
            } catch (AccessDeniedHttpException) {
                self::assertTrue(true);
            }
        }
    }
    #[Test]
    public function suspended_tenant_membership_denies_workforce_evidence_even_with_permission(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $actor->tenants()->attach($tenant->id);
        $permission = Permission::factory()->create([
            'slug' => 'people.workforce.view',
            'scope' => 'tenant',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
        ]);
        $actor->permissions()->attach($permission->id);
        DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $actor->id)
            ->update(['status' => TenantMembership::STATUS_SUSPENDED]);

        app(TenantContextService::class)->setTenantById($tenant->id);
        $this->actingAs($actor, 'sanctum');

        $this->expectException(AccessDeniedHttpException::class);
        app(PermissionAwareRetrievalService::class)->retrieve(
            'people.workforce.active.read',
            ['tenant_id' => $tenant->id, 'actor_id' => $actor->id],
            ['domain' => 'people', 'metric' => 'active_workforce']
        );
    }

}
