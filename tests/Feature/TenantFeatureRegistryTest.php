<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinancePermissionCatalogue;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Database\Seeders\Data\PermissionCatalogue;
use Tests\TestCase;

final class TenantFeatureRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_application_and_feature_registries_are_unique_and_typed(): void
    {
        $applications = config('arna.applications');
        self::assertIsArray($applications);

        $applicationSlugs = array_column($applications, 'slug');
        self::assertNotEmpty($applicationSlugs);
        self::assertCount(count($applicationSlugs), array_unique($applicationSlugs));

        $featureFlags = config('arna.features');
        self::assertSame([
            'audit_enabled',
            'mfa_required',
            'tenant_aware_logging',
            'api_versioning',
        ], array_keys($featureFlags));

        foreach ($featureFlags as $name => $enabled) {
            self::assertIsBool($enabled, "Platform feature flag {$name} must be boolean.");
        }

        $permissionRows = [
            ...PermissionCatalogue::ROWS,
            ...FinancePermissionCatalogue::ROWS,
        ];
        $applicationAccessRows = array_values(array_filter(
            $permissionRows,
            static fn (array $row): bool => ($row['category'] ?? null) === 'app_access',
        ));

        self::assertNotEmpty($applicationAccessRows);
        foreach ($applicationAccessRows as $row) {
            self::assertSame('application', $row['scope'], "Application access {$row['slug']} must be application-scoped.");
        }
    }

    public function test_tenant_feature_settings_do_not_mutate_platform_feature_flags(): void
    {
        $platformFlags = config('arna.features');
        $tenantSettings = [
            'audit_enabled' => !((bool) $platformFlags['audit_enabled']),
            'mfa_required' => !((bool) $platformFlags['mfa_required']),
        ];

        $tenant = Tenant::factory()->create([
            'settings' => ['features' => $tenantSettings],
        ]);

        // MySQL JSON objects do not preserve insertion order; compare key/value content.
        self::assertEqualsCanonicalizing($tenantSettings, $tenant->fresh()->settings['features']);
        $currentPlatformFlags = config('arna.features');
        self::assertCount(count($platformFlags), $currentPlatformFlags);
        foreach ($platformFlags as $flag => $enabled) {
            self::assertSame($enabled, $currentPlatformFlags[$flag] ?? null, "Tenant settings must not mutate platform feature flag {$flag}.");
        }
    }
}
