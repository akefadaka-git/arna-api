<?php

declare(strict_types=1);

namespace Database\\Seeders;

use Illuminate\\Database\\Seeder;
use Illuminate\\Support\\Facades\\DB;
use MaaleArna\\Arna\\Core\\Platform\\Domains\\DomainCatalogue;
use MaaleArna\\Arna\\Core\\Platform\\Domains\\Models\\BusinessDomain;
use MaaleArna\\Arna\\Core\\Platform\\Domains\\Models\\PlatformCapability;

final class DomainCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (DomainCatalogue::domains() as $domainDefinition) {
                $domain = BusinessDomain::query()->firstOrNew([
                    'domain_code' => $domainDefinition['domain_code'],
                ]);

                $domain->fill([
                    'slug' => $domainDefinition['slug'],
                    'name_en' => $domainDefinition['name_en'],
                    'description' => $domainDefinition['description'],
                    'catalogue_version' => DomainCatalogue::VERSION,
                    'implementation_state' => $domainDefinition['implementation_state'],
                    'metadata' => $this->canonicalJsonObject([
                        'catalogue' => DomainCatalogue::STANDARD,
                        'catalogue_version' => DomainCatalogue::VERSION,
                        'domain_code' => $domainDefinition['domain_code'],
                    ]),
                ]);

                // MySQL normalizes JSON object keys by key length, then lexical order.
                // Match that order before Eloquent's strict JSON-cast dirty comparison.
                if ($domain->isDirty()) {
                    $domain->save();
                }
            }

            foreach (DomainCatalogue::platformCapabilities() as $capabilityDefinition) {
                $capability = PlatformCapability::query()->firstOrNew([
                    'capability_key' => $capabilityDefinition['capability_key'],
                ]);

                $capability->fill([
                    'name_en' => $capabilityDefinition['name_en'],
                    'description' => $capabilityDefinition['description'],
                    'implementation_state' => $capabilityDefinition['implementation_state'],
                    'metadata' => $this->canonicalJsonObject([
                        'owner' => 'platform',
                        'catalogue_version' => DomainCatalogue::VERSION,
                    ]),
                ]);

                if ($capability->isDirty()) {
                    $capability->save();
                }
            }
        });
    }

    /**
     * Match MySQL JSON's deterministic object-key ordering so Eloquent's
     * strict array-cast comparison does not mark unchanged metadata dirty.
     *
     * @param array<string, scalar|null> $value
     * @return array<string, scalar|null>
     */
    private function canonicalJsonObject(array $value): array
    {
        uksort($value, static function (string $left, string $right): int {
            return strlen($left) <=> strlen($right) ?: strcmp($left, $right);
        });

        return $value;
    }
}
