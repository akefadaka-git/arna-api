<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ApplicationSeeder;
use Database\Seeders\Data\ApplicationRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use Tests\TestCase;

final class TenantFeatureRegistryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('A1 feature registry acceptance requires disposable MySQL.');
        }
    }

    public function test_application_registry_is_seeded_without_losing_identity_or_readiness_metadata(): void
    {
        $applications = app(ApplicationSeeder::class)->seed();

        $this->assertSame(array_keys(ApplicationRegistry::ROWS), array_keys($applications));
        $this->assertSame(count(ApplicationRegistry::ROWS), DB::table('platform_applications')->count());

        foreach (ApplicationRegistry::ROWS as $slug => $definition) {
            $application = $applications[$slug];

            $this->assertSame($slug, $application->slug);
            $this->assertSame($definition['domain'], $application->domain);
            $this->assertSame((bool) $definition['is_active'], $application->is_active);
            $this->assertSame((bool) $definition['is_frontend_ready'], $application->is_frontend_ready);
            $this->assertSame($definition['icon_key'], $application->icon_key);
            $this->assertSame($definition['category'], $application->category);
            $this->assertSame((int) $definition['display_order'], (int) $application->display_order);
        }

        $this->assertSame(
            count($applications),
            count(array_unique(array_keys($applications))),
            'Application slugs must be unique registry keys.',
        );
    }

    public function test_application_entitlement_is_required_and_inactive_applications_deny_access(): void
    {
        $application = PlatformApplication::query()->create([
            'slug' => 'a1-entitlement-' . bin2hex(random_bytes(4)),
            'name_en' => 'A1 Entitlement Test',
            'domain' => 'a1-entitlement-' . bin2hex(random_bytes(4)) . '.example.test',
            'is_active' => true,
            'is_frontend_ready' => false,
            'display_order' => 9000,
        ]);
        $user = User::factory()->create(['is_active' => true]);

        $this->assertFalse(
            app(AuthorizationService::class)->canAccessApplication($application->slug, $user),
            'An active application must not be accessible without its application permission.',
        );

        $permission = Permission::query()->create([
            'name_en' => 'A1 application access',
            'slug' => 'app.' . $application->slug . '.access',
            'scope' => 'application',
            'application_id' => $application->id,
            'is_active' => true,
            'is_system' => false,
        ]);
        $user->permissions()->attach($permission->id, ['assigned_at' => now()]);
        app(AuthorizationService::class)->clearUserCache($user);

        $this->assertTrue(
            app(AuthorizationService::class)->canAccessApplication($application->slug, $user),
            'Application readiness is launcher metadata, not a substitute for authorization entitlement.',
        );

        $application->forceFill(['is_active' => false])->save();

        $this->assertFalse(
            app(AuthorizationService::class)->canAccessApplication($application->slug, $user),
            'An inactive application must deny access even when an entitlement remains assigned.',
        );
    }
}
