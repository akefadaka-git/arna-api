<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class ApplicationAccessRouteBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_business_permission_does_not_bypass_finance_application_access(): void
    {
        [$user, $tenant] = $this->tenantUserWithPermission('finance.entity.view');
        $this->activeApplication('finance');

        $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/finance/entities')->assertForbidden()
            ->assertJsonPath('error.code', 'AUTH_APPLICATION_DENIED');
    }

    public function test_shareholder_business_permission_does_not_bypass_portal_application_access(): void
    {
        [$user, $tenant] = $this->tenantUserWithPermission('shareholder.view');
        $this->activeApplication('portal');

        $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/shareholders')->assertForbidden()
            ->assertJsonPath('error.code', 'AUTH_APPLICATION_DENIED');
    }

    public function test_admin_business_permission_does_not_bypass_admin_application_access(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->grantPermission($user, 'public-content.review', 'global');
        $this->activeApplication('admin');

        $this->actingAs($user, 'sanctum')->getJson('/api/admin/public-content')
            ->assertForbidden()->assertJsonPath('error.code', 'AUTH_APPLICATION_DENIED');
    }

    public function test_workspace_dashboard_permission_does_not_bypass_workspace_application_access(): void
    {
        [$user, $tenant] = $this->tenantUserWithPermission('dashboard.executive.view');
        $this->activeApplication('app');

        $this->actingAs($user, 'sanctum')->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->getJson('/api/dashboard/v1/overview')->assertForbidden()
            ->assertJsonPath('error.code', 'AUTH_APPLICATION_DENIED');
    }

    public function test_admin_application_access_does_not_replace_the_business_permission(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->activeApplication('admin');
        $this->grantPermission($user, 'app.admin.access', 'global');
        $this->grantPermission($user, 'public-content.review', 'global');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/public-content')
            ->assertOk();
    }

    private function tenantUserWithPermission(string $slug): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenant->id, ['joined_at' => now()]);
        $this->grantPermission($user, $slug, 'tenant');

        return [$user, $tenant];
    }

    private function activeApplication(string $slug): void
    {
        PlatformApplication::query()->firstOrCreate(
            ['slug' => $slug],
            ['name_am' => $slug, 'name_en' => $slug, 'domain' => $slug.'.example.test', 'is_active' => true],
        );
    }

    private function grantPermission(User $user, string $slug, string $scope): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name_am' => $slug, 'name_en' => $slug, 'scope' => $scope, 'tenant_id' => null, 'is_active' => true],
        );
        $user->permissions()->syncWithoutDetaching([$permission->id]);
    }
}
