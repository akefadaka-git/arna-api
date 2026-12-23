<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\LegalContent\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Domains\LegalContent\Services\LegalContentService;

final class LegalContentController extends Controller
{
    public function __construct(private readonly LegalContentService $service) {}

    public function index(Request $request): JsonResponse
    {
        return $this->ok($this->service->index($request->user(), $this->tenant()));
    }

    public function store(Request $request): JsonResponse
    {
        $data=$request->validate([
            'document_key'=>['required','string','max:80'],
            'document_class'=>['required','string','max:32'],
            'slug'=>['nullable','string','max:160'],
        ]);
        return $this->ok($this->service->createDraft($request->user(),$this->tenant(),$data),201);
    }

    public function show(Request $request, int $document): JsonResponse
    {
        $tenant=$this->tenant();
        $record=DB::table('legal_content_documents')->where('tenant_id',$tenant)->where('id',$document)->first();
        abort_unless($record,404);
        $head=DB::table('legal_content_document_heads')->where('tenant_id',$tenant)->where('document_id',$document)->first();
        $versions=DB::table('legal_content_version_sets')->where('tenant_id',$tenant)->where('legal_content_document_id',$document)->orderByDesc('revision')->get();
        $localeVersions=DB::table('legal_content_locale_versions')->where('tenant_id',$tenant)
            ->whereIn('version_set_id',$versions->pluck('id'))->orderBy('locale')->get();
        $evidence=DB::table('legal_content_evidence_links')->where('tenant_id',$tenant)->where('document_id',$document)->orderBy('id')->get(['id','uuid','evidence_kind','description','file_id','file_version','immutable_file_version_id','sha256','created_at']);
        $reviews=DB::table('legal_content_reviews')->where('tenant_id',$tenant)->where('document_id',$document)->orderBy('reviewed_at')->get();
        return $this->ok(['document'=>$record,'head'=>$head,'versions'=>$versions,'locale_versions'=>$localeVersions,'evidence_links'=>$evidence,'reviews'=>$reviews]);
    }


    public function metadata(Request $request, int $document): JsonResponse
    {
        $data=$request->validate(['slug'=>['present','nullable','string','max:160']]);
        return $this->ok($this->service->updateMetadata($request->user(),$this->tenant(),$document,$data));
    }

    public function version(Request $request, int $document): JsonResponse
    {
        $data=$request->validate([
            'locales'=>['required','array:am,en'],
            'locales.am'=>['required','array'],'locales.am.title'=>['required','string','max:255'],'locales.am.body'=>['required','string'],
            'locales.en'=>['required','array'],'locales.en.title'=>['required','string','max:255'],'locales.en.body'=>['required','string'],
            'locales.am.summary'=>['nullable','string'],'locales.en.summary'=>['nullable','string'],
            'locales.am.format_version'=>['nullable','string','max:32'],'locales.en.format_version'=>['nullable','string','max:32'],
            'materiality'=>['nullable','in:minor,moderate,major'],'change_summary'=>['required','string','max:5000'],
        ]);
        return $this->ok($this->service->addVersion($request->user(),$this->tenant(),$document,$data),201);
    }

    public function submit(Request $request, int $document): JsonResponse
    {
        return $this->ok($this->service->submit($request->user(),$this->tenant(),$document));
    }

    public function review(Request $request, int $document): JsonResponse
    {
        $data=$request->validate([
            'locale'=>['required','in:am,en'],'review_dimension'=>['required','string','max:24'],
            'disposition'=>['required','in:pass,issue,not_applicable'],'reviewer_capacity'=>['required','string','max:64'],
            'reasoned_finding'=>['required','string','max:10000'],'issue_severity'=>['nullable','in:low,medium,high,critical'],
        ]);
        return $this->ok($this->service->review($request->user(),$this->tenant(),$document,$data),201);
    }



    public function returnForRevision(Request $request, int $document): JsonResponse
    {
        $data=$request->validate(['reason'=>['required','string','max:10000']]);
        return $this->ok($this->service->returnForRevision($request->user(),$this->tenant(),$document,$data['reason']));
    }

    public function reject(Request $request, int $document): JsonResponse
    {
        $data=$request->validate(['reason'=>['required','string','max:10000']]);
        return $this->ok($this->service->reject($request->user(),$this->tenant(),$document,$data['reason']));
    }

    public function evidence(Request $request, int $document): JsonResponse
    {
        $data=$request->validate([
            'file_id'=>['required','integer','min:1'],
            'file_version'=>['required','integer','min:1'],
            'immutable_file_version_id'=>['required','integer','min:1'],
            'evidence_kind'=>['required','string','max:32'],
            'description'=>['required','string','max:500'],
        ]);
        return $this->ok($this->service->linkEvidence($request->user(),$this->tenant(),$document,$data),201);
    }

    public function events(Request $request, int $document): JsonResponse
    {
        abort_unless(DB::table('legal_content_documents')->where('tenant_id',$this->tenant())->where('id',$document)->exists(),404);
        return $this->ok($this->service->events($this->tenant(),$document));
    }

    private function tenant(): int
    {
        $tenant=(int) arna_tenant_id();
        abort_unless($tenant>0,403,'A validated tenant context is required.');
        return $tenant;
    }

    private function ok(mixed $data,int $status=200): JsonResponse
    {
        return response()->json(['success'=>true,'data'=>$data],$status);
    }
}
