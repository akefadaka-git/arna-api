<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\FileManagement\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Audit\Services\AuditService;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Exceptions\FileException;
use MaaleArna\Arna\Core\Domains\FileManagement\Models\File;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * FileService
 *
 * Central service for managing files with complete tenant isolation and
 * permission enforcement. Every sensitive operation verifies both tenant
 * membership and the corresponding user permission.
 *
 * This service is designed to be production‑ready, with robust error handling,
 * resource cleanup, and audit logging. All errors are thrown as `FileException`
 * with appropriate HTTP status codes and contextual data.
 *
 * =============================================================================
 * File actions require central authorization and tenant-scoped access.
 * @package MaaleArna\Arna\Core\Files\Services
 * @version 1.0.1
 */
final class FileService
{
    private string $disk;
    private ?AuditService $auditService = null;
    private AuthorizationService $authorizationService;

    /**
     * Create a new FileService instance.
     *
     * Constructor parameters are ordered so that existing positional
     * callers — `new FileService($auditService)` — remain source-
     * compatible. `$authorizationService` is appended as the second
     * parameter, and resolved from the container when omitted.
     *
     * @param AuditService|null         $auditService
     * @param AuthorizationService|null $authorizationService
     */
    public function __construct(
        ?AuditService $auditService = null,
        ?AuthorizationService $authorizationService = null
    ) {
        $this->disk = config('arna.files.disk', 'local');
        $this->auditService = $auditService;
        // Authorization cannot be skipped. Resolve from the container
        // when not injected, so the check always runs against the
        // platform's real AuthorizationService.
        $this->authorizationService = $authorizationService ?? app(AuthorizationService::class);
    }

