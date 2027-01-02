<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Domains\Documents\Models\DocumentWorkflowAggregate;
use MaaleArna\Arna\Core\Domains\Documents\Services\DocumentWorkflowAggregateService;
use MaaleArna\Arna\Core\Domains\Documents\Contracts\DocumentWorkflowAuthorizer;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class DocumentWorkspaceController extends Controller
{
    public function __construct(
        private readonly TenantContextService $tenantContext,
        private readonly DocumentWorkflowAggregateService $workflows,
        private readonly DocumentWorkflowAuthorizer $authorization,
    ) {}

    public function categories(): JsonResponse
    {
        $rows = DB::table('document_type_catalogue')->where('is_active', true)
            ->orderBy('numeric_code')->get([
                'numeric_code', 'legacy_code', 'category', 'name_am', 'name_en', 'direction',
            ]);

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function issuers(): JsonResponse
    {
        $tenantId = $this->tenantId();
        $entities = DB::table('legal_entities')->where('tenant_id', $tenantId)
            ->where('status', 'active')->orderBy('name_en')
            ->get(['id', 'code', 'name_am', 'name_en']);
        $units = DB::table('organization_units')->where('tenant_id', $tenantId)
            ->where('status', 'active')->whereNull('deleted_at')->orderBy('name_en')
            ->get(['id', 'legal_entity_id', 'code', 'name_am', 'name_en', 'unit_type']);

        return response()->json(['success' => true, 'data' => ['legal_entities' => $entities, 'organization_units' => $units]]);
    }

    public function templates(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $items = DB::table('document_templates')->where('tenant_id', $tenantId)
            ->where(function ($query) use ($request): void {
                if ($request->filled('legal_entity_id')) {
                    $query->whereNull('legal_entity_id')->orWhere('legal_entity_id', $request->integer('legal_entity_id'));
                } else {
                    $query->whereNull('legal_entity_id');
                }
            })->where(function ($query) use ($request): void {
                $query->where('status', 'published')->orWhere('created_by', $request->user()->getKey());
            })
            ->when($request->filled('document_type_number'), fn ($q) => $q->where('document_type_number', $request->string('document_type_number')->toString()))
            ->orderBy('name_am')->paginate($this->perPage($request));

        $items->getCollection()->transform(fn ($template) => $this->templatePayload($template));
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function createTemplate(Request $request): JsonResponse
    {
        $this->authorization->requirePermission($request->user(), $this->tenantId(), 'documents.templates.manage');
        $data = $request->validate([
            'document_type_number' => ['required', 'regex:/^(0[1-9]|1[0-5])$/', 'exists:document_type_catalogue,numeric_code'],
            'template_key' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9][a-z0-9._-]*$/'],
            'name_am' => ['required', 'string', 'max:180'],
            'name_en' => ['required', 'string', 'max:180'],
            'field_schema' => ['required', 'array', 'max:100'],
            'layout' => ['nullable', 'array'],
            'legal_entity_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $json = json_encode([$data['field_schema'], $data['layout'] ?? []], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($json) > 65536) {
            throw ValidationException::withMessages(['field_schema' => 'Template schema and layout must not exceed 64 KiB.']);
        }

        $tenantId = $this->tenantId();
        if (isset($data['legal_entity_id'])) {
            abort_unless(DB::table('legal_entities')->where('tenant_id', $tenantId)->where('id', $data['legal_entity_id'])->where('status', 'active')->exists(), 422);
        }

        $version = (int) DB::table('document_templates')->where('tenant_id', $tenantId)
            ->where('template_key', $data['template_key'])->max('version') + 1;

        $id = DB::table('document_templates')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'legal_entity_id' => $data['legal_entity_id'] ?? null,
            'document_type_number' => $data['document_type_number'],
            'template_key' => $data['template_key'],
            'version' => $version,
            'name_am' => $data['name_am'],
            'name_en' => $data['name_en'],
            'status' => 'draft',
            'field_schema' => json_encode($data['field_schema'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'layout' => json_encode($data['layout'] ?? [], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_by' => $request->user()->getKey(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'data' => $this->templatePayload(DB::table('document_templates')->where('id', $id)->first())], 201);
    }

    public function publishTemplate(Request $request, int $templateId): JsonResponse
    {
        $tenantId = $this->tenantId();
        $this->authorization->requirePermission($request->user(), $tenantId, 'documents.templates.manage');
        $template = DB::table('document_templates')->where('tenant_id', $tenantId)->where('id', $templateId)->first();
        abort_if($template === null, 404);
        abort_unless((int) $template->created_by === (int) $request->user()->getKey(), 403);
        abort_unless($template->status === 'draft', 409);

        DB::table('document_templates')->where('id', $templateId)->where('tenant_id', $tenantId)->update([
            'status' => 'published',
            'published_by' => $request->user()->getKey(),
            'published_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'data' => $this->templatePayload(DB::table('document_templates')->where('id', $templateId)->first())]);
    }

    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId();
        $items = DocumentWorkflowAggregate::query()->where('tenant_id', $tenantId)
            ->where('author_user_id', $request->user()->getKey())
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->orderByDesc('updated_at')->paginate($this->perPage($request));
        $items->getCollection()->transform(function (DocumentWorkflowAggregate $workflow): array {
            $revision = (int) DB::table('document_content_revisions')->where('tenant_id', $this->tenantId())
                ->where('workflow_id', $workflow->getKey())->max('revision');
            return $this->workflowPayload($workflow, $revision);
        });

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'legal_entity_id' => ['required', 'integer', 'min:1'],
            'organization_unit_id' => ['required', 'integer', 'min:1'],
            'document_type_number' => ['required', 'regex:/^(0[1-9]|1[0-5])$/'],
            'title' => ['required', 'string', 'max:255'],
            'template_id' => ['nullable', 'integer', 'min:1'],
            'content' => ['required', 'array', 'max:200'],
        ]);
        $content = $this->normalizeContent($data['content']);
        $template = null;
        if (! empty($data['template_id'])) {
            $template = DB::table('document_templates')->where('tenant_id', $this->tenantId())
                ->where('id', $data['template_id'])->where('status', 'published')
                ->where('document_type_number', $data['document_type_number'])
                ->where(function ($query) use ($data): void {
                    $query->whereNull('legal_entity_id')->orWhere('legal_entity_id', $data['legal_entity_id']);
                })->first();
            abort_if($template === null, 422, 'A published tenant template for this document type is required.');
        }

        $workflow = DB::transaction(function () use ($request, $data, $content, $template): DocumentWorkflowAggregate {
            $workflow = $this->workflows->createDraft(
                $request->user(),
                $this->tenantId(),
                (int) $data['legal_entity_id'],
                (int) $data['organization_unit_id'],
                $data['document_type_number'],
                $data['title'],
            );
            $serialized = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            DB::table('document_content_revisions')->insert([
            'tenant_id' => $this->tenantId(),
            'workflow_id' => $workflow->getKey(),
            'revision' => 1,
            'template_id' => $template?->id,
            'template_version' => $template?->version,
            'content' => $serialized,
            'content_sha256' => hash('sha256', $serialized),
            'created_by' => $request->user()->getKey(),
            'created_at' => now(),
            ]);
            return $workflow;
        });

        return response()->json(['success' => true, 'data' => $this->workflowPayload($workflow->fresh(), 1)], 201);
    }

    public function show(Request $request, int $workflowId): JsonResponse
    {
        $workflow = $this->ownedWorkflow($request, $workflowId);
        $latest = DB::table('document_content_revisions')->where('tenant_id', $this->tenantId())
            ->where('workflow_id', $workflowId)->orderByDesc('revision')->first();

        return response()->json(['success' => true, 'data' => $this->workflowPayload($workflow, (int) ($latest->revision ?? 0))]);
    }

    public function updateContent(Request $request, int $workflowId): JsonResponse
    {
        $workflow = $this->ownedWorkflow($request, $workflowId);
        abort_unless($workflow->status === 'draft', 409);
        $data = $request->validate([
            'expected_content_revision' => ['required', 'integer', 'min:1'],
            'content' => ['required', 'array', 'max:200'],
            'title' => ['sometimes', 'string', 'max:255'],
        ]);
        $content = $this->normalizeContent($data['content']);

        $revision = DB::transaction(function () use ($request, $workflowId, $data, $content): int {
            $locked = DocumentWorkflowAggregate::query()->where('tenant_id', $this->tenantId())
                ->whereKey($workflowId)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'draft' && (int) $locked->author_user_id === (int) $request->user()->getKey(), 409);
            $latest = (int) DB::table('document_content_revisions')->where('tenant_id', $this->tenantId())
                ->where('workflow_id', $workflowId)->max('revision');
            if ($latest !== (int) $data['expected_content_revision']) {
                throw new ConflictHttpException('The document content changed. Reload the latest revision before saving.');
            }
            if (isset($data['title'])) {
                $locked->title = $data['title'];
                $locked->save();
            }
            $previous = DB::table('document_content_revisions')->where('tenant_id', $this->tenantId())
                ->where('workflow_id', $workflowId)->where('revision', $latest)->first();
            $next = $latest + 1;
            $serialized = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            DB::table('document_content_revisions')->insert([
                'tenant_id' => $this->tenantId(),
                'workflow_id' => $workflowId,
                'revision' => $next,
                'template_id' => $previous?->template_id,
                'template_version' => $previous?->template_version,
                'content' => $serialized,
                'content_sha256' => hash('sha256', $serialized),
                'created_by' => $request->user()->getKey(),
                'created_at' => now(),
            ]);
            return $next;
        });

        return response()->json(['success' => true, 'data' => $this->workflowPayload($workflow->fresh(), $revision)]);
    }

    public function preview(Request $request, int $workflowId): JsonResponse
    {
        $workflow = $this->ownedWorkflow($request, $workflowId);
        $submission = $workflow->status === 'draft' ? null : DB::table('document_content_submissions')
            ->where('tenant_id', $this->tenantId())->where('workflow_id', $workflowId)
            ->orderByDesc('submitted_at')->first();
        $revision = $submission
            ? DB::table('document_content_revisions')->where('tenant_id', $this->tenantId())->where('id', $submission->content_revision_id)->first()
            : DB::table('document_content_revisions')->where('tenant_id', $this->tenantId())->where('workflow_id', $workflowId)->orderByDesc('revision')->first();

        abort_if($revision === null, 404);
        return response()->json(['success' => true, 'data' => [
            'workflow_id' => $workflowId,
            'workflow_status' => $workflow->status,
            'content_revision' => (int) $revision->revision,
            'content_sha256' => $revision->content_sha256,
            'content' => json_decode($revision->content, true, 512, JSON_THROW_ON_ERROR),
            'immutable' => $submission !== null,
            'preview_stage' => $submission ? 'submitted' : 'draft',
            'submitted_file_id' => $submission?->file_id,
            'submitted_file_version' => $submission?->file_version,
        ]]);
    }

    public function submit(Request $request, int $workflowId): JsonResponse
    {
        $workflow = $this->ownedWorkflow($request, $workflowId);
        $data = $request->validate([
            'expected_workflow_revision' => ['required', 'integer', 'min:0'],
            'expected_content_revision' => ['required', 'integer', 'min:1'],
            'file_id' => ['required', 'integer', 'min:1'],
            'file_version' => ['required', 'integer', 'min:1'],
        ]);
        $tenantId = $this->tenantId();
        $revision = DB::table('document_content_revisions')->where('tenant_id', $tenantId)
            ->where('workflow_id', $workflowId)->where('revision', $data['expected_content_revision'])->first();
        abort_if($revision === null, 409, 'The selected content revision is no longer available.');
        $file = DB::table('files')->where('tenant_id', $tenantId)->where('id', $data['file_id'])
            ->where('version', $data['file_version'])->where('user_id', $request->user()->getKey())
            ->where('status', 'published')->whereNull('deleted_at')->where('is_public', false)->first();
        abort_if($file === null, 422, 'Submission requires a private, current tenant File Management version.');

        DB::transaction(function () use ($request, $workflowId, $data, $revision, $file, $tenantId): void {
            $fresh = DocumentWorkflowAggregate::query()->where('tenant_id', $tenantId)->whereKey($workflowId)->lockForUpdate()->firstOrFail();
            abort_unless($fresh->status === 'draft' && (int) $fresh->author_user_id === (int) $request->user()->getKey(), 409);
            $latest = (int) DB::table('document_content_revisions')->where('tenant_id', $tenantId)->where('workflow_id', $workflowId)->max('revision');
            if ($latest !== (int) $data['expected_content_revision']) {
                throw new ConflictHttpException('Save or reload the latest content revision before submitting.');
            }

            $updated = $this->workflows->transition(
                $request->user(),
                $tenantId,
                $workflowId,
                'submit',
                (int) $data['expected_workflow_revision'],
                null,
                ['submitted_file_id' => (int) $file->id, 'submitted_file_version' => (int) $file->version],
            );

            $submissionSequence = (int) DB::table('document_content_submissions')->where('tenant_id', $tenantId)
                ->where('workflow_id', $workflowId)->max('submission_sequence') + 1;
            DB::table('document_content_submissions')->insert([
                'tenant_id' => $tenantId,
                'workflow_id' => $workflowId,
                'content_revision_id' => $revision->id,
                'submission_sequence' => $submissionSequence,
                'file_id' => $file->id,
                'file_version' => $file->version,
                'file_sha256' => $updated->submitted_file_sha256,
                'content_sha256' => $revision->content_sha256,
                'submitted_by' => $request->user()->getKey(),
                'submitted_at' => now(),
            ]);
        });

        return response()->json(['success' => true, 'data' => $this->workflowPayload($workflow->fresh(), (int) $data['expected_content_revision'])]);
    }

    private function ownedWorkflow(Request $request, int $workflowId): DocumentWorkflowAggregate
    {
        $workflow = DocumentWorkflowAggregate::query()->where('tenant_id', $this->tenantId())
            ->whereKey($workflowId)->firstOrFail();
        abort_unless((int) $workflow->author_user_id === (int) $request->user()->getKey(), 404);
        return $workflow;
    }

    private function workflowPayload(DocumentWorkflowAggregate $workflow, int $contentRevision): array
    {
        return [
            'id' => (int) $workflow->id,
            'uuid' => $workflow->uuid,
            'title' => $workflow->title,
            'author_name' => $workflow->author?->name,
            'document_type_number' => $workflow->document_type_number,
            'status' => $workflow->status,
            'workflow_revision' => (int) $workflow->revision,
            'content_revision' => $contentRevision,
            'updated_at' => $workflow->updated_at,
            'submitted_file_id' => $workflow->submitted_file_id,
            'submitted_file_version' => $workflow->submitted_file_version,
        ];
    }

    private function normalizeContent(array $blocks): array
    {
        $normalized = [];
        foreach ($blocks as $index => $block) {
            if (! is_array($block) || ! isset($block['type']) || ! in_array($block['type'], ['paragraph', 'heading', 'list', 'table', 'page_break'], true)) {
                throw ValidationException::withMessages(["content.$index" => 'Unsupported structured document block.']);
            }
            $type = $block['type'];
            if ($type === 'paragraph' || $type === 'heading') {
                if (! isset($block['text']) || ! is_string($block['text']) || mb_strlen($block['text']) > 12000) {
                    throw ValidationException::withMessages(["content.$index.text" => 'Text content is required and must be at most 12,000 characters.']);
                }
                $normalized[] = $type === 'heading'
                    ? ['type' => 'heading', 'level' => min(max((int) ($block['level'] ?? 2), 1), 3), 'text' => $block['text']]
                    : ['type' => 'paragraph', 'text' => $block['text']];
            } elseif ($type === 'list') {
                $items = $block['items'] ?? null;
                if (! is_array($items) || count($items) > 100 || count(array_filter($items, 'is_string')) !== count($items)) {
                    throw ValidationException::withMessages(["content.$index.items" => 'A list must contain up to 100 text items.']);
                }
                $normalized[] = ['type' => 'list', 'items' => array_map(static fn ($item) => mb_substr($item, 0, 2000), $items)];
            } elseif ($type === 'table') {
                $rows = $block['rows'] ?? null;
                if (! is_array($rows) || count($rows) > 50) {
                    throw ValidationException::withMessages(["content.$index.rows" => 'A table must contain up to 50 rows.']);
                }
                $safeRows = [];
                foreach ($rows as $row) {
                    if (! is_array($row) || count($row) > 12 || count(array_filter($row, 'is_string')) !== count($row)) {
                        throw ValidationException::withMessages(["content.$index.rows" => 'Table rows must contain up to 12 text cells.']);
                    }
                    $safeRows[] = array_map(static fn ($cell) => mb_substr($cell, 0, 2000), array_values($row));
                }
                $normalized[] = ['type' => 'table', 'rows' => $safeRows];
            } else {
                $normalized[] = ['type' => 'page_break'];
            }
        }
        $serialized = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($serialized) > 262144) {
            throw ValidationException::withMessages(['content' => 'Document content must not exceed 256 KiB.']);
        }
        return $normalized;
    }

    private function templatePayload(object $template): array
    {
        return [
            'id' => (int) $template->id,
            'uuid' => $template->uuid,
            'legal_entity_id' => $template->legal_entity_id === null ? null : (int) $template->legal_entity_id,
            'document_type_number' => $template->document_type_number,
            'template_key' => $template->template_key,
            'version' => (int) $template->version,
            'name_am' => $template->name_am,
            'name_en' => $template->name_en,
            'status' => $template->status,
            'field_schema' => json_decode((string) $template->field_schema, true, 512, JSON_THROW_ON_ERROR),
            'layout' => json_decode((string) ($template->layout ?? '{}'), true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    private function tenantId(): int
    {
        $tenantId = $this->tenantContext->getTenantId();
        abort_if($tenantId === null, 403, 'A resolved tenant context is required.');
        return (int) $tenantId;
    }

    private function perPage(Request $request): int
    {
        return min(max($request->integer('per_page', 25), 1), 100);
    }
}
