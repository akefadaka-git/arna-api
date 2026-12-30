<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use Tests\TestCase;

final class ShareholderUserLinkControllerTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->operator = User::factory()->create(['default_tenant_id' => $this->tenant->id]);
        $this->operator->tenants()->attach($this->tenant->id, [
            'status' => TenantMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->grant('shareholder.create');
    }

    public function test_user_link_lookup_returns_only_active_unlinked_members_of_the_current_tenant(): void
    {
        $linked = User::factory()->create();
        $representative = User::factory()->create();
        $available = User::factory()->create();
        $inactive = User::factory()->create(['is_active' => false]);
        $foreign = User::factory()->create();

        foreach ([$linked, $representative, $available, $inactive] as $user) {
            $user->tenants()->attach($this->tenant->id, [
                'status' => TenantMembership::STATUS_ACTIVE,
                'joined_at' => now(),
            ]);
        }

        $otherTenant = Tenant::factory()->create();
        $foreign->tenants()->attach($otherTenant->id, [
            'status' => TenantMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $shareholder = Shareholder::query()->create([
            'tenant_id' => $this->tenant->id,
            'shareholder_type' => 'individual',
            'first_name_am' => 'የተመዘገበ',
            'user_id' => $linked->id,
            'is_active' => true,
        ]);

        $companyShareholder = Shareholder::query()->create([
            'tenant_id' => $this->tenant->id,
            'shareholder_type' => 'company',
            'first_name_am' => 'የተወካይ ድርጅት',
            'representative_user_id' => $representative->id,
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->operator, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->getJson(route('api.shareholders.user-links.index'));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['id' => $available->id])
            ->assertJsonMissing(['id' => $linked->id])
            ->assertJsonMissing(['id' => $inactive->id])
            ->assertJsonMissing(['id' => $foreign->id]);

        // Create permission alone must not reveal existing shareholder links.
        $this->actingAs($this->operator, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->getJson(route('api.shareholders.user-links.index', [
                'for_shareholder' => $shareholder->id,
            ]))
            ->assertForbidden();

        $this->grant('shareholder.update');

        $currentProfile = $this->actingAs($this->operator, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->getJson(route('api.shareholders.user-links.index', [
                'for_shareholder' => $shareholder->id,
            ]));

        $currentProfile->assertOk()
            ->assertJsonFragment(['id' => $linked->id]);

        $currentCompanyProfile = $this->actingAs($this->operator, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->getJson(route('api.shareholders.user-links.index', [
                'for_shareholder' => $companyShareholder->id,
                'search' => 'no-account-will-match',
            ]));

        $currentCompanyProfile->assertOk()
            ->assertJsonFragment(['id' => $representative->id])
            ->assertJsonPath('meta.total', 1);
    }

    public function test_user_link_lookup_requires_shareholder_create_or_update_permission(): void
    {
        $unauthorized = User::factory()->create();
        $unauthorized->tenants()->attach($this->tenant->id, [
            'status' => TenantMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->actingAs($unauthorized, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
            ->getJson(route('api.shareholders.user-links.index'))
            ->assertForbidden();
    }

    private function grant(string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            [
                'name_am' => $slug,
                'name_en' => $slug,
                'description_am' => $slug,
                'description_en' => $slug,
                'category' => 'shareholder',
                'scope' => 'tenant',
                'tenant_id' => $this->tenant->id,
                'is_active' => true,
                'is_system' => false,
            ],
        );

        $this->operator->permissions()->syncWithoutDetaching([
            $permission->id => ['assigned_at' => now()],
        ]);

        DB::table('scoped_permission_assignments')->insertOrIgnore([
            'tenant_id' => $this->tenant->id,
            'subject_type' => 'user',
            'subject_id' => $this->operator->id,
            'permission_id' => $permission->id,
            'scope_type' => 'tenant',
            'status' => 'active',
            'assigned_at' => now(),
            'assigned_by' => $this->operator->id,
            'reason' => 'Shareholder account-link test fixture',
            'valid_from' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(AuthorizationService::class)->clearUserCache($this->operator);
    }
}
