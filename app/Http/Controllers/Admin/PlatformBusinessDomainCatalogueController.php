<?php
declare(strict_types=1);
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Platform\Domains\Services\DomainCatalogueService;
final class PlatformBusinessDomainCatalogueController extends Controller
{
    public function index(Request $request, DomainCatalogueService $catalogue): JsonResponse
    {
        $filters=$request->validate([
            'search'=>['sometimes','string','max:180'],
            'implementation_state'=>['sometimes','in:planned,partial,implemented,suspended'],
            'per_page'=>['sometimes','integer','min:1','max:100'],
        ]);
        return response()->json(['success'=>true,'data'=>[
            'catalogue'=>['standard'=>'ARNA-ESPPM-A1-SPEC-002','version'=>'1.2.0','business_domain_count'=>30,'platform_capabilities_are_separate'=>true],
            'domains'=>$catalogue->domains($filters)->paginate((int)($filters['per_page']??50))->withQueryString(),
            'platform_capabilities'=>$catalogue->capabilities()->get(),
            'summary'=>$catalogue->summary(),
        ]])->header('Cache-Control','private, no-store');
    }
}
