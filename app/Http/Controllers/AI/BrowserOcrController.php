<?php

declare(strict_types=1);

namespace App\\Http\\Controllers\\AI;

use App\\Http\\Controllers\\Controller;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Storage;
use InvalidArgumentException;
use MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService;
use MaaleArna\\Arna\\Core\\Domains\\Documents\\Services\\BrowserOcrHandoffService;
use MaaleArna\\Arna\\Core\\Domains\\Documents\\Services\\PleskDocumentExtractionAdapter;
use MaaleArna\\Arna\\Core\\Domains\\FileManagement\\Models\\File;
use Symfony\\Component\\HttpFoundation\\StreamedResponse;

final class BrowserOcrController extends Controller
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly PleskDocumentExtractionAdapter $extractor,
        private readonly BrowserOcrHandoffService $handoffs,
    ) {}

    public function issue(Request $request, int $file): JsonResponse
    {
        $tenant = $this->tenant($request);
        $sourceFile = $this->sourceFile($request, $file, $tenant);
        $extraction = $this->extractor->extract($sourceFile, (int) $tenant);
        abort_unless(($extraction['status'] ?? null) === 'browser_ocr_required', 422, 'This source does not require browser OCR.');
        $handoff = $this->handoffs->issue($extraction['source'], (int) $request->user()->id);

        return $this->success([
            'handoff_token' => $handoff['token'],
            'expires_at' => $handoff['expires_at'],
            'schema' => $handoff['schema'],
            'source' => $handoff['source'],
            'source_url' => route('api.ai.documents.ocr.source', ['file' => $sourceFile->id]),
            'runtime' => $extraction['browser'],
        ], 201);
    }

    public function source(Request $request, int $file): StreamedResponse
    {
        $tenant = $this->tenant($request);
        $sourceFile = $this->sourceFile($request, $file, $tenant);
        $extraction = $this->extractor->extract($sourceFile, (int) $tenant);
        abort_unless(($extraction['status'] ?? null) === 'browser_ocr_required', 422);
        try {
            $this->handoffs->assertIssued(
                (string) $request->header('X-ARNA-OCR-Handoff', ''),
                (int) $request->user()->id,
                $extraction['source'],
            );
        } catch (InvalidArgumentException $exception) {
            abort(403, $exception->getMessage());
        }

        $stream = Storage::disk($sourceFile->disk)->readStream($sourceFile->path);
        abort_unless(is_resource($stream), 404, 'The private source bytes are unavailable.');
        $mime = (string) $sourceFile->mime_type;
        $size = (int) $sourceFile->size;

        return response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }, 200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) $size,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function submit(Request $request, int $file): JsonResponse
    {
        $validated = $request->validate([
            'handoff_token' => ['required', 'string', 'min:32', 'max:128'],
            'result' => ['required', 'array'],
        ]);
        $tenant = $this->tenant($request);
        // Re-resolve the live tenant-scoped row and re-hash its private bytes
        // immediately before one-time token consumption.
        $sourceFile = $this->sourceFile($request, $file, $tenant);
        $extraction = $this->extractor->extract($sourceFile, (int) $tenant);
        abort_unless(($extraction['status'] ?? null) === 'browser_ocr_required', 422);

        try {
            $result = $this->handoffs->consume(
                $validated['handoff_token'],
                (int) $request->user()->id,
                $extraction['source'],
                $validated['result'],
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'DOCUMENT_OCR_RESULT_REJECTED', 'message' => $exception->getMessage()],
            ], 422)->header('Cache-Control', 'private, no-store, max-age=0');
        }

        return $this->success($result);
    }

    private function sourceFile(Request $request, int $fileId, int|string $tenant): File
    {
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($fileId);
        if ($file->folder_id !== null) {
            $folder = DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $file->folder_id)->first();
            abort_unless($folder !== null && $this->folderGrantAllows($folder, $request), 403, 'Folder access does not grant document viewing.');
        }
        return $file;
    }

    private function folderGrantAllows(object $folder, Request $request): bool
    {
        $cursor = $folder;
        $visited = [];
        while ($cursor !== null) {
            $folderId = (int) $cursor->id;
            if (isset($visited[$folderId])) {
                return false;
            }
            $visited[$folderId] = true;
            if ((bool) $cursor->acl_enabled && ! DB::table('file_folder_permissions')
                ->where('tenant_id', $folder->tenant_id)->where('folder_id', $folderId)
                ->where('user_id', $request->user()->id)->where('permission_slug', 'file.view')->exists()) {
                return false;
            }
            if ($cursor->parent_id === null) {
                return true;
            }
            $cursor = DB::table('file_folders')->where('tenant_id', $folder->tenant_id)
                ->where('id', $cursor->parent_id)->first();
        }
        return false;
    }

    private function tenant(Request $request): int|string
    {
        $user = $request->user();
        abort_unless($user, 401);
        $tenant = arna_tenant_id();
        abort_unless($tenant, 403, 'An active tenant context is required.');
        $this->authorization->requirePermission(user: $user, permissionSlug: 'file.view', tenantId: $tenant);
        return $tenant;
    }

    private function success(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
