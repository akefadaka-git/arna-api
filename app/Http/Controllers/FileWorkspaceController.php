<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\FileManagement\Models\File;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class FileWorkspaceController extends Controller
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function folders(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.folder.view');
        // Folder ACLs are folder-local: parent grants do not implicitly grant access
        // to child folders. Each ACL-managed folder requires its own explicit grant.
        $rows = DB::table('file_folders')->where('tenant_id', $tenant)->orderBy('name')->get()
            ->filter(fn (object $folder): bool => $this->folderGrantAllowsFolder($folder, $request, 'file.view'))
            ->values();
        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function createFolder(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.folder.manage');
        $data = $request->validate(['name' => ['required','string','max:160'], 'parent_id' => ['nullable','integer']]);
        $parent = null;
        if (!empty($data['parent_id'])) {
            $parent = DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $data['parent_id'])->first();
            abort_unless($parent, 404);
            abort_unless($this->folderGrantAllowsFolder($parent, $request, 'file.update'), 403,
                'Parent folder access does not grant this operation.');
        }
        $id = DB::table('file_folders')->insertGetId([
            'tenant_id' => $tenant, 'parent_id' => $parent?->id, 'name' => trim($data['name']),
            'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($tenant, $request, 'folder.created', null, ['folder_id' => $id, 'parent_id' => $parent?->id]);
        return response()->json(['success' => true, 'data' => DB::table('file_folders')->where('id', $id)->first()], 201);
    }

    public function setFolderPermission(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.folder.manage');
        $data = $request->validate([
            'user_id' => ['required','integer'],
            'permission_slug' => ['required','in:file.view,file.download,file.update,file.delete,file.force_delete,file.restore,file.share'],
            'enabled' => ['required','boolean'],
        ]);
        $folder = DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)->first();
        abort_unless($folder, 404);
        $target = \MaaleArna\Arna\Core\Auth\Models\User::query()->findOrFail($data['user_id']);
        abort_unless($target->tenants()->where('tenant_id', $tenant)->exists(), 404);
        if ($data['enabled']) {
            // Once restricted, a folder stays restricted even after its last grant is revoked.
            DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)
                ->update(['acl_enabled' => true, 'updated_at' => now()]);
        }
        $grant = [
            'tenant_id' => $tenant, 'folder_id' => $id, 'user_id' => $target->id,
            'permission_slug' => $data['permission_slug'], 'granted_by' => $request->user()->id,
            'created_at' => now(), 'updated_at' => now(),
        ];
        if ($data['enabled']) {
            DB::table('file_folder_permissions')->updateOrInsert(
                ['folder_id' => $id, 'user_id' => $target->id, 'permission_slug' => $data['permission_slug']],
                $grant
            );
        } else {
            DB::table('file_folder_permissions')->where('tenant_id', $tenant)->where('folder_id', $id)
                ->where('user_id', $target->id)->where('permission_slug', $data['permission_slug'])->delete();
        }
        $this->audit($tenant, $request, $data['enabled'] ? 'folder.permission_granted' : 'folder.permission_revoked', null, [
            'folder_id' => $id, 'user_id' => $target->id, 'permission_slug' => $data['permission_slug'],
        ]);
        return response()->json(['success' => true]);
    }

    public function moveFolder(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.folder.manage');
        $data = $request->validate(['parent_id' => ['nullable','integer']]);
        $folder = DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)->first();
        abort_unless($folder, 404);
        $parentId = $data['parent_id'] ?? null;
        if ($parentId !== null) {
            $parent = DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $parentId)->first();
            abort_unless($parent && $parentId !== $id, 422);
            abort_unless($this->folderGrantAllowsFolder($parent, $request, 'file.update'), 403,
                'Parent folder access does not grant this operation.');
            $cursor = $parent;
            while ($cursor) {
                abort_if((int) $cursor->id === $id, 422, 'Folder hierarchy cannot contain a cycle.');
                $cursor = $cursor->parent_id
                    ? DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $cursor->parent_id)->first()
                    : null;
            }
        }
        DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)->update(['parent_id' => $parentId, 'updated_at' => now()]);
        $this->audit($tenant, $request, 'folder.moved', null, ['folder_id' => $id, 'parent_id' => $parentId]);
        return response()->json(['success' => true]);
    }

    public function deleteFolder(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.folder.manage');
        $folder = DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)->first();
        abort_unless($folder, 404);
        DB::transaction(function () use ($tenant, $id): void {
            $lockedFolder = DB::table('file_folders')->where('tenant_id', $tenant)
                ->where('id', $id)->lockForUpdate()->first();
            abort_unless($lockedFolder, 404);
            $child = DB::table('file_folders')->where('tenant_id', $tenant)
                ->where('parent_id', $id)->lockForUpdate()->first();
            $attachedFile = File::withTrashed()->where('tenant_id', $tenant)
                ->where('folder_id', $id)->lockForUpdate()->first();
            abort_if($child !== null || $attachedFile !== null, 409, 'Folder must be empty before deletion.');
            DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)->delete();
        });
        $this->audit($tenant, $request, 'folder.deleted', ['folder_id' => $id], null);
        return response()->json(['success' => true]);
    }

    public function moveFile(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.update');
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($id);
        $data = $request->validate(['folder_id' => ['nullable','integer']]);
        $folderId = $data['folder_id'] ?? null;
        if ($folderId !== null) {
            $targetFolder = DB::table('file_folders')->where('tenant_id', $tenant)
                ->where('id', $folderId)->first();
            abort_unless($targetFolder, 404);
            abort_unless($this->folderGrantAllowsFolder($targetFolder, $request, 'file.update'), 403,
                'Target folder access does not grant this operation.');
        }
        $this->assertFolderGrant($file, $request, 'file.update');
        $old = $file->folder_id;
        $file->folder_id = $folderId;
        $file->save();
        $this->audit($tenant, $request, 'file.moved', ['folder_id' => $old], ['folder_id' => $folderId], $id);
        return response()->json(['success' => true, 'data' => ['id' => $id, 'folder_id' => $folderId]]);
    }

    public function tags(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.tag.view');
        return response()->json(['success' => true, 'data' => DB::table('file_tags')->where('tenant_id', $tenant)->orderBy('name')->get()]);
    }

    public function createTag(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.tag.manage');
        $data = $request->validate(['name' => ['required','string','max:80'], 'color' => ['nullable','string','max:24']]);
        $id = DB::table('file_tags')->insertGetId([
            'tenant_id' => $tenant, 'name' => trim($data['name']), 'color' => $data['color'] ?? null,
            'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($tenant, $request, 'tag.created', null, ['tag_id' => $id]);
        return response()->json(['success' => true, 'data' => DB::table('file_tags')->where('id', $id)->first()], 201);
    }

    public function assignTags(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.tag.assign');
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($id);
        $this->assertFolderGrant($file, $request, 'file.update');
        $data = $request->validate(['tag_ids' => ['required','array','max:50'], 'tag_ids.*' => ['required','integer','distinct']]);
        $tags = DB::table('file_tags')->where('tenant_id', $tenant)->whereIn('id', $data['tag_ids'])->pluck('id')->all();
        abort_unless(count($tags) === count($data['tag_ids']), 422, 'One or more tags are outside this tenant.');
        DB::transaction(function () use ($tenant, $id, $tags, $request): void {
            DB::table('file_file_tag')->where('tenant_id', $tenant)->where('file_id', $id)->delete();
            foreach ($tags as $tagId) {
                DB::table('file_file_tag')->insert([
                    'tenant_id' => $tenant, 'file_id' => $id, 'tag_id' => $tagId,
                    'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        $this->audit($tenant, $request, 'file.tags_updated', null, ['tag_ids' => $tags], $id);
        return response()->json(['success' => true, 'data' => ['tag_ids' => $tags]]);
    }

    public function favorites(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.favorite');
        $ids = DB::table('file_favorites')->where('tenant_id', $tenant)->where('user_id', $request->user()->id)->pluck('file_id');
        $files = File::query()->where('tenant_id', $tenant)->whereIn('id', $ids)->get()
            ->filter(fn (File $file): bool => $this->folderGrantAllows($file, $request, 'file.view'))
            ->map(fn (File $file): array => [
                'id' => $file->id, 'original_name' => $file->original_name,
                'mime_type' => $file->mime_type, 'extension' => $file->extension,
                'size' => $file->size, 'folder_id' => $file->folder_id,
            ])->values();
        return response()->json(['success' => true, 'data' => $files]);
    }

    public function toggleFavorite(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.favorite');
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($id);
        abort_unless($this->folderGrantAllows($file, $request, 'file.view'), 403);
        $query = DB::table('file_favorites')->where('tenant_id', $tenant)->where('user_id', $request->user()->id)->where('file_id', $id);
        if ($query->exists()) {
            $query->delete();
            $active = false;
        } else {
            DB::table('file_favorites')->insert([
                'tenant_id' => $tenant, 'user_id' => $request->user()->id, 'file_id' => $id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $active = true;
        }
        $this->audit($tenant, $request, $active ? 'file.favorited' : 'file.unfavorited', null, ['favorite' => $active], $id);
        return response()->json(['success' => true, 'data' => ['favorite' => $active]]);
    }

    public function createShare(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.share');
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($id);
        $this->assertFolderGrant($file, $request, 'file.share');
        $data = $request->validate([
            'scope' => ['required','in:view,download'], 'expires_at' => ['required','date','after:now'],
            'password' => ['nullable','string','min:10','max:200'], 'max_accesses' => ['nullable','integer','min:1','max:10000'],
        ]);
        $token = Str::random(64);
        $shareId = DB::table('file_shares')->insertGetId([
            'tenant_id' => $tenant, 'file_id' => $id, 'created_by' => $request->user()->id,
            'token_hash' => hash('sha256', $token), 'scope' => $data['scope'],
            'expires_at' => $data['expires_at'], 'password_hash' => isset($data['password']) ? Hash::make($data['password']) : null,
            'max_accesses' => $data['max_accesses'] ?? null, 'access_count' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($tenant, $request, 'file.share_created', null, ['share_id' => $shareId, 'scope' => $data['scope'], 'expires_at' => $data['expires_at']], $id, $shareId);
        return response()->json(['success' => true, 'data' => ['id' => $shareId, 'token' => $token, 'scope' => $data['scope'], 'expires_at' => $data['expires_at']] ], 201);
    }

    public function shares(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.share');
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($id);
        $this->assertFolderGrant($file, $request, 'file.share');
        $rows = DB::table('file_shares')->where('tenant_id', $tenant)->where('file_id', $id)
            ->orderByDesc('created_at')
            ->get(['id', 'scope', 'expires_at', 'revoked_at', 'max_accesses', 'access_count', 'created_at']);
        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function revokeShare(Request $request, int $shareId): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.share');
        $share = DB::table('file_shares')->where('tenant_id', $tenant)->where('id', $shareId)->first();
        abort_unless($share, 404);
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($share->file_id);
        $this->assertFolderGrant($file, $request, 'file.share');
        DB::table('file_shares')->where('tenant_id', $tenant)->where('id', $shareId)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        $this->audit($tenant, $request, 'file.share_revoked', null, ['share_id' => $shareId], $share->file_id, $shareId);
        return response()->json(['success' => true]);
    }

    public function publicShare(Request $request, string $token): JsonResponse
    {
        $share = $this->resolveShare($token, $request, 'view');
        $file = File::query()->where('tenant_id', $share->tenant_id)->findOrFail($share->file_id);
        $response = response()->json(['success' => true, 'data' => [
            'id' => $file->id, 'name' => $file->display_name, 'mime_type' => $file->mime_type,
            'size' => $file->size, 'created_at' => $file->created_at?->toIso8601String(),
        ]]);
        $this->recordShareAccess($share, $token, $request, 'view');
        return $response;
    }

    public function publicShareDownload(Request $request, string $token): \Illuminate\Http\Response
    {
        $share = $this->resolveShare($token, $request, 'download');
        $file = File::query()->where('tenant_id', $share->tenant_id)->findOrFail($share->file_id);
        $disk = \Illuminate\Support\Facades\Storage::disk($file->disk);
        abort_unless($disk->exists($file->path), 404, 'Shared file is unavailable.');
        $content = $disk->get($file->path);
        abort_if($content === false, 404, 'Shared file is unavailable.');

        $safeFilename = basename(str_replace('\\', '/', $file->original_name));
        $fallbackFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', Str::ascii($safeFilename)) ?: 'download';
        $response = response($content, 200, [
            'Content-Type' => $file->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition(
                \Symfony\Component\HttpFoundation\HeaderUtils::DISPOSITION_ATTACHMENT,
                $safeFilename,
                $fallbackFilename
            ),
            'Content-Length' => strlen($content),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $this->recordShareAccess($share, $token, $request, 'download');
        return $response;
    }

    private function resolveShare(string $token, Request $request, string $requiredScope): object
    {
        $share = DB::table('file_shares')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($share && !$share->revoked_at && now()->lt($share->expires_at), 404);
        abort_unless($share->scope === $requiredScope, 403);
        abort_if($share->max_accesses !== null && $share->access_count >= $share->max_accesses, 410);
        $this->assertSharePassword($share, $request);
        return $share;
    }

    private function recordShareAccess(object $share, string $token, Request $request, string $requiredScope): void
    {
        DB::transaction(function () use ($share, $token, $request, $requiredScope): void {
            $locked = DB::table('file_shares')->where('id', $share->id)
                ->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            abort_unless($locked && !$locked->revoked_at && now()->lt($locked->expires_at), 404);
            abort_unless($locked->scope === $requiredScope, 403);
            abort_if($locked->max_accesses !== null && $locked->access_count >= $locked->max_accesses, 410);
            $this->assertSharePassword($locked, $request);

            DB::table('file_shares')->where('id', $locked->id)->increment('access_count');
            DB::table('file_share_events')->insert([
                'tenant_id' => $locked->tenant_id, 'share_id' => $locked->id, 'file_id' => $locked->file_id,
                'actor_id' => null, 'event' => 'share.accessed',
                'ip_hash' => hash('sha256', (string) $request->ip()),
                'context' => json_encode(['scope' => $requiredScope]), 'created_at' => now(),
            ]);
        });
    }

    private function assertSharePassword(object $share, Request $request): void
    {
        if ($share->password_hash !== null) {
            abort_unless(
                $request->isMethod('POST')
                    && is_string($request->input('password'))
                    && Hash::check($request->input('password'), $share->password_hash),
                403
            );
        }
    }

    private function folderGrantAllows(File $file, Request $request, string $permission): bool
    {
        if ($file->folder_id === null) {
            return true;
        }
        $folder = DB::table('file_folders')->where('tenant_id', $file->tenant_id)
            ->where('id', $file->folder_id)->first();
        return $folder !== null && $this->folderGrantAllowsFolder($folder, $request, $permission);
    }
    private function folderGrantAllowsFolder(object $folder, Request $request, string $permission): bool
    {
        $cursor = $folder;
        $visited = [];
        while ($cursor !== null) {
            $folderId = (int) $cursor->id;
            if (isset($visited[$folderId])) {
                return false;
            }
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\FileManagement\Models\File;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class FileWorkspaceController extends Controller
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function folders(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.folder.view');
        // Folder ACLs are folder-local: parent grants do not implicitly grant access
        // to child folders. Each ACL-managed folder requires its own explicit grant.
        $rows = DB::table('file_folders')->where('tenant_id', $tenant)->orderBy('name')->get()
            ->filter(fn (object $folder): bool => $this->folderGrantAllowsFolder($folder, $request, 'file.view'))
            ->values();
        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function createFolder(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.folder.manage');
        $data = $request->validate(['name' => ['required','string','max:160'], 'parent_id' => ['nullable','integer']]);
        $parent = null;
        if (!empty($data['parent_id'])) {
            $parent = DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $data['parent_id'])->first();
            abort_unless($parent, 404);
            abort_unless($this->folderGrantAllowsFolder($parent, $request, 'file.update'), 403,
                'Parent folder access does not grant this operation.');
        }
        $id = DB::table('file_folders')->insertGetId([
            'tenant_id' => $tenant, 'parent_id' => $parent?->id, 'name' => trim($data['name']),
            'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($tenant, $request, 'folder.created', null, ['folder_id' => $id, 'parent_id' => $parent?->id]);
        return response()->json(['success' => true, 'data' => DB::table('file_folders')->where('id', $id)->first()], 201);
    }

    public function setFolderPermission(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.folder.manage');
        $data = $request->validate([
            'user_id' => ['required','integer'],
            'permission_slug' => ['required','in:file.view,file.download,file.update,file.delete,file.force_delete,file.restore,file.share'],
            'enabled' => ['required','boolean'],
        ]);
        $folder = DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)->first();
        abort_unless($folder, 404);
        $target = \MaaleArna\Arna\Core\Auth\Models\User::query()->findOrFail($data['user_id']);
        abort_unless($target->tenants()->where('tenant_id', $tenant)->exists(), 404);
        if ($data['enabled']) {
            // Once restricted, a folder stays restricted even after its last grant is revoked.
            DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)
                ->update(['acl_enabled' => true, 'updated_at' => now()]);
        }
        $grant = [
            'tenant_id' => $tenant, 'folder_id' => $id, 'user_id' => $target->id,
            'permission_slug' => $data['permission_slug'], 'granted_by' => $request->user()->id,
            'created_at' => now(), 'updated_at' => now(),
        ];
        if ($data['enabled']) {
            DB::table('file_folder_permissions')->updateOrInsert(
                ['folder_id' => $id, 'user_id' => $target->id, 'permission_slug' => $data['permission_slug']],
                $grant
            );
        } else {
            DB::table('file_folder_permissions')->where('tenant_id', $tenant)->where('folder_id', $id)
                ->where('user_id', $target->id)->where('permission_slug', $data['permission_slug'])->delete();
        }
        $this->audit($tenant, $request, $data['enabled'] ? 'folder.permission_granted' : 'folder.permission_revoked', null, [
            'folder_id' => $id, 'user_id' => $target->id, 'permission_slug' => $data['permission_slug'],
        ]);
        return response()->json(['success' => true]);
    }

    public function moveFolder(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.folder.manage');
        $data = $request->validate(['parent_id' => ['nullable','integer']]);
        $folder = DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)->first();
        abort_unless($folder, 404);
        $parentId = $data['parent_id'] ?? null;
        if ($parentId !== null) {
            $parent = DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $parentId)->first();
            abort_unless($parent && $parentId !== $id, 422);
            abort_unless($this->folderGrantAllowsFolder($parent, $request, 'file.update'), 403,
                'Parent folder access does not grant this operation.');
            $cursor = $parent;
            while ($cursor) {
                abort_if((int) $cursor->id === $id, 422, 'Folder hierarchy cannot contain a cycle.');
                $cursor = $cursor->parent_id
                    ? DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $cursor->parent_id)->first()
                    : null;
            }
        }
        DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)->update(['parent_id' => $parentId, 'updated_at' => now()]);
        $this->audit($tenant, $request, 'folder.moved', null, ['folder_id' => $id, 'parent_id' => $parentId]);
        return response()->json(['success' => true]);
    }

    public function deleteFolder(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.folder.manage');
        $folder = DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)->first();
        abort_unless($folder, 404);
        DB::transaction(function () use ($tenant, $id): void {
            $lockedFolder = DB::table('file_folders')->where('tenant_id', $tenant)
                ->where('id', $id)->lockForUpdate()->first();
            abort_unless($lockedFolder, 404);
            $child = DB::table('file_folders')->where('tenant_id', $tenant)
                ->where('parent_id', $id)->lockForUpdate()->first();
            $attachedFile = File::withTrashed()->where('tenant_id', $tenant)
                ->where('folder_id', $id)->lockForUpdate()->first();
            abort_if($child !== null || $attachedFile !== null, 409, 'Folder must be empty before deletion.');
            DB::table('file_folders')->where('tenant_id', $tenant)->where('id', $id)->delete();
        });
        $this->audit($tenant, $request, 'folder.deleted', ['folder_id' => $id], null);
        return response()->json(['success' => true]);
    }

    public function moveFile(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.update');
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($id);
        $data = $request->validate(['folder_id' => ['nullable','integer']]);
        $folderId = $data['folder_id'] ?? null;
        if ($folderId !== null) {
            $targetFolder = DB::table('file_folders')->where('tenant_id', $tenant)
                ->where('id', $folderId)->first();
            abort_unless($targetFolder, 404);
            abort_unless($this->folderGrantAllowsFolder($targetFolder, $request, 'file.update'), 403,
                'Target folder access does not grant this operation.');
        }
        $this->assertFolderGrant($file, $request, 'file.update');
        $old = $file->folder_id;
        $file->folder_id = $folderId;
        $file->save();
        $this->audit($tenant, $request, 'file.moved', ['folder_id' => $old], ['folder_id' => $folderId], $id);
        return response()->json(['success' => true, 'data' => ['id' => $id, 'folder_id' => $folderId]]);
    }

    public function tags(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.tag.view');
        return response()->json(['success' => true, 'data' => DB::table('file_tags')->where('tenant_id', $tenant)->orderBy('name')->get()]);
    }

    public function createTag(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.tag.manage');
        $data = $request->validate(['name' => ['required','string','max:80'], 'color' => ['nullable','string','max:24']]);
        $id = DB::table('file_tags')->insertGetId([
            'tenant_id' => $tenant, 'name' => trim($data['name']), 'color' => $data['color'] ?? null,
            'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($tenant, $request, 'tag.created', null, ['tag_id' => $id]);
        return response()->json(['success' => true, 'data' => DB::table('file_tags')->where('id', $id)->first()], 201);
    }

    public function assignTags(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.tag.assign');
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($id);
        $this->assertFolderGrant($file, $request, 'file.update');
        $data = $request->validate(['tag_ids' => ['required','array','max:50'], 'tag_ids.*' => ['required','integer','distinct']]);
        $tags = DB::table('file_tags')->where('tenant_id', $tenant)->whereIn('id', $data['tag_ids'])->pluck('id')->all();
        abort_unless(count($tags) === count($data['tag_ids']), 422, 'One or more tags are outside this tenant.');
        DB::transaction(function () use ($tenant, $id, $tags, $request): void {
            DB::table('file_file_tag')->where('tenant_id', $tenant)->where('file_id', $id)->delete();
            foreach ($tags as $tagId) {
                DB::table('file_file_tag')->insert([
                    'tenant_id' => $tenant, 'file_id' => $id, 'tag_id' => $tagId,
                    'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        $this->audit($tenant, $request, 'file.tags_updated', null, ['tag_ids' => $tags], $id);
        return response()->json(['success' => true, 'data' => ['tag_ids' => $tags]]);
    }

    public function favorites(Request $request): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.favorite');
        $ids = DB::table('file_favorites')->where('tenant_id', $tenant)->where('user_id', $request->user()->id)->pluck('file_id');
        $files = File::query()->where('tenant_id', $tenant)->whereIn('id', $ids)->get()
            ->filter(fn (File $file): bool => $this->folderGrantAllows($file, $request, 'file.view'))
            ->map(fn (File $file): array => [
                'id' => $file->id, 'original_name' => $file->original_name,
                'mime_type' => $file->mime_type, 'extension' => $file->extension,
                'size' => $file->size, 'folder_id' => $file->folder_id,
            ])->values();
        return response()->json(['success' => true, 'data' => $files]);
    }

    public function toggleFavorite(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.favorite');
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($id);
        abort_unless($this->folderGrantAllows($file, $request, 'file.view'), 403);
        $query = DB::table('file_favorites')->where('tenant_id', $tenant)->where('user_id', $request->user()->id)->where('file_id', $id);
        if ($query->exists()) {
            $query->delete();
            $active = false;
        } else {
            DB::table('file_favorites')->insert([
                'tenant_id' => $tenant, 'user_id' => $request->user()->id, 'file_id' => $id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $active = true;
        }
        $this->audit($tenant, $request, $active ? 'file.favorited' : 'file.unfavorited', null, ['favorite' => $active], $id);
        return response()->json(['success' => true, 'data' => ['favorite' => $active]]);
    }

    public function createShare(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.share');
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($id);
        $this->assertFolderGrant($file, $request, 'file.share');
        $data = $request->validate([
            'scope' => ['required','in:view,download'], 'expires_at' => ['required','date','after:now'],
            'password' => ['nullable','string','min:10','max:200'], 'max_accesses' => ['nullable','integer','min:1','max:10000'],
        ]);
        $token = Str::random(64);
        $shareId = DB::table('file_shares')->insertGetId([
            'tenant_id' => $tenant, 'file_id' => $id, 'created_by' => $request->user()->id,
            'token_hash' => hash('sha256', $token), 'scope' => $data['scope'],
            'expires_at' => $data['expires_at'], 'password_hash' => isset($data['password']) ? Hash::make($data['password']) : null,
            'max_accesses' => $data['max_accesses'] ?? null, 'access_count' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($tenant, $request, 'file.share_created', null, ['share_id' => $shareId, 'scope' => $data['scope'], 'expires_at' => $data['expires_at']], $id, $shareId);
        return response()->json(['success' => true, 'data' => ['id' => $shareId, 'token' => $token, 'scope' => $data['scope'], 'expires_at' => $data['expires_at']] ], 201);
    }

    public function shares(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.share');
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($id);
        $this->assertFolderGrant($file, $request, 'file.share');
        $rows = DB::table('file_shares')->where('tenant_id', $tenant)->where('file_id', $id)
            ->orderByDesc('created_at')
            ->get(['id', 'scope', 'expires_at', 'revoked_at', 'max_accesses', 'access_count', 'created_at']);
        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function revokeShare(Request $request, int $shareId): JsonResponse
    {
        $tenant = $this->tenant($request, 'file.share');
        $share = DB::table('file_shares')->where('tenant_id', $tenant)->where('id', $shareId)->first();
        abort_unless($share, 404);
        $file = File::query()->where('tenant_id', $tenant)->findOrFail($share->file_id);
        $this->assertFolderGrant($file, $request, 'file.share');
        DB::table('file_shares')->where('tenant_id', $tenant)->where('id', $shareId)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        $this->audit($tenant, $request, 'file.share_revoked', null, ['share_id' => $shareId], $share->file_id, $shareId);
        return response()->json(['success' => true]);
    }

    public function publicShare(Request $request, string $token): JsonResponse
    {
        $share = $this->resolveShare($token, $request, 'view');
        $file = File::query()->where('tenant_id', $share->tenant_id)->findOrFail($share->file_id);
        $response = response()->json(['success' => true, 'data' => [
            'id' => $file->id, 'name' => $file->display_name, 'mime_type' => $file->mime_type,
            'size' => $file->size, 'created_at' => $file->created_at?->toIso8601String(),
        ]]);
        $this->recordShareAccess($share, $token, $request, 'view');
        return $response;
    }

    public function publicShareDownload(Request $request, string $token): \Illuminate\Http\Response
    {
        $share = $this->resolveShare($token, $request, 'download');
        $file = File::query()->where('tenant_id', $share->tenant_id)->findOrFail($share->file_id);
        $disk = \Illuminate\Support\Facades\Storage::disk($file->disk);
        abort_unless($disk->exists($file->path), 404, 'Shared file is unavailable.');
        $content = $disk->get($file->path);
        abort_if($content === false, 404, 'Shared file is unavailable.');

        $safeFilename = basename(str_replace('\\', '/', $file->original_name));
        $fallbackFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', Str::ascii($safeFilename)) ?: 'download';
        $response = response($content, 200, [
            'Content-Type' => $file->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition(
                \Symfony\Component\HttpFoundation\HeaderUtils::DISPOSITION_ATTACHMENT,
                $safeFilename,
                $fallbackFilename
            ),
            'Content-Length' => strlen($content),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $this->recordShareAccess($share, $token, $request, 'download');
        return $response;
    }

    private function resolveShare(string $token, Request $request, string $requiredScope): object
    {
        $share = DB::table('file_shares')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($share && !$share->revoked_at && now()->lt($share->expires_at), 404);
        abort_unless($share->scope === $requiredScope, 403);
        abort_if($share->max_accesses !== null && $share->access_count >= $share->max_accesses, 410);
        $this->assertSharePassword($share, $request);
        return $share;
    }

    private function recordShareAccess(object $share, string $token, Request $request, string $requiredScope): void
    {
        DB::transaction(function () use ($share, $token, $request, $requiredScope): void {
            $locked = DB::table('file_shares')->where('id', $share->id)
                ->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            abort_unless($locked && !$locked->revoked_at && now()->lt($locked->expires_at), 404);
            abort_unless($locked->scope === $requiredScope, 403);
            abort_if($locked->max_accesses !== null && $locked->access_count >= $locked->max_accesses, 410);
            $this->assertSharePassword($locked, $request);

            DB::table('file_shares')->where('id', $locked->id)->increment('access_count');
            DB::table('file_share_events')->insert([
                'tenant_id' => $locked->tenant_id, 'share_id' => $locked->id, 'file_id' => $locked->file_id,
                'actor_id' => null, 'event' => 'share.accessed',
                'ip_hash' => hash('sha256', (string) $request->ip()),
                'context' => json_encode(['scope' => $requiredScope]), 'created_at' => now(),
            ]);
        });
    }

    private function assertSharePassword(object $share, Request $request): void
    {
        if ($share->password_hash !== null) {
            abort_unless(
                $request->isMethod('POST')
                    && is_string($request->input('password'))
                    && Hash::check($request->input('password'), $share->password_hash),
                403
            );
        }
    }

    private function folderGrantAllows(File $file, Request $request, string $permission): bool
    {
        if ($file->folder_id === null) {
            return true;
        }
        $folder = DB::table('file_folders')->where('tenant_id', $file->tenant_id)
            ->where('id', $file->folder_id)->first();
        return $folder !== null && $this->folderGrantAllowsFolder($folder, $request, $permission);
    }
    private function folderGrantAllowsFolder(object $folder, Request $request, string $permission): bool
    {
        $cursor = $folder;
        $visited = [];
        while ($cursor !== null) {
            $folderId = (int) $cursor->id;
            if (isset($visited[$folderId])) {
                return false;
            }
            $visited[$folderId] = true;
            if ((bool) $cursor->acl_enabled) {
                $granted = DB::table('file_folder_permissions')->where('tenant_id', $folder->tenant_id)
                    ->where('folder_id', $folderId)->where('user_id', $request->user()->id)
                    ->where('permission_slug', $permission)->exists();
                if (!$granted) {
                    return false;
                }
            }
            if ($cursor->parent_id === null) {
                return true;
            }
            $cursor = DB::table('file_folders')->where('tenant_id', $folder->tenant_id)
                ->where('id', $cursor->parent_id)->first();
            if ($cursor === null) {
                return false;
            }
        }
        return true;
    }

            $visited[$folderId] = true;
            if ((bool) $cursor->acl_enabled) {
                $granted = DB::table('file_folder_permissions')->where('tenant_id', $folder->tenant_id)
                    ->where('folder_id', $folderId)->where('user_id', $request->user()->id)
                    ->where('permission_slug', $permission)->exists();
                if (!$granted) {
                    return false;
                }
            }
            if ($cursor->parent_id === null) {
                return true;
            }
            $cursor = DB::table('file_folders')->where('tenant_id', $folder->tenant_id)
                ->where('id', $cursor->parent_id)->first();
            if ($cursor === null) {
                return false;
            }
        }
        return true;
    }

    private function assertFolderGrant(File $file, Request $request, string $permission): void
    {
        abort_unless($this->folderGrantAllows($file, $request, $permission), 403, 'Folder access does not grant this operation.');
    }

    private function tenant(Request $request, string $permission): int|string
    {
        $user = $request->user();
        abort_unless($user, 401);
        $tenant = arna_tenant_id();
        abort_unless($tenant, 403);
        $this->authorization->requirePermission(user: $user, permissionSlug: $permission, tenantId: $tenant);
        return $tenant;
    }

    private function audit(int|string $tenant, Request $request, string $event, ?array $old = null, ?array $new = null, ?int $fileId = null, ?int $shareId = null): void
    {
        DB::table('file_share_events')->insert([
            'tenant_id' => $tenant, 'share_id' => $shareId, 'file_id' => $fileId,
            'actor_id' => $request->user()?->id, 'event' => $event,
            'ip_hash' => hash('sha256', (string) $request->ip()),
            'context' => json_encode(['old' => $old, 'new' => $new]), 'created_at' => now(),
        ]);
    }
}
