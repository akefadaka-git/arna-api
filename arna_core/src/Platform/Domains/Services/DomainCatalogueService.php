<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Platform\Domains\Services;
use Illuminate\Database\Eloquent\Builder;
use MaaleArna\Arna\Core\Platform\Domains\Models\BusinessDomain;
use MaaleArna\Arna\Core\Platform\Domains\Models\PlatformCapability;
final class DomainCatalogueService
{
    /** @param array{search?:string,implementation_state?:string} $filters
     *  @return Builder<BusinessDomain> */
    public function domains(array $filters = []): Builder
    {
        return BusinessDomain::query()
            ->when(isset($filters['search']) && $filters['search'] !== '', static function (Builder $q) use ($filters): void {
                $term = '%'.$filters['search'].'%';
                $q->where(static fn (Builder $nested) => $nested->where('domain_code','like',$term)->orWhere('slug','like',$term)->orWhere('name_en','like',$term));
            })
            ->when(isset($filters['implementation_state']) && $filters['implementation_state'] !== '',
                static fn (Builder $q) => $q->where('implementation_state',$filters['implementation_state']))
            ->orderBy('domain_code');
    }
    /** @return Builder<PlatformCapability> */
    public function capabilities(): Builder { return PlatformCapability::query()->orderBy('capability_key'); }
    /** @return array<string,int> */
    public function summary(): array
    {
        $counts=BusinessDomain::query()->selectRaw('implementation_state, COUNT(*) as aggregate')->groupBy('implementation_state')->pluck('aggregate','implementation_state')->map(static fn($v)=>(int)$v)->all();
        return ['total_domains'=>array_sum($counts),'implemented'=>$counts['implemented']??0,'partial'=>$counts['partial']??0,'planned'=>$counts['planned']??0,'platform_capabilities'=>PlatformCapability::query()->count()];
    }
}
