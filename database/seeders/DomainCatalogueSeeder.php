<?php
declare(strict_types=1);
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Platform\Domains\DomainCatalogue;
use MaaleArna\Arna\Core\Platform\Domains\Models\BusinessDomain;
use MaaleArna\Arna\Core\Platform\Domains\Models\PlatformCapability;
final class DomainCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (DomainCatalogue::domains() as $d) {
                $domain = BusinessDomain::query()->firstOrNew(['domain_code' => $d['domain_code']]);
                $domain->fill([
                    'slug' => $d['slug'],
                    'name_en' => $d['name_en'],
                    'description' => $d['description'],
                    'catalogue_version' => DomainCatalogue::VERSION,
                    'implementation_state' => $d['implementation_state'],
                    'metadata' => [
                        'catalogue' => DomainCatalogue::STANDARD,
                        'catalogue_version' => DomainCatalogue::VERSION,
                        'domain_code' => $d['domain_code'],
                    ],
                ]);

                // Avoid touching updated_at when the catalogue row is already current.
                if ($domain->isDirty()) {
                    $domain->save();
                }
            }

            foreach (DomainCatalogue::platformCapabilities() as $c) {
                $capability = PlatformCapability::query()->firstOrNew(['capability_key' => $c['capability_key']]);
                $capability->fill([
                    'name_en' => $c['name_en'],
                    'description' => $c['description'],
                    'implementation_state' => $c['implementation_state'],
                    'metadata' => [
                        'owner' => 'platform',
                        'catalogue_version' => DomainCatalogue::VERSION,
                    ],
                ]);

                // Repeatable reference seeding must not mutate timestamps on no-op runs.
                if ($capability->isDirty()) {
                    $capability->save();
                }
            }
        });
    }
}
