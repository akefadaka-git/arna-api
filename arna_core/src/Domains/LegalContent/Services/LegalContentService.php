<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\LegalContent\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\FileManagement\Services\FileService;

final class LegalContentService
{
    public function __construct(private readonly FileService $files) {}

    public function index(User $actor, int $tenantId): array
    {
        return DB::table('legal_content_documents as d')
            ->join('legal_content_document_heads as h', function ($join): void {
                $join->on('h.document_id', '=', 'd.id')->on('h.tenant_id', '=', 'd.tenant_id');
            })->where('d.tenant_id', $tenantId)
            ->orderByDesc('d.updated_at')
            ->get(['d.id','d.uuid','d.document_key','d.document_class','d.slug','d.primary_locale','h.lifecycle_state','h.last_event_sequence'])
            ->toArray();
    }

    public function createDraft(User $actor, int $tenantId, array $data): object
    {
        $key = trim((string) ($data['document_key'] ?? ''));
        $class = trim((string) ($data['document_class'] ?? ''));
        if ($key === '' || mb_strlen($key) > 80 || $class === '' || mb_strlen($class) > 32) {
            throw ValidationException::withMessages(['document_key' => ['A valid document key and class are required.']]);
        }

        return DB::transaction(function () use ($actor, $tenantId, $data, $key, $class): object {
            $id = DB::table('legal_content_documents')->insertGetId([
                'uuid' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'document_key' => $key,
                'document_class' => $class, 'slug' => $data['slug'] ?? null,
                'primary_locale' => 'am', 'supported_locales' => json_encode(['am','en'], JSON_THROW_ON_ERROR),
                'created_by_user_id' => $actor->getKey(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('legal_content_document_heads')->insert([
                'tenant_id' => $tenantId, 'document_id' => $id, 'lifecycle_state' => 'draft',
                'last_event_sequence' => 0, 'updated_at' => now(),
            ]);
            $this->event($tenantId, $id, null, 'created', null, 'draft', $actor, ['document_key' => $key]);
            return DB::table('legal_content_documents')->where('tenant_id',$tenantId)->where('id',$id)->first();
        }, 3);
    }


    public function updateMetadata(User $actor, int $tenantId, int $documentId, array $data): object
    {
        return DB::transaction(function () use ($actor,$tenantId,$documentId,$data): object {
            $head=DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->lockForUpdate()->first();
            if (!$head) throw new NotFoundHttpException('Legal Content document not found.');
            if (!in_array($head->lifecycle_state,['draft','returned'],true)) throw new ConflictHttpException('Metadata is editable only while the document is draft or returned.');
            $slug=array_key_exists('slug',$data) && $data['slug']!==null ? trim((string)$data['slug']) : null;
            DB::table('legal_content_documents')->where('tenant_id',$tenantId)->where('id',$documentId)->update(['slug'=>$slug,'updated_at'=>now()]);
            $this->event($tenantId,$documentId,$head->draft_version_set_id,'metadata_updated',$head->lifecycle_state,$head->lifecycle_state,$actor,['slug'=>$slug]);
            return DB::table('legal_content_documents')->where('tenant_id',$tenantId)->where('id',$documentId)->first();
        },3);
    }

    public function addVersion(User $actor, int $tenantId, int $documentId, array $data): object
    {
        $canonical = LegalContentCanonicalizer::canonicalize($data['locales'] ?? []);
        $manifestHash = $canonical['manifest_sha256'];

        return DB::transaction(function () use ($actor,$tenantId,$documentId,$canonical,$manifestHash,$data): object {
            $head = DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->lockForUpdate()->first();
            if (!$head) throw new NotFoundHttpException('Legal Content document not found.');
            if (!in_array($head->lifecycle_state, ['draft','returned'], true)) throw new ConflictHttpException('Only draft or returned content can be revised.');
            $previous = $head->draft_version_set_id;
            $revision = (int) DB::table('legal_content_version_sets')->where('tenant_id',$tenantId)->where('legal_content_document_id',$documentId)->max('revision') + 1;
            $versionId = DB::table('legal_content_version_sets')->insertGetId([
                'uuid'=>(string)Str::uuid(),'tenant_id'=>$tenantId,'legal_content_document_id'=>$documentId,
                'revision'=>$revision,'previous_version_set_id'=>$previous,'manifest_sha256'=>$manifestHash,
                'materiality'=>$data['materiality'] ?? 'minor','change_summary'=>trim((string)($data['change_summary'] ?? '')),
                'created_by_user_id'=>$actor->getKey(),'created_at'=>now(),
            ]);
            foreach ($canonical['locales'] as $locale=>$snapshot) {
                $contentHash = $canonical['content_sha256'][$locale];
                DB::table('legal_content_locale_versions')->insert([
                    'uuid'=>(string)Str::uuid(),'tenant_id'=>$tenantId,'version_set_id'=>$versionId,'locale'=>$locale,
                    'title'=>$snapshot['title'],'summary'=>$snapshot['summary'],'body'=>$snapshot['body'],
                    'format_version'=>$snapshot['format_version'],'content_sha256'=>$contentHash,
                    'created_by_user_id'=>$actor->getKey(),'created_at'=>now(),
                ]);
            }
            DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->update([
                'draft_version_set_id'=>$versionId,'lifecycle_state'=>'draft','updated_at'=>now(),
            ]);
            DB::table('legal_content_documents')->where('tenant_id',$tenantId)->where('id',$documentId)->update(['updated_at'=>now()]);
            $this->event($tenantId,$documentId,$versionId,'version_created',$head->lifecycle_state,'draft',$actor,['revision'=>$revision,'manifest_sha256'=>$manifestHash]);
            return DB::table('legal_content_version_sets')->where('tenant_id',$tenantId)->where('id',$versionId)->first();
        }, 3);
    }

    public function submit(User $actor, int $tenantId, int $documentId): object
    {
        return DB::transaction(function () use ($actor,$tenantId,$documentId): object {
            $head=DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->lockForUpdate()->first();
            if (!$head || !$head->draft_version_set_id) throw new NotFoundHttpException('A bilingual draft version was not found.');
            if (!in_array($head->lifecycle_state,['draft','returned'],true)) throw new ConflictHttpException('The current state does not permit submission.');
            $locales=DB::table('legal_content_locale_versions')->where('tenant_id',$tenantId)->where('version_set_id',$head->draft_version_set_id)->pluck('locale')->all();
            sort($locales);
            if ($locales !== ['am','en']) throw ValidationException::withMessages(['locales'=>['Exactly one Amharic and one English snapshot are required.']]);
            DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->update(['lifecycle_state'=>'submitted','updated_at'=>now()]);
            $this->event($tenantId,$documentId,$head->draft_version_set_id,'submitted',$head->lifecycle_state,'submitted',$actor);
            return DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->first();
        },3);
    }

    public function review(User $actor, int $tenantId, int $documentId, array $data): object
    {
        return DB::transaction(function () use ($actor,$tenantId,$documentId,$data): object {
            $head=DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->lockForUpdate()->first();
            if (!$head || $head->lifecycle_state!=='submitted' || !$head->draft_version_set_id) throw new ConflictHttpException('Only submitted content can be reviewed.');
            $version=DB::table('legal_content_version_sets')->where('tenant_id',$tenantId)->where('id',$head->draft_version_set_id)->first();
            if (!$version || (int)$version->created_by_user_id===(int)$actor->getKey()) throw new ConflictHttpException('The author cannot review their own version.');
            $locale=(string)($data['locale']??'');
            $snapshot=DB::table('legal_content_locale_versions')->where('tenant_id',$tenantId)->where('version_set_id',$version->id)->where('locale',$locale)->first();
            if (!$snapshot) throw ValidationException::withMessages(['locale'=>['Review must target an exact am or en snapshot.']]);
            $id=DB::table('legal_content_reviews')->insertGetId([
                'uuid'=>(string)Str::uuid(),'tenant_id'=>$tenantId,'document_id'=>$documentId,'version_set_id'=>$version->id,
                'locale_version_id'=>$snapshot->id,'review_dimension'=>$data['review_dimension'],'disposition'=>$data['disposition'],
                'reviewer_user_id'=>$actor->getKey(),'reviewer_capacity'=>'rbac_reviewer',
                'reasoned_finding'=>trim($data['reasoned_finding']),'issue_severity'=>$data['issue_severity']??null,
                'locale_content_sha256'=>$snapshot->content_sha256,'manifest_sha256'=>$version->manifest_sha256,'reviewed_at'=>now(),
            ]);
            $this->event($tenantId,$documentId,$version->id,'review_recorded','submitted','submitted',$actor,['review_id'=>$id,'locale'=>$locale,'disposition'=>$data['disposition']],trim($data['reasoned_finding']));
            return DB::table('legal_content_reviews')->where('id',$id)->first();
        },3);
    }


    public function linkEvidence(User $actor, int $tenantId, int $documentId, array $data): object
    {
        $file = $this->files->find((int)$data['file_id'], false, $actor);
        if (!$file || (int)$file->tenant_id !== $tenantId || (bool)$file->is_public) {
            throw new ConflictHttpException('Evidence must belong to a private file accessible through File Management.');
        }
        // FileService::find() is the authorization boundary for the file and
        // its folder ACL. The immutable capture is resolved independently so
        // a historical sealed version remains linkable after the live file
        // advances to a newer version.
        $sealed = DB::table('document_file_versions')->where('tenant_id',$tenantId)
            ->where('file_id',$file->id)->where('file_version',(int)$data['file_version'])
            ->where('id',(int)$data['immutable_file_version_id'])->first();
        if (!$sealed || !preg_match('/^[a-f0-9]{64}$/i', (string)$sealed->sha256)) {
            throw new ConflictHttpException('The selected historical file version has no matching immutable evidence capture.');
        }

        return DB::transaction(function () use ($actor,$tenantId,$documentId,$data,$file,$sealed): object {
            $head=DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->lockForUpdate()->first();
            if (!$head) throw new NotFoundHttpException('Legal Content document not found.');
            if (!in_array($head->lifecycle_state,['draft','returned'],true)) throw new ConflictHttpException('Evidence can only be linked to a draft or returned document.');
            $id=DB::table('legal_content_evidence_links')->insertGetId([
                'uuid'=>(string)Str::uuid(),'tenant_id'=>$tenantId,'document_id'=>$documentId,
                'version_set_id'=>$head->draft_version_set_id,'evidence_kind'=>$data['evidence_kind'],
                'description'=>trim($data['description']),'file_id'=>$file->id,'file_version'=>$sealed->file_version,
                'immutable_file_version_id'=>$sealed->id,'sha256'=>$sealed->sha256,
                'created_by_user_id'=>$actor->getKey(),'created_at'=>now(),
            ]);
            $this->event($tenantId,$documentId,$head->draft_version_set_id,'evidence_linked',$head->lifecycle_state,$head->lifecycle_state,$actor,['evidence_link_id'=>$id,'sha256'=>$sealed->sha256]);
            return DB::table('legal_content_evidence_links')->where('id',$id)->first(['id','uuid','tenant_id','document_id','version_set_id','evidence_kind','description','file_id','file_version','immutable_file_version_id','sha256','created_by_user_id','created_at']);
        },3);
    }


    public function returnForRevision(User $actor, int $tenantId, int $documentId, string $reason): object
    {
        return $this->reviewDisposition($actor,$tenantId,$documentId,'returned','returned',$reason);
    }

    public function reject(User $actor, int $tenantId, int $documentId, string $reason): object
    {
        return $this->reviewDisposition($actor,$tenantId,$documentId,'rejected','rejected',$reason);
    }

    private function reviewDisposition(User $actor,int $tenantId,int $documentId,string $state,string $eventType,string $reason): object
    {
        if (trim($reason)==='' || mb_strlen($reason)>10000) {
            throw ValidationException::withMessages(['reason'=>['A substantive reason of 1–10,000 characters is required.']]);
        }
        return DB::transaction(function () use ($actor,$tenantId,$documentId,$state,$eventType,$reason): object {
            $head=DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->lockForUpdate()->first();
            if (!$head || $head->lifecycle_state!=='submitted' || !$head->draft_version_set_id) throw new ConflictHttpException('Only submitted content can be returned or rejected.');
            $version=DB::table('legal_content_version_sets')->where('tenant_id',$tenantId)->where('id',$head->draft_version_set_id)->first();
            if (!$version || (int)$version->created_by_user_id===(int)$actor->getKey()) throw new ConflictHttpException('The author cannot decide the review of their own version.');
            $hasIssueFinding = DB::table('legal_content_reviews')->where('tenant_id',$tenantId)
                ->where('document_id',$documentId)->where('version_set_id',$head->draft_version_set_id)
                ->where('reviewer_user_id',$actor->getKey())->where('disposition','issue')
                ->whereNotNull('reasoned_finding')->exists();
            if (!$hasIssueFinding) {
                throw new ConflictHttpException('A recorded issue finding by this reviewer is required before returning or rejecting the version.');
            }
            DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->update(['lifecycle_state'=>$state,'updated_at'=>now()]);
            $this->event($tenantId,$documentId,$head->draft_version_set_id,$eventType,'submitted',$state,$actor,[],$reason);
            return DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->first();
        },3);
    }

    public function events(int $tenantId, int $documentId): array
    {
        return DB::table('legal_content_events')->where('tenant_id',$tenantId)->where('document_id',$documentId)->orderBy('sequence')->get()->toArray();
    }


    private function event(int $tenantId,int $documentId,?int $versionId,string $type,?string $from,?string $to,?User $actor,array $metadata=[],?string $reason=null): void
    {
        $head=DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->lockForUpdate()->first();
        $sequence=(int)$head->last_event_sequence+1;
        DB::table('legal_content_events')->insert([
            'tenant_id'=>$tenantId,'document_id'=>$documentId,'version_set_id'=>$versionId,'sequence'=>$sequence,
            'event_type'=>$type,'from_state'=>$from,'to_state'=>$to,'actor_user_id'=>$actor?->getKey(),
            'actor_type'=>$actor?'user':'system','reason'=>$reason,'metadata'=>json_encode($metadata,JSON_THROW_ON_ERROR),
            'request_id'=>request()?->attributes->get('request_id'),'occurred_at'=>now(),
        ]);
        DB::table('legal_content_document_heads')->where('tenant_id',$tenantId)->where('document_id',$documentId)->update([
            'last_event_sequence'=>$sequence,'updated_at'=>now(),
        ]);
    }
}
