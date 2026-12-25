<?php

declare(strict_types=1);

namespace Database\\Seeders;

use Database\\Seeders\\Data\\PermissionCatalogue;
use Illuminate\\Database\\Seeder;
use InvalidArgumentException;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\Permission;
use MaaleArna\\Arna\\Core\\Authorization\\Models\\PlatformApplication;

/**
 * Seeds platform permissions, including application-scoped access grants.
 * Runs after applications and before roles and role-permission assignments.
 */
final class PermissionSeeder extends Seeder
{
    /**
     * Upsert the platform permission catalogue and return the persisted models.
     *
     * Application references are validated for the entire catalogue before
     * the first permission write, so invalid input cannot leave a partial
     * permission catalogue behind.
     *
     * @param array<string, PlatformApplication> $applications Persisted applications keyed by slug.
     * @return array<string, Permission>
     */
    public function seed(array $applications): array
    {
        $catalogue = PermissionCatalogue::ROWS;
        $applicationIds = [];

        // Preflight every application-scoped row before writing any permission.
        foreach ($catalogue as $definition) {
            $slug = $definition['slug'] ?? null;
            $scope = $definition['scope'] ?? null;

            if ($scope !== 'application') {
                continue;
            }

            if (!is_string($slug)) {
                throw new InvalidArgumentException('Application-scoped permission has no valid slug.');
            }

            $segments = explode('.', $slug);
            if (count($segments) !== 3
                || $segments[0] !== 'app'
                || $segments[2] !== 'access'
                || preg_match('/^[a-z0-9][a-z0-9_-]*$/', $segments[1]) !== 1
            ) {
                throw new InvalidArgumentException(
                    "Malformed application-scoped permission slug [{$slug}]. Expected app.{application}.access."
                );
            }

            $appSlug = $segments[1];
            $application = $applications[$appSlug] ?? null;

            if (!$application instanceof PlatformApplication
                || !is_numeric($application->id)
                || (int) $application->id < 1
            ) {
                throw new InvalidArgumentException(
                    "Application-scoped permission [{$slug}] cannot resolve a persisted application [{$appSlug}]."
                );
            }

            $applicationIds[$slug] = (int) $application->id;
        }

        $result = [];

        foreach ($catalogue as $definition) {
            $slug = $definition['slug'];
            $applicationId = $applicationIds[$slug] ?? null;

            $result[$slug] = Permission::updateOrCreate(
                ['slug' => $slug],
                [
                    'name_am'        => $definition['name_am'],
                    'name_en'        => $definition['name_en'],
                    'description_am' => $definition['name_am'],
                    'description_en' => $definition['name_en'],
                    'category'       => $definition['category'],
                    'scope'          => $definition['scope'],
                    'application_id' => $applicationId,
                    'tenant_id'      => null,
                    'is_active'      => true,
                    'is_system'      => $definition['is_system'],
                ]
            );
        }

        return $result;
    }

    /**
     * Resolve the prerequisite application catalogue before seeding permissions.
     * Direct Laravel seeder invocation must never create unresolved app grants.
     */
    public function run(): void
    {
        $applications = app(ApplicationSeeder::class)->seed();
        $this->seed($applications);
    }
}