    /**
     * Upload a new file.
     *
     * Validates tenant membership, the user's upload permission, file size/extension,
     * stores the file on the configured disk, and creates a database record.
     * On failure, any stored file is removed to prevent orphan files.
     *
     * @param UploadedFile        $uploadedFile   The uploaded file instance.
     * @param string              $fileName       Optional base name for stored file (without extension).
     * @param string|null         $directory      Optional subdirectory (sanitized for path traversal).
     * @param bool                $isPublic       Whether the file is publicly accessible.
     * @param array               $metadata       Additional metadata as associative array.
     * @param User|null           $user           The uploading user (defaults to current user).
     * @param int|string|null     $tenantId       Tenant ID (defaults to current tenant context).
     * @param int|string|null     $parentFileId   Parent file ID for versioning.
     *
     * @return File
     * @throws FileException
     */
    public function upload(
        UploadedFile $uploadedFile,
        string $fileName = '',
        ?string $directory = null,
        bool $isPublic = false,
        array $metadata = [],
        ?User $user = null,
        int|string|null $tenantId = null,
        int|string|null $parentFileId = null,
        bool $authorizeUploadPermission = true,
        int|string|null $folderId = null
    ): File {
        $user = $user ?? arna_user();
        $tenantId = $tenantId ?? arna_tenant_id();

        // 1. Tenant membership validation
        if ($tenantId !== null && $user) {
            $isMember = $user->tenants()->where('tenant_id', $tenantId)->exists();
            if (!$isMember) {
                throw FileException::accessDenied('User does not belong to this tenant.');
            }
        }

        // 2. Permission check. Version updates already require file.update;
        // initial uploads require the separate file.upload capability.
        if ($authorizeUploadPermission) {
            $this->authorizeAction('file.upload', null, $user, $tenantId);
        }

        // 3. Validate the uploaded file
        $this->validateFile($uploadedFile);

        // 4. Prepare file information
        $originalName = $uploadedFile->getClientOriginalName();
        $extension = $uploadedFile->getClientOriginalExtension();
        $storedName = $this->generateStoredName(
            $fileName ?: pathinfo($originalName, PATHINFO_FILENAME),
            $extension
        );

        $path = $this->buildPath($directory, $tenantId, $storedName);

        // 5. Store the file using a stream to avoid memory exhaustion
        try {
            $stream = fopen($uploadedFile->getRealPath(), 'rb');
            $success = Storage::disk($this->disk)->put($path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (!$success) {
                throw FileException::storageFailed($path);
            }
        } catch (FileException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw FileException::uploadFailed($e->getMessage());
        }

        // 6. Determine version (if this is a new version of an existing file)
        $version = 1;
        if ($parentFileId !== null) {
            $parentFile = File::query()->where('tenant_id', $tenantId)->find($parentFileId);
            if (!$parentFile) {
                Storage::disk($this->disk)->delete($path);
                throw FileException::notFound((string) $parentFileId);
            }
            $folderId = $folderId ?? $parentFile->folder_id;
            $version = $parentFile->version + 1;
        }

        if ($folderId !== null && !DB::table('file_folders')
            ->where('tenant_id', $tenantId)->where('id', $folderId)->exists()) {
            Storage::disk($this->disk)->delete($path);
            throw FileException::accessDenied('Folder does not belong to the same tenant.');
        }

        // 7. Create the file record
        try {
            $file = File::create([
                'user_id'        => $user?->id,
                'tenant_id'      => $tenantId,
                'folder_id'      => $folderId,
                'original_name'  => $originalName,
                'name'           => $storedName,
                'mime_type'      => $uploadedFile->getMimeType(),
                'extension'      => $extension,
                'size'           => $uploadedFile->getSize(),
                'path'           => $path,
                'disk'           => $this->disk,
                'version'        => $version,
                'parent_file_id' => $parentFileId,
                'status'         => 'published',
                'is_public'      => $isPublic,
                'metadata'       => $metadata,
            ]);
        } catch (\Throwable $e) {
            // Remove the stored file if database insert fails
            Storage::disk($this->disk)->delete($path);
            throw new FileException(
                'Failed to create file record: ' . $e->getMessage(),
                FileException::ERROR_FILE_UPLOAD_FAILED,
                500,
                0,
                $e
            );
        }

        // 8. Audit & log (audit failure should not break upload)
        try {
            $this->audit('file.uploaded', $file, [
                'user_id'       => $user?->id,
                'tenant_id'     => $tenantId,
                'file_id'       => $file->id,
                'original_name' => $originalName,
                'size'          => $file->size,
                'is_public'     => $isPublic,
            ]);
        } catch (\Throwable $e) {
            Log::error('Audit failed during file upload: ' . $e->getMessage());
        }

        Log::info('File uploaded', [
            'file_id'       => $file->id,
            'user_id'       => $user?->id,
            'tenant_id'     => $tenantId,
            'original_name' => $originalName,
        ]);

        return $file;
    }

    /**
     * Download a file.
     *
     * Public files are accessible without authentication.
     * Private files require both tenant membership and the 'file.download' permission.
     *
     * For local disks, this method uses `file_get_contents` to avoid stream callbacks
     * that can cause segmentation faults in certain PHP environments. For cloud disks,
     * it falls back to `Storage::get()`. The content is returned as a standard
     * `Illuminate\Http\Response` (not a streaming response) to ensure maximum compatibility.
     *
     * @param File|int|string $file The file instance or ID.
     * @param User|null       $user The user attempting to download.
     *
     * @return Response
     * @throws FileException
     */
    public function download($file, ?User $user = null): Response
    {
        $file = $this->resolveFile($file);
        $user = $user ?? arna_user();

        // Public files are freely downloadable
        if (!$file->is_public) {
            $this->authorizeAction('file.download', $file, $user);
        }

        // Determine the storage disk and read the file content.
        $disk = Storage::disk($file->disk);
        $fullPath = null;

        if (in_array($file->disk, ['local', 'public'], true)) {
            // Use direct filesystem access for local disks to avoid stream callbacks.
            $fullPath = $disk->path($file->path);
            if (!file_exists($fullPath)) {
                throw FileException::notFound($file->path);
            }
            $content = @file_get_contents($fullPath);
            if ($content === false) {
                throw new FileException(
                    'Unable to read file content.',
                    FileException::ERROR_FILE_NOT_FOUND,
                    500
                );
            }
        } else {
            // Fallback to Storage facade for non‑local disks.
            if (!$disk->exists($file->path)) {
                throw FileException::notFound($file->path);
            }
            $content = $disk->get($file->path);
            if ($content === false) {
                throw new FileException(
                    'Unable to read file content.',
                    FileException::ERROR_FILE_NOT_FOUND,
                    500
                );
            }
        }

        // Audit (non‑fatal)
        try {
            $this->audit('file.downloaded', $file, [
                'user_id' => $user?->id,
                'file_id' => $file->id,
                'ip'      => request()->ip(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Audit failed during file download: ' . $e->getMessage());
        }

        $safeFilename = basename(str_replace('\\', '/', $file->original_name));
        $fallbackFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', Str::ascii($safeFilename)) ?: 'download';
        $headers = [
            'Content-Type' => $file->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $safeFilename,
                $fallbackFilename
            ),
            'Content-Length' => $file->size,
            'X-Content-Type-Options' => 'nosniff',
        ];

        return new Response($content, 200, $headers);
    }

    /**
     * Update file metadata or create a new version (if a new file is provided).
     *
     * @param File|int|string $file   The file instance or ID.
     * @param array           $data   Associative array of fields to update
     *                                (allowed: status, is_public, metadata).
     * @param UploadedFile|null $newFile If provided, creates a new version.
     * @param User|null       $user   The user performing the update.
     *
     * @return File
     * @throws FileException
     */
    public function update($file, array $data = [], ?UploadedFile $newFile = null, ?User $user = null): File
    {
        $file = $this->resolveFile($file);
        $user = $user ?? arna_user();

        // Permission check for update
        $this->authorizeAction('file.update', $file, $user);

        if ($newFile !== null) {
            // Creating a new version
            $newVersion = $this->upload(
                uploadedFile: $newFile,
                fileName: pathinfo($file->original_name, PATHINFO_FILENAME),
                directory: $this->directoryForVersion($file),
                isPublic: $data['is_public'] ?? $file->is_public,
                metadata: $data['metadata'] ?? $file->metadata,
                user: $user,
                tenantId: $file->tenant_id,
                parentFileId: $file->id,
                authorizeUploadPermission: false,
                folderId: $file->folder_id
            );

            // Archive the old version
            $file->status = 'archived';
            $file->save();

            try {
                $this->audit('file.version_created', $newVersion, [
                    'user_id'        => $user?->id,
                    'parent_file_id' => $file->id,
                    'new_version'    => $newVersion->id,
                ]);
            } catch (\Throwable $e) {
                Log::error('Audit failed during version creation: ' . $e->getMessage());
            }

            return $newVersion;
        }

        // Metadata-only update
        $fillable = ['original_name', 'display_name_am', 'display_name_en', 'status', 'is_public', 'metadata'];
        $changes = [];
        foreach ($fillable as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = $data[$field];
                $file->$field = $data[$field];
            }
        }

        $file->save();

        try {
            $this->audit('file.updated', $file, [
                'user_id' => $user?->id,
                'changes' => $changes,
            ]);
        } catch (\Throwable $e) {
            Log::error('Audit failed during file update: ' . $e->getMessage());
        }

        return $file;
    }

    /**
     * Soft delete a file.
     *
     * @param File|int|string $file The file instance or ID.
     * @param User|null       $user The user performing the deletion.
     *
     * @return bool
     * @throws FileException
     */
    public function delete($file, ?User $user = null): bool
    {
        $file = $this->resolveFile($file);
        $user = $user ?? arna_user();

        $this->authorizeAction('file.delete', $file, $user);

        $file->delete();

        try {
            $this->audit('file.deleted', $file, [
                'user_id' => $user?->id,
                'file_id' => $file->id,
            ]);
        } catch (\Throwable $e) {
            Log::error('Audit failed during file deletion: ' . $e->getMessage());
        }

        Log::info('File soft deleted', [
            'file_id' => $file->id,
            'user_id' => $user?->id,
        ]);

        return true;
    }

    /**
     * Permanently delete a file.
     *
     * @param File|int|string $file The file instance or ID.
     * @param User|null       $user The user performing the deletion.
     *
     * @return bool
     * @throws FileException
     */
    public function forceDelete($file, ?User $user = null): bool
    {
        $file = $this->resolveFile($file);
        $user = $user ?? arna_user();

        $this->authorizeAction('file.force_delete', $file, $user);

        if (Storage::disk($file->disk)->exists($file->path)) {
            Storage::disk($file->disk)->delete($file->path);
        }

        $file->forceDelete();

        try {
            $this->audit('file.force_deleted', $file, [
                'user_id' => $user?->id,
                'file_id' => $file->id,
            ]);
        } catch (\Throwable $e) {
            Log::error('Audit failed during force delete: ' . $e->getMessage());
        }

        Log::info('File permanently deleted', [
            'file_id' => $file->id,
            'user_id' => $user?->id,
        ]);

        return true;
    }

    /**
     * Restore a soft-deleted file.
     *
     * @param File|int|string $file The file instance or ID.
     * @param User|null       $user The user performing the restore.
     *
     * @return File
     * @throws FileException
     */
    public function restore($file, ?User $user = null): File
    {
        $file = $this->resolveFile($file, true);
        $user = $user ?? arna_user();

        $this->authorizeAction('file.restore', $file, $user);

        if (!$file->trashed()) {
            throw FileException::notDeleted();
        }

        $file->restore();

        try {
            $this->audit('file.restored', $file, [
                'user_id' => $user?->id,
                'file_id' => $file->id,
            ]);
        } catch (\Throwable $e) {
            Log::error('Audit failed during file restore: ' . $e->getMessage());
        }

        Log::info('File restored', [
            'file_id' => $file->id,
            'user_id' => $user?->id,
        ]);

        return $file;
    }

    /**
     * Find a file by ID, enforcing tenant view permission.
     *
     * @param int|string $id         The file ID.
     * @param bool       $withTrashed Whether to include soft-deleted files.
     * @param User|null $user        Explicit actor; defaults to the authenticated user.
     *
     * @return File|null
     * @throws FileException
     */
    public function find(int|string $id, bool $withTrashed = false, ?User $user = null): ?File
    {
        $file = File::query()
            ->when($withTrashed, fn($q) => $q->withTrashed())
            ->find($id);

        if (!$file) {
            return null;
        }

        $this->authorizeAction('file.view', $file, $user ?? arna_user());

        return $file;
    }

    /**
     * Get files for a tenant, enforcing view permission.
     *
     * @param int|string|null $tenantId The tenant ID (defaults to current context).
     * @param array           $filters  Optional filters (status, is_public, user_id, mime_type, order, limit).
     *
     * @return \Illuminate\Database\Eloquent\Collection
     * @throws FileException
     */
    public function getFilesForTenant(int|string|null $tenantId = null, array $filters = [])
    {
        $tenantId = $tenantId ?? arna_tenant_id();
        $user = arna_user();

        $this->authorizeAction('file.view', null, $user, $tenantId);

        $query = File::where('tenant_id', $tenantId);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['is_public'])) {
            $query->where('is_public', (bool) $filters['is_public']);
        }
        if (isset($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }
        if (isset($filters['mime_type'])) {
            $query->where('mime_type', $filters['mime_type']);
        }

        $orderBy = $filters['order_by'] ?? 'created_at';
        $orderDirection = $filters['order_direction'] ?? 'desc';
        $query->orderBy($orderBy, $orderDirection);

        if (isset($filters['limit'])) {
            $query->limit($filters['limit']);
        }

        return $query->get();
    }

    /**
     * Paginate tenant files using validated, allow-listed filters.
     *
     * @param int|string|null $tenantId
     * @param array<string, mixed> $filters
     */
    public function paginateFilesForTenant(
        int|string|null $tenantId = null,
        array $filters = []
    ): LengthAwarePaginator {
        $tenantId = $tenantId ?? arna_tenant_id();
        $user = arna_user();
        $this->authorizeAction('file.view', null, $user, $tenantId);

        return $this->buildTenantFileQuery($tenantId, $filters, false, $user)
            ->paginate(
                (int) ($filters['per_page'] ?? 20),
                ['*'],
                'page',
                max(1, (int) ($filters['page'] ?? 1))
            )
            ->withQueryString();
    }

    /**
     * Paginate the current tenant's recoverable, soft-deleted files.
     *
     * @param int|string|null $tenantId
     * @param array<string, mixed> $filters
     */
    public function paginateTrashedFilesForTenant(
        int|string|null $tenantId = null,
        array $filters = []
    ): LengthAwarePaginator {
        $tenantId = $tenantId ?? arna_tenant_id();
        $user = arna_user();
        $this->authorizeAction('file.restore', null, $user, $tenantId);

        return $this->buildTenantFileQuery($tenantId, $filters, true, $user)
            ->onlyTrashed()
            ->paginate(
                (int) ($filters['per_page'] ?? 20),
                ['*'],
                'page',
                max(1, (int) ($filters['page'] ?? 1))
            )
            ->withQueryString();
    }

    /**
     * Return folders for which the user has effective access, applying every
     * restricted ancestor in the tenant-scoped folder hierarchy.
     *
     * ACL grants are cumulative: a restricted parent and a restricted child
     * both require an explicit grant for the requested permission.
     *
     * @return list<int|string>
     */
    private function accessibleFolderIds(int|string|null $tenantId, User $user, string $permissionSlug): array
    {
        $folders = DB::table('file_folders')->where('tenant_id', $tenantId)
            ->get(['id', 'parent_id', 'acl_enabled'])
            ->keyBy(static fn (object $folder): string => (string) $folder->id);
        $grants = DB::table('file_folder_permissions')->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)->where('permission_slug', $permissionSlug)
            ->pluck('folder_id')->map(static fn ($id): string => (string) $id)->flip();

        $visible = [];
        foreach ($folders as $folder) {
            $cursor = $folder;
            $allowed = true;
            $visited = [];
            while ($cursor !== null) {
                $cursorId = (string) $cursor->id;
                if (isset($visited[$cursorId])) {
                    $allowed = false;
                    break;
                }
                $visited[$cursorId] = true;
                if ((bool) $cursor->acl_enabled && !$grants->has($cursorId)) {
                    $allowed = false;
                    break;
                }
                if ($cursor->parent_id === null) {
                    $cursor = null;
                    continue;
                }
                $parentId = (string) $cursor->parent_id;
                if (!$folders->has($parentId)) {
                    $allowed = false;
                    break;
                }
                $cursor = $folders->get($parentId);
            }
            if ($allowed) {
                $visible[] = $folder->id;
            }
        }

        return $visible;
    }

