<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Carbon;
use Illuminate\\Support\\Facades\\DB;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\Permission;
use MaaleArna\\Arna\\Core\\Domains\\People\\Models\\Person;
use MaaleArna\\Arna\\Core\\Domains\\People\\Services\\PersonProfileAccessService;
use MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant;
use PHPUnit\\Framework\\Attributes\\Test;
use Tests\\TestCase;

final class PersonProfileAccessTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function profile_fields_are_hidden_without_a_matching_explicit_grant(): void
    {
        [$tenant, $owner, $viewer, $person] = $this->fixture();

        $this->assertSame([], app(PersonProfileAccessService::class)->visibleFields(
            $viewer, $person, (int) $tenant->getKey(), 'directory_lookup',
        ));
    }

    #[Test]
    public function field_grants_match_exact_action_purpose_and_tenant_scope(): void
    {
        [$tenant, $owner, $viewer, $person, $grantor] = $this->fixture(true);
        $access = app(PersonProfileAccessService::class);

        $access->grant((int) $tenant->getKey(), $person, $grantor, (int) $viewer->getKey(),
            'first_name_en', 'view', 'directory_lookup', 'allow', null, null, 'Allow directory name display');

        $this->assertSame(['first_name_en'], $access->visibleFields(
            $viewer, $person, (int) $tenant->getKey(), 'directory_lookup',
        ));
        $this->assertSame([], $access->visibleFields(
            $viewer, $person, (int) $tenant->getKey(), 'employment_administration',
        ));
        $this->assertSame([], $access->visibleFields(
            $viewer, $person, (int) $tenant->getKey(), 'directory_lookup', 'edit',
        ));
        $this->assertSame([], $access->visibleFields(
            $viewer, $person, (int) $tenant->getKey(), 'directory_lookup', 'view', 'department', '77',
        ));
    }

    #[Test]
    public function explicit_deny_overrides_an_allow_for_the_same_field_and_context(): void
    {
        [$tenant, $owner, $viewer, $person, $grantor] = $this->fixture(true);
        $access = app(PersonProfileAccessService::class);

        foreach (['allow', 'deny'] as $effect) {
            $access->grant((int) $tenant->getKey(), $person, $grantor, (int) $viewer->getKey(),
                'first_name_en', 'view', 'directory_lookup', $effect, null, null, 'Record explicit decision');
        }

        $this->assertSame([], $access->visibleFields(
            $viewer, $person, (int) $tenant->getKey(), 'directory_lookup',
        ));
    }

    #[Test]
    public function edit_and_export_are_not_implied_by_view_permission(): void
    {
        [$tenant, $owner, $viewer, $person, $grantor] = $this->fixture(true);
        $access = app(PersonProfileAccessService::class);

        $access->grant((int) $tenant->getKey(), $person, $grantor, (int) $viewer->getKey(),
            'first_name_am', 'view', 'profile_review', 'allow', null, null, 'Allow profile review');

        $this->assertTrue($access->canAccessField(
            $viewer, $person, (int) $tenant->getKey(), 'first_name_am', 'view', 'profile_review',
        ));
        $this->assertFalse($access->canAccessField(
            $viewer, $person, (int) $tenant->getKey(), 'first_name_am', 'edit', 'profile_review',
        ));
        $this->assertFalse($access->canAccessField(
            $viewer, $person, (int) $tenant->getKey(), 'first_name_am', 'export', 'profile_review',
        ));
    }

    #[Test]
    public function expired_and_revoked_grants_do_not_authorize_access(): void
    {
        [$tenant, $owner, $viewer, $person, $grantor] = $this->fixture(true);
        $access = app(PersonProfileAccessService::class);

        $expired = $access->grant((int) $tenant->getKey(), $person, $grantor, (int) $viewer->getKey(),
            'first_name_en', 'view', 'directory_lookup', 'allow',
            Carbon::now()->subDays(3), Carbon::now()->subDay(), 'Temporary directory access');
        $this->assertSame([], $access->visibleFields(
            $viewer, $person, (int) $tenant->getKey(), 'directory_lookup',
        ));

        $active = $access->grant((int) $tenant->getKey(), $person, $grantor, (int) $viewer->getKey(),
            'first_name_en', 'view', 'directory_lookup', 'allow', null, null, 'Current directory access');
        $access->revoke((int) $tenant->getKey(), $person, (int) $active->getKey(), $grantor, 'Access no longer required');

        $this->assertSame([], $access->visibleFields(
            $viewer, $person, (int) $tenant->getKey(), 'directory_lookup',
        ));
        $this->assertDatabaseHas('person_profile_access_grants', [
            'id' => $active->getKey(),
            'revoked_by' => $grantor->getKey(),
            'revocation_reason' => 'Access no longer required',
        ]);
        $this->assertNull($expired->revoked_at);
    }

    #[Test]
    public function profile_owner_can_view_and_edit_own_fields_but_does_not_gain_export_by_ownership(): void
    {
        [$tenant, $owner, $viewer, $person] = $this->fixture();

        $this->assertSame(PersonProfileAccessService::PROFILE_FIELDS,
            app(PersonProfileAccessService::class)->visibleFields(
                $owner, $person, (int) $tenant->getKey(), 'self_service',
            ));
        $this->assertSame([], app(PersonProfileAccessService::class)->visibleFields(
            $owner, $person, (int) $tenant->getKey(), 'self_service', 'export',
        ));
    }

    /** @return array{0: Tenant, 1: User, 2: User, 3: Person, 4?: User} */
    private function fixture(bool $withGrantor = false): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $owner = User::factory()->create(['is_active' => true]);
        $viewer = User::factory()->create(['is_active' => true]);
        $owner->tenants()->attach($tenant->getKey(), ['joined_at' => now(), 'status' => 'active']);
        $viewer->tenants()->attach($tenant->getKey(), ['joined_at' => now(), 'status' => 'active']);

        $person = Person::query()->create(['first_name_am' => 'ሀና', 'first_name_en' => 'Hana']);
        $person->user_id = $owner->getKey();
        $person->save();
        DB::table('person_tenant_accesses')->insert([
            'person_id' => $person->getKey(),
            'tenant_id' => $tenant->getKey(),
            'created_by' => $owner->getKey(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (! $withGrantor) {
            return [$tenant, $owner, $viewer, $person];
        }

        $grantor = User::factory()->create(['is_active' => true]);
        $grantor->tenants()->attach($tenant->getKey(), ['joined_at' => now(), 'status' => 'active']);
        $permission = Permission::query()->create([
            'name_en' => 'Grant Profile Field Access',
            'slug' => 'people.profile.grant',
            'category' => 'user',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);
        $grantor->permissions()->attach($permission->getKey(), ['assigned_at' => now()]);

        return [$tenant, $owner, $viewer, $person, $grantor];
    }
}
