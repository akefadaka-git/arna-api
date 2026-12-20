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
                BusinessDomain::query()->updateOrCreate(['domain_code'=>$d['domain_code']],[
                    'slug'=>$d['slug'],'name_en'=>$d['name_en'],'description'=>$d['description'],
                    'catalogue_version'=>DomainCatalogue::VERSION,'implementation_state'=>$d['implementation_state'],
                    'metadata'=>['catalogue'=>DomainCatalogue::STANDARD,'catalogue_version'=>DomainCatalogue::VERSION,'domain_code'=>$d['domain_code']],
                ]);
            }
            foreach (DomainCatalogue::platformCapabilities() as $c) {
                PlatformCapability::query()->updateOrCreate(['capability_key'=>$c['capability_key']],[
                    'name_en'=>$c['name_en'],'description'=>$c['description'],'implementation_state'=>$c['implementation_state'],
                    'metadata'=>['owner'=>'platform','catalogue_version'=>DomainCatalogue::VERSION],
                ]);
            }
        });
    }
}
