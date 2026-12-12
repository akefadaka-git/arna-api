<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Audit\Traits\LogsAudit;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Exceptions\FileException;
use MaaleArna\Arna\Core\Domains\FileManagement\Models\File;
use MaaleArna\Arna\Core\Domains\FileManagement\Services\FileService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Handles tenant-scoped file operations and their audit events. */
final class FileController extends Controller
{
    use LogsAudit;

    private FileService $fileService;
    private AuthorizationService $authorizationService;

    public function __construct(FileService $fileService, AuthorizationService $authorizationService)
    {
        $this->fileService = $fileService;
        $this->authorizationService = $authorizationService;
    }

    /** Uploads a file after authorization and validation. */
    public function upload(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file'          => ['required', 'file', 'max:' . (config('arna.files.max_upload_size', 100) * 1024)],
            'name'          => ['sometimes', 'string', 'max:255'],
            'file_name'     => ['sometimes', 'string', 'max:255'],
            'directory'     => ['sometimes', 'string', 'max:255'],
            'is_public'     => ['sometimes', 'boolean'],
            'metadata'      => ['sometimes', 'array'],
            'parent_file_id'=> ['sometimes', 'integer', 'exists:files,id'],
        ]);

        /** @var UploadedFile $uploadedFile */
        $uploadedFile = $request->file('file');

        $user = $request->user();
        if (!$user) {
            throw FileException::authRequired();
        }

        // Authorise: require 'file.upload' permission.
        $this->authorizationService->requirePermission(
            user: $user,
            permissionSlug: 'file.upload',
            tenantId: arna_tenant_id()
        );

        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: $validated['name'] ?? $validated['file_name'] ?? '',
            directory: $validated['directory'] ?? null,
            isPublic: $request->boolean('is_public'),
            metadata: $validated['metadata'] ?? [],
            user: $user,
            tenantId: arna_tenant_id(),
            parentFileId: $validated['parent_file_id'] ?? null
        );

        // Record the upload with sanitized request metadata.
        $this->logAudit(
            action: 'file.uploaded',
            resourceType: 'file',
            resourceId: (string) $file->id,
            newValues: [
                'original_name' => $file->original_name,
                'mime_type'     => $file->mime_type,
                'size'          => $file->size,
                'is_public'     => $file->is_public,
                'version'       => $file->version,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'File uploaded successfully.',
            'data'    => $this->formatFileResponse($file),
        ], 201);
    }

    /** Soft-deletes a file after authorization. */
    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            throw FileException::authRequired();
        }

        $file = $this->fileService->find($id);
        if (!$file) {
            throw FileException::notFound((string) $id);
        }

        // Authorise: require 'file.delete' permission.
        $this->authorizationService->requirePermission(
            user: $user,
            permissionSlug: 'file.delete',
            tenantId: $file->tenant_id
        );

        $this->fileService->delete($file, $user);

        // Record the deleted file's previous metadata.
        $this->logAudit(
            action: 'file.deleted',
            resourceType: 'file',
            resourceId: (string) $file->id,
            oldValues: [
                'original_name' => $file->original_name,
                'mime_type'     => $file->mime_type,
                'size'          => $file->size,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'File deleted successfully.',
        ]);
    }

 
    /**
     * Download a file (streamed response).
     */
    public function download(Request $request, int|string $id): StreamedResponse|JsonResponse|Response
    {
        $user = $request->user();
        $file = $this->fileService->find($id);

        if (!$file) {
            throw FileException::notFound((string) $id);
        }

        if (!$file->is_public) {
            if (!$user) {
                throw FileException::authRequired();
            }
            $this->authorizationService->requirePermission(
                user: $user,
                permissionSlug: 'file.download',
                tenantId: $file->tenant_id
            );
        }

        return $this->fileService->download($file, $user);
    }

    /**
     * Return tenant-scoped storage usage analytics.
     */
    public function storageSummary(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            throw FileException::authRequired();
        }

        $this->authorizationService->requirePermission(
            user: $user,
            permissionSlug: 'file.view',
            tenantId: arna_tenant_id()
        );

        return response()->json([
            'success' => true,
            'data' => $this->fileService->getStorageSummaryForTenant(arna_tenant_id()),
        ]);
    }

    /**
     * Get file metadata.
     */
    public function show(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();
        $file = $this->fileService->find($id);

        if (!$file) {
            throw FileException::notFound((string) $id);
        }

        if (!$file->is_public) {
            if (!$user) {
                throw FileException::authRequired();
            }
            $this->authorizationService->requirePermission(
                user: $user,
                permissionSlug: 'file.view',
                tenantId: $file->tenant_id
            );
        }

        return response()->json([
            'success' => true,
            'data'    => $this->formatFileResponse($file),
        ]);
    }

    /**
     * Update file metadata.
     */
    public function update(Request $request, int|string $id): JsonResponse
    {
        $validated = $request->validate([
            'status'    => ['sometimes', 'string', 'in:draft,published,archived'],
            'is_public' => ['sometimes', 'boolean'],
            'metadata'      => ['sometimes', 'array'],
            'original_name' => ['sometimes', 'string', 'max:255'],
            'display_name_am' => ['sometimes', 'string', 'max:255'],
            'display_name_en' => ['sometimes', 'string', 'max:255'],
            'file'          => ['sometimes', 'file', 'max:' . (config('arna.files.max_upload_size', 100) * 1024)],
        ]);

        $user = $request->user();
        if (!$user) {
            throw FileException::authRequired();
        }

        $file = $this->fileService->find($id);
        if (!$file) {
            throw FileException::notFound((string) $id);
        }

        $this->authorizationService->requirePermission(
            user: $user,
            permissionSlug: 'file.update',
            tenantId: $file->tenant_id
        );

        $newFile = $request->file('file') ?? null;
        $updatedFile = $this->fileService->update($file, $validated, $newFile, $user);

        return response()->json([
            'success' => true,
            'message' => 'File updated successfully.',
            'data'    => $this->formatFileResponse($updatedFile),
        ]);
    }

    /**
     * Create a new immutable content version for an existing file.
     */
    public function createVersion(Request $request, int|string $id): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:' . (config('arna.files.max_upload_size', 100) * 1024)],
        ]);

        $user = $request->user();
        if (!$user) {
            throw FileException::authRequired();
        }

        // Resolve the target inside the active tenant before any file-level
        // authorization. Membership in a second tenant must not let a caller
        // cross the tenant selected for this request by guessing a file ID.
        $activeTenantId = arna_tenant_id();
        $file = File::query()
            ->where('tenant_id', $activeTenantId)
            ->find($id);
        if (!$file) {
            throw FileException::notFound((string) $id);
        }

        // Re-run the canonical FileService view authorization on the
        // tenant-constrained model, then enforce the update capability.
        $authorizedFile = $this->fileService->find($file->id, user: $user);
        if (!$authorizedFile) {
            throw FileException::notFound((string) $id);
        }

        $this->authorizationService->requirePermission(
            user: $user,
            permissionSlug: 'file.update',
            tenantId: $activeTenantId
        );

        $newVersion = $this->fileService->update(
            file: $file,
            data: [],
            newFile: $validated['file'],
            user: $user
        );

        return response()->json([
            'success' => true,
            'message' => 'New file version created successfully.',
            'data' => $this->formatFileResponse($newVersion),
        ], 201);
    }

    /**
     * Force delete a file (permanent).
     */
    public function forceDestroy(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            throw FileException::authRequired();
        }

        $file = $this->fileService->find($id, withTrashed: true);
        if (!$file) {
            throw FileException::notFound((string) $id);
        }

        $this->authorizationService->requirePermission(
            user: $user,
            permissionSlug: 'file.force_delete',
            tenantId: $file->tenant_id
        );

        $this->fileService->forceDelete($file, $user);

        // Optional audit log for permanent deletion.
        $this->logAudit(
            action: 'file.force_deleted',
            resourceType: 'file',
            resourceId: (string) $file->id,
            oldValues: ['original_name' => $file->original_name]
        );

        return response()->json([
            'success' => true,
            'message' => 'File permanently deleted.',
        ]);
    }

    /**
     * Restore a soft-deleted file.
     */
    public function restore(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            throw FileException::authRequired();
        }

        $file = $this->fileService->find($id, withTrashed: true);
        if (!$file) {
            throw FileException::notFound((string) $id);
        }

        $this->authorizationService->requirePermission(
            user: $user,
            permissionSlug: 'file.restore',
            tenantId: $file->tenant_id
        );

        $restoredFile = $this->fileService->restore($file, $user);

        return response()->json([
            'success' => true,
            'message' => 'File restored successfully.',
            'data'    => $this->formatFileResponse($restoredFile),
        ]);
    }

    /**
     * List files for the current tenant.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            throw FileException::authRequired();
        }

        $this->authorizationService->requirePermission(
            user: $user,
            permissionSlug: 'file.list',
            tenantId: arna_tenant_id()
        );

        $filters = $request->validate([
            'status' => ['sometimes', 'string', 'in:draft,published,archived'],
            'is_public' => ['sometimes', 'boolean'],
            'user_id' => ['sometimes', 'integer'],
            'mime_type' => ['sometimes', 'string', 'max:100'],
            'extension' => ['sometimes', 'string', 'max:20'],
            'search' => ['sometimes', 'string', 'max:255'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'order_by' => ['sometimes', 'string', 'in:original_name,size,created_at,updated_at,mime_type,extension'],
            'order_direction' => ['sometimes', 'string', 'in:asc,desc'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $files = $this->fileService->paginateFilesForTenant(
            tenantId: arna_tenant_id(),
            filters: $filters
        );

        return response()->json([
            'success' => true,
            'data' => collect($files->items())->map(fn (File $file) => $this->formatFileResponse($file))->values(),
            'meta' => [
                'current_page' => $files->currentPage(),
                'last_page' => $files->lastPage(),
                'per_page' => $files->perPage(),
                'total' => $files->total(),
                'from' => $files->firstItem(),
                'to' => $files->lastItem(),
            ],
        ]);
    }

    /**
     * List recoverable files in the current tenant's recycle bin.
     */
    public function trash(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            throw FileException::authRequired();
        }

        $this->authorizationService->requirePermission(
            user: $user,
            permissionSlug: 'file.restore',
            tenantId: arna_tenant_id()
        );

        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:255'],
            'extension' => ['sometimes', 'string', 'max:20'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'order_by' => ['sometimes', 'string', 'in:original_name,size,created_at,updated_at,mime_type,extension'],
            'order_direction' => ['sometimes', 'string', 'in:asc,desc'],
        ]);
        $files = $this->fileService->paginateTrashedFilesForTenant(
            tenantId: arna_tenant_id(),
            filters: $filters
        );

        return response()->json([
            'success' => true,
            'data' => collect($files->items())->map(fn (File $file) => $this->formatFileResponse($file))->values(),
            'meta' => [
                'current_page' => $files->currentPage(),
                'last_page' => $files->lastPage(),
                'per_page' => $files->perPage(),
                'total' => $files->total(),
                'from' => $files->firstItem(),
                'to' => $files->lastItem(),
            ],
        ]);
    }

    /**
     * Get version history of a file.
     */
    public function versions(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            throw FileException::authRequired();
        }

        $file = $this->fileService->find($id);
        if (!$file) {
            throw FileException::notFound((string) $id);
        }

        $this->authorizationService->requirePermission(
            user: $user,
            permissionSlug: 'file.view_versions',
            tenantId: $file->tenant_id
        );

        $versions = $this->fileService->getVersionHistory($id);

        return response()->json([
            'success' => true,
            'data'    => $versions->map(fn (File $version) => $this->formatFileResponse($version))->values(),
        ]);
    }

    /**
     * Get the latest version of a file.
     */
    public function latestVersion(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            throw FileException::authRequired();
        }

        $file = $this->fileService->find($id);
        if (!$file) {
            throw FileException::notFound((string) $id);
        }

        $this->authorizationService->requirePermission(
            user: $user,
            permissionSlug: 'file.view_versions',
            tenantId: $file->tenant_id
        );

        $latest = $this->fileService->getLatestVersion($id);

        if (!$latest) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'FILE_LATEST_NOT_FOUND',
                    'message' => 'No versions found for this file.',
                ],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data'    => $this->formatFileResponse($latest),
        ]);
    }

    /** @return array<string, mixed> */
    private function formatFileResponse(File $file): array
    {
        return [
            'id'            => $file->id,
            'original_name' => $file->original_name,
            'display_name_am' => $file->display_name_am,
            'display_name_en' => $file->display_name_en,
            'file_name'     => $file->name,
            'mime_type'     => $file->mime_type,
            'extension'     => $file->extension,
            'size'          => $file->size,
            'version'       => $file->version,
            'parent_file_id'=> $file->parent_file_id,
            'status'        => $file->status,
            'is_public'     => $file->is_public,
            'metadata'      => $file->metadata,
            'user_id'       => $file->user_id,
            'tenant_id'     => $file->tenant_id,
            'created_at'    => $file->created_at?->toIso8601String(),
            'updated_at'    => $file->updated_at?->toIso8601String(),
            'deleted_at'    => $file->deleted_at?->toIso8601String(),
        ];
    }
}