    /**
     * Build a tenant-scoped file query. Sort columns are allow-listed to
     * prevent user-controlled SQL identifiers; every query remains tenant-bound.
     *
     * @param int|string|null $tenantId
     * @param array<string, mixed> $filters
     */
    private function buildTenantFileQuery(
        int|string|null $tenantId,
        array $filters,
        bool $includeTrashed,
        ?User $user
    ) {
        $query = File::query()
            ->when($includeTrashed, fn ($builder) => $builder->withTrashed())
            ->where('tenant_id', $tenantId);

        // Folder restrictions inherit through every ancestor. A user must have
        // the requested permission on each restricted folder in the file's path.
        if ($user !== null) {
            $visibleFolderIds = $this->accessibleFolderIds($tenantId, $user, 'file.view');
            $query->where(function ($access) use ($visibleFolderIds): void {
                $access->whereNull('folder_id');
                if ($visibleFolderIds !== []) {
                    $access->orWhereIn('folder_id', $visibleFolderIds);
                }
            });
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (array_key_exists('is_public', $filters)) {
            $query->where('is_public', (bool) $filters['is_public']);
        }
        if (isset($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }
        if (isset($filters['mime_type'])) {
            $query->where('mime_type', $filters['mime_type']);
        }
        if (isset($filters['extension'])) {
            $query->where('extension', strtolower((string) $filters['extension']));
        }
        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $term = trim((string) $filters['search']);
            $query->where(function ($builder) use ($term): void {
                $builder->where('original_name', 'like', '%' . addcslashes($term, '%_\\\\') . '%')
                    ->orWhere('display_name_am', 'like', '%' . addcslashes($term, '%_\\\\') . '%')
                    ->orWhere('display_name_en', 'like', '%' . addcslashes($term, '%_\\\\') . '%');
            });
        }
        if (isset($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }
        if (isset($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        $sortColumns = ['original_name', 'size', 'created_at', 'updated_at', 'mime_type', 'extension'];
        $orderBy = in_array($filters['order_by'] ?? 'created_at', $sortColumns, true)
            ? ($filters['order_by'] ?? 'created_at')
            : 'created_at';
        $direction = ($filters['order_direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        return $query->orderBy($orderBy, $direction)->orderBy('id', 'desc');
    }

    /**
     * Summarize active and recoverable file storage for one tenant.
     *
     * @return array<string, mixed>
     */
    public function getStorageSummaryForTenant(int|string|null $tenantId = null): array
    {
        $tenantId = $tenantId ?? arna_tenant_id();
        $this->authorizeAction('file.view', null, arna_user(), $tenantId);

        $user = arna_user();
        $active = $this->buildTenantFileQuery($tenantId, [], false, $user);
        $trashed = $this->buildTenantFileQuery($tenantId, [], true, $user)->onlyTrashed();

        $byMimeType = (clone $active)
            // The tenant query carries its normal file-list ordering. Clear it
            // before aggregation so MySQL ONLY_FULL_GROUP_BY never sees
            // non-grouped created_at/id columns in the grouped MIME summary.
            ->reorder()
            ->selectRaw("COALESCE(mime_type, 'unknown') as mime_type, COUNT(*) as file_count, COALESCE(SUM(size), 0) as bytes")
            ->groupBy('mime_type')
            ->orderByDesc('bytes')
            ->get()
            ->map(static fn ($row): array => [
                'mime_type' => (string) $row->mime_type,
                'file_count' => (int) $row->file_count,
                'bytes' => (int) $row->bytes,
            ])
            ->values()
            ->all();

        return [
            'active_files' => (clone $active)->count(),
            'active_bytes' => (int) (clone $active)->sum('size'),
            'trashed_files' => (clone $trashed)->count(),
            'trashed_bytes' => (int) (clone $trashed)->sum('size'),
            'by_mime_type' => $byMimeType,
        ];
    }

    /**
     * Get the latest version of a file.
     *
     * @param int|string $fileId The original file ID.
     *
     * @return File|null
     * @throws FileException
     */
    public function getLatestVersion(int|string $fileId): ?File
    {
        $file = $this->find($fileId); // Enforces view permission
        if (!$file) {
            return null;
        }

        $familyIds = $this->getVersionFamilyIds($file);

        return File::where('tenant_id', $file->tenant_id)
            ->whereIn('id', $familyIds)
            ->orderBy('version', 'desc')
            ->orderBy('id', 'desc')
            ->first();
    }

    /**
     * Get full version history of a file.
     *
     * @param int|string $fileId The original file ID.
     *
     * @return \Illuminate\Database\Eloquent\Collection
     * @throws FileException
     */
    public function getVersionHistory(int|string $fileId)
    {
        $file = $this->find($fileId); // Enforces view permission
        if (!$file) {
            return collect();
        }

        $familyIds = $this->getVersionFamilyIds($file);

        return File::where('tenant_id', $file->tenant_id)
            ->whereIn('id', $familyIds)
            ->orderBy('version', 'asc')
            ->orderBy('id', 'asc')
            ->get();
    }

    /**
     * Recover the caller-supplied directory from the canonical storage path.
     * buildPath appends the tenant segment itself, so passing dirname(path)
     * directly would duplicate tenant_{id} on every new version.
     */
    private function directoryForVersion(File $file): ?string
    {
        $directory = dirname($file->path);
        $tenantSegment = 'tenant_' . $file->tenant_id;

        if ($directory === $tenantSegment || $directory === '.') {
            return null;
        }

        $tenantSuffix = '/' . $tenantSegment;
        if (!str_ends_with($directory, $tenantSuffix)) {
            return null;
        }

        $relativeDirectory = substr($directory, 0, -strlen($tenantSuffix));

        return $relativeDirectory !== '' ? $relativeDirectory : null;
    }

    /**
     * Resolve every version in a file's tenant-scoped lineage.
     *
     * Version records point to the immediately preceding version, not
     * always to the original root. Walk to the root, then collect all
     * descendants in bounded tenant-scoped batches.
     *
     * @return list<int>
     */
    private function getVersionFamilyIds(File $file): array
    {
        $root = $file;
        while ($root->parent_file_id !== null) {
            $parent = File::query()
                ->where('tenant_id', $file->tenant_id)
                ->find($root->parent_file_id);
            if (!$parent) {
                break;
            }
            $root = $parent;
        }

        $ids = [(int) $root->id];
        $frontier = $ids;

        while ($frontier !== []) {
            $children = File::query()
                ->where('tenant_id', $file->tenant_id)
                ->whereIn('parent_file_id', $frontier)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $newIds = array_values(array_diff($children, $ids));
            if ($newIds === []) {
                break;
            }

            $ids = array_merge($ids, $newIds);
            $frontier = $newIds;
        }

        return $ids;
    }

    /**
     * Validate an uploaded file's size and extension against configuration.
     *
     * @param UploadedFile $uploadedFile
     *
     * @throws FileException
     */
    private function validateFile(UploadedFile $uploadedFile): void
    {
        $maxSize = (int) config('arna.files.max_upload_size', 100) * 1024 * 1024;
        $allowedExtensions = config('arna.files.allowed_extensions', []);

        if ($uploadedFile->getSize() > $maxSize) {
            throw FileException::tooLarge($maxSize, $uploadedFile->getSize());
        }

        $extension = strtolower($uploadedFile->getClientOriginalExtension());
        if (!empty($allowedExtensions) && !in_array($extension, $allowedExtensions, true)) {
            throw FileException::extensionNotAllowed($extension, $allowedExtensions);
        }
    }

    /**
     * Generate a safe, unique stored file name.
     *
     * @param string $baseName The base name (without extension).
     * @param string $extension The file extension.
     *
     * @return string
     */
    private function generateStoredName(string $baseName, string $extension): string
    {
        $baseName = Str::slug($baseName);
        $uniqueId = Str::random(16);
        return $baseName . '_' . $uniqueId . '.' . $extension;
    }

    /**
     * Build a sanitized storage path.
     * Prevents path traversal by stripping dangerous characters and normalizing.
     *
     * @param string|null     $directory  User-supplied directory.
     * @param int|string|null $tenantId   Tenant ID for tenant folder.
     * @param string          $storedName Stored file name.
     *
     * @return string
     */
    private function buildPath(?string $directory, int|string|null $tenantId, string $storedName): string
    {
        $parts = [];

        if ($directory) {
            // Sanitize directory: remove any "../", "..\\", leading/trailing slashes, and null bytes
            $directory = trim($directory, '/\\');
            $directory = str_replace(['../', '..\\', "\0"], '', $directory);
            $directory = preg_replace('/\.\./', '', $directory);
            $directory = trim($directory, '/\\');
            if ($directory !== '') {
                $parts[] = $directory;
            }
        }

        if ($tenantId !== null) {
            $parts[] = 'tenant_' . $tenantId;
        }

        $parts[] = $storedName;

        return implode('/', $parts);
    }

    /**
     * Resolve a file instance from either a model instance or an ID.
     *
     * @param File|int|string $file
     * @param bool            $withTrashed
     *
     * @return File
     * @throws FileException
     */
    private function resolveFile($file, bool $withTrashed = false): File
    {
        if ($file instanceof File) {
            return $file;
        }

        $resolved = File::query()
            ->when($withTrashed, fn($q) => $q->withTrashed())
            ->find($file);

        if (!$resolved) {
            throw FileException::notFound((string) $file);
        }
        return $resolved;
    }

    /**
     * Authorize a file action.
     *
     * Three checks, in order:
     *
     *   1. AUTHENTICATION — the caller must supply an authenticated user.
     *      Public file downloads do not reach this method: the public
     *      branch in `download()` short-circuits before the call.
     *
     *   2. TENANT MEMBERSHIP — when a tenant id is known (from the file
     *      or from the explicit argument), the user must be a member of
     *      it. This is a separate concern from permission resolution:
     *      a user can hold a permission in a tenant they are not a
     *      member of, and file operations must reject that case.
     *
     *   3. PERMISSION — the platform's single permission authority,
     *      `AuthorizationService::hasPermission()`, resolves the
     *      requested slug. That service resolves tenant-scoped direct grants from the assignment
     *      ledger and role-derived grants from ledger-backed tenant roles.
     *      Legacy direct-permission pivots do not authorize tenant permissions;
     *      legacy application/global role grants remain subject to their
     *      non-tenant scope rules. Shared catalogue permissions are tenant-
     *      scoped only through an explicit ledger assignment. See the class docblock §"1.0.1 — C-10
     *      remediation" for why the earlier direct-pivot query was
     *      wrong.
     *
     * The `applicationSlug` argument is `null` because file operations
     * are not scoped to a specific application in the current platform.
     * When application-scoped files are introduced in a future phase,
     * the slug should be plumbed through this method.
     *
     * @param string          $permissionSlug The permission slug required.
     * @param File|null       $file           Optional file to derive tenant ID.
     * @param User|null       $user           The user to authorize.
     * @param int|string|null $tenantId       Explicit tenant ID (overrides file tenant).
     *
     * @throws FileException
     */
    private function authorizeAction(
        string $permissionSlug,
        ?File $file = null,
        ?User $user = null,
        int|string|null $tenantId = null
    ): void {
        // Determine tenant ID from file if not provided
        if ($file !== null) {
            $tenantId = $file->tenant_id;
        }

        // Authentication is required for all non‑public actions
        if (!$user) {
            throw FileException::authRequired();
        }

        // Check tenant membership if a tenant is involved
        if ($tenantId !== null) {
            $isMember = $user->tenants()->where('tenant_id', $tenantId)->exists();
            if (!$isMember) {
                throw FileException::accessDenied('User does not belong to this tenant.');
            }
        }

        // Check permission via the platform's single permission
        // authority. This replaces the direct-pivot query that used to
        // live here; see the class docblock §"1.0.1 — C-10
        // remediation" for the rationale.
        $hasPermission = $this->authorizationService->hasPermission(
            permissionSlug:  $permissionSlug,
            user:            $user,
            tenantId:        $tenantId,
            applicationSlug: null,
        );

        if (!$hasPermission) {
            throw new FileException(
                "Permission '$permissionSlug' is required.",
                FileException::ERROR_FILE_ACCESS_DENIED,
                403
            );
        }

        // A folder's ACL applies to its full descendant path. Every restricted
        // ancestor must grant the requested operation; no child can escape a parent ACL.
        if ($file !== null && $file->folder_id !== null) {
            $allowedFolderIds = $this->accessibleFolderIds($tenantId, $user, $permissionSlug);
            if (!in_array((string) $file->folder_id, array_map('strval', $allowedFolderIds), true)) {
                throw new FileException(
                    "Folder access does not grant '$permissionSlug'.",
                    FileException::ERROR_FILE_ACCESS_DENIED,
                    403
                );
            }
        }
    }

    /**
     * Record an audit entry if an AuditService is available.
     *
     * @param string $action The audit action name.
     * @param File   $file   The file associated with the event.
     * @param array  $data   Additional data for the audit log.
     */
    private function audit(string $action, File $file, array $data = []): void
    {
        if ($this->auditService) {
            $this->auditService->log(
                action: $action,
                data: $data,
                user: $data['user_id'] ?? null,
                tenantId: $file->tenant_id,
                resourceType: 'file',
                resourceId: (string) $file->id,
                oldValues: null,
                newValues: null
            );
        }
    }
}