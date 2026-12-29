<?php

declare(strict_types=1);

namespace Tests\Feature;

use ReflectionMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Files\Models\File;
use MaaleArna\Arna\Core\Domains\FileManagement\Services\FileService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Exceptions\FileException;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use App\Http\Controllers\FileWorkspaceController;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class FileSecurityTest extends TestCase
{
    use RefreshDatabase;
    use WithFaker;

    private FileService $fileService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fileService = app(FileService::class);
        Storage::fake('local');
        config()->set('arna.tenant.isolation_enabled', true);
        config()->set('arna.files.allowed_extensions', ['pdf', 'jpg', 'png']);
    }

    /**
     * Grant a shared tenant permission to a user through the canonical scoped ledger.
     */
    private function givePermission(User $user, string $permissionSlug, Tenant $tenant): void
    {
        $permission = Permission::firstOrCreate(
            ['slug' => $permissionSlug],
            ['name' => $permissionSlug, 'scope' => 'tenant', 'tenant_id' => null]
        );
        $this->grantTenantScopedPermission($user, $tenant, $permission, 'File security test scoped permission fixture');
    }

    /**
     * Create a user attached to a tenant with the given permissions.
     *
     * @return array{user: User, tenant: Tenant}
     */
    private function createUserWithPermissions(array $permissions, ?Tenant $tenant = null): array
    {
        $tenant = $tenant ?? Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id, ['status' => 'active']);
        // FileService delegates tenant-scoped authorization to the trusted
        // tenant context; direct service tests must establish that context
        // rather than passing an arbitrary tenant ID as authority.
        app(TenantContextService::class)->setTenantById((int) $tenant->id);
        foreach ($permissions as $perm) {
            $this->givePermission($user, $perm, $tenant);
        }
        return ['user' => $user, 'tenant' => $tenant];
    }

    /**
     * Assert that a FileException with the given HTTP status code is thrown.
     */
    private function assertFileException(int $httpStatusCode, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected FileException was not thrown.');
        } catch (FileException $e) {
            $this->assertEquals($httpStatusCode, $e->getHttpStatusCode(), 'Incorrect HTTP status code.');
        }
    }

    // ------------------------------------------------------------------
    // Path Traversal & Tenant Membership (baseline)
    // ------------------------------------------------------------------

    #[Test]
    public function path_traversal_sanitization_removes_dangerous_sequences(): void
    {
        $reflection = new ReflectionMethod($this->fileService, 'buildPath');
        $reflection->setAccessible(true);
        $safePath = $reflection->invoke($this->fileService, '../../etc/passwd', 42, 'file.pdf');
        $this->assertStringNotContainsString('..', $safePath);
        $this->assertStringStartsWith('etc/passwd/tenant_42/', $safePath);
    }

    #[Test]
    public function tenant_membership_check_works(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id);
        $this->assertTrue($user->tenants()->where('tenant_id', $tenant->id)->exists());
    }

    // ------------------------------------------------------------------
    // Upload Tests
    // ------------------------------------------------------------------

    #[Test]
    public function user_can_upload_file_within_their_tenant(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload']);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('document.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'test',
            tenantId: $tenant->id,
            user: $user
        );

        $this->assertInstanceOf(File::class, $file);
        $this->assertEquals($tenant->id, $file->tenant_id);
        $this->assertEquals($user->id, $file->user_id);
        $this->assertTrue(Storage::disk('local')->exists($file->path));
    }

    #[Test]
    public function user_cannot_upload_file_in_another_tenant(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenantA->id);
        $this->givePermission($user, 'file.upload', $tenantA);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('document.pdf', 100, 'application/pdf');
        $this->assertFileException(403, function () use ($uploadedFile, $user, $tenantB) {
            $this->fileService->upload(
                uploadedFile: $uploadedFile,
                fileName: 'test',
                tenantId: $tenantB->id,
                user: $user
            );
        });
    }

    #[Test]
    public function user_without_upload_permission_cannot_upload(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions([]);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('document.pdf', 100, 'application/pdf');
        $this->assertFileException(403, function () use ($uploadedFile, $user, $tenant) {
            $this->fileService->upload(
                uploadedFile: $uploadedFile,
                fileName: 'test',
                tenantId: $tenant->id,
                user: $user
            );
        });
    }

    #[Test]
    public function multipart_upload_normalizes_public_visibility_to_a_boolean(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload']);
        $this->actingAs($user, 'sanctum');
        $headers = ['X-Tenant-ID' => (string) $tenant->id];

        $public = $this->post('/api/files/upload', [
            'file' => UploadedFile::fake()->create('public-visibility.pdf', 10, 'application/pdf'),
            'name' => 'Public visibility',
            'is_public' => '1',
        ], $headers);
        $public->assertCreated()->assertJsonPath('data.is_public', true);

        $private = $this->post('/api/files/upload', [
            'file' => UploadedFile::fake()->create('private-visibility.pdf', 10, 'application/pdf'),
            'name' => 'Private visibility',
            'is_public' => '0',
        ], $headers);
        $private->assertCreated()->assertJsonPath('data.is_public', false);

        $defaultPrivate = $this->post('/api/files/upload', [
            'file' => UploadedFile::fake()->create('default-private.pdf', 10, 'application/pdf'),
            'name' => 'Default private',
        ], $headers);
        $defaultPrivate->assertCreated()->assertJsonPath('data.is_public', false);
    }

    #[Test]
    public function authorized_user_can_download_private_file_through_http_route(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions([
            'file.upload', 'file.view', 'file.download',
        ]);
        $this->actingAs($user, 'sanctum');
        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('download-contract.pdf', 10, 'application/pdf'),
            tenantId: $tenant->id,
            user: $user
        );
        Storage::disk('local')->put($file->path, 'ARNA Files download response contract');
        $response = $this->get('/api/files/' . $file->id . '/download', [
            'X-Tenant-ID' => (string) $tenant->id,
        ]);

        $response->assertOk();
        $this->assertSame('ARNA Files download response contract', $response->getContent());
    }

    // ------------------------------------------------------------------
    // Delete Tests
    // ------------------------------------------------------------------

    #[Test]
    public function user_can_delete_their_own_file_within_tenant(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload', 'file.delete']);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('delete.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'delete',
            tenantId: $tenant->id,
            user: $user
        );

        $this->assertTrue($this->fileService->delete($file, $user));
        $this->assertSoftDeleted('files', ['id' => $file->id]);
    }

    #[Test]
    public function user_cannot_delete_file_from_another_tenant(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $userA = $this->createUserWithPermissions(['file.upload', 'file.delete'], $tenantA)['user'];
        $userB = $this->createUserWithPermissions(['file.upload', 'file.delete'], $tenantB)['user'];

        app(TenantContextService::class)->setTenantById((int) $tenantA->id);
        $this->actingAs($userA, 'sanctum');
        $uploadedFile = UploadedFile::fake()->create('delete.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'delete',
            tenantId: $tenantA->id,
            user: $userA
        );

        app(TenantContextService::class)->setTenantById((int) $tenantB->id);
        $this->actingAs($userB, 'sanctum');
        $this->assertFileException(403, function () use ($file, $userB) {
            $this->fileService->delete($file, $userB);
        });
    }

    #[Test]
    public function user_without_delete_permission_cannot_delete(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload']);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('delete.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'delete',
            tenantId: $tenant->id,
            user: $user
        );

        $this->assertFileException(403, function () use ($file, $user) {
            $this->fileService->delete($file, $user);
        });
    }

    #[Test]
    public function file_delete_permission_cannot_permanently_delete_a_file(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload', 'file.delete']);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('permanent-denied.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'permanent-denied',
            tenantId: $tenant->id,
            user: $user
        );

        $this->assertTrue(Storage::disk('local')->exists($file->path));
        $this->assertFileException(403, function () use ($file, $user) {
            $this->fileService->forceDelete($file, $user);
        });
        $this->assertDatabaseHas('files', ['id' => $file->id]);
        $this->assertTrue(Storage::disk('local')->exists($file->path));
    }

    #[Test]
    public function file_force_delete_permission_can_permanently_delete_a_file_within_tenant(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload', 'file.force_delete']);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('permanent-allowed.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'permanent-allowed',
            tenantId: $tenant->id,
            user: $user
        );
        $path = $file->path;

        $this->assertTrue($this->fileService->forceDelete($file, $user));
        $this->assertDatabaseMissing('files', ['id' => $file->id]);
        $this->assertFalse(Storage::disk('local')->exists($path));
    }

    #[Test]
    public function file_force_delete_permission_does_not_allow_cross_tenant_permanent_deletion(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $owner = $this->createUserWithPermissions(['file.upload'], $tenantA)['user'];
        $otherTenantUser = $this->createUserWithPermissions(['file.upload', 'file.force_delete'], $tenantB)['user'];

        app(TenantContextService::class)->setTenantById((int) $tenantA->id);
        $this->actingAs($owner, 'sanctum');
        $uploadedFile = UploadedFile::fake()->create('cross-tenant.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'cross-tenant',
            tenantId: $tenantA->id,
            user: $owner
        );
        $path = $file->path;

        app(TenantContextService::class)->setTenantById((int) $tenantB->id);
        $this->actingAs($otherTenantUser, 'sanctum');
        $this->assertFileException(403, function () use ($file, $otherTenantUser) {
            $this->fileService->forceDelete($file, $otherTenantUser);
        });
        $this->assertDatabaseHas('files', ['id' => $file->id]);
        $this->assertTrue(Storage::disk('local')->exists($path));
    }

    // ------------------------------------------------------------------
    // Update / Versioning Tests
    // ------------------------------------------------------------------

    // ------------------------------------------------------------------
    // Update / Versioning Tests
    // ------------------------------------------------------------------

    #[Test]
    public function user_can_update_file_metadata_within_tenant(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload', 'file.update']);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('meta.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'meta',
            tenantId: $tenant->id,
            user: $user
        );

        $updated = $this->fileService->update($file, ['metadata' => ['description' => 'Updated']], user: $user);
        $this->assertEquals(['description' => 'Updated'], $updated->metadata);
    }

    #[Test]
    public function user_cannot_update_file_from_another_tenant(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $userA = $this->createUserWithPermissions(['file.upload', 'file.update'], $tenantA)['user'];
        $userB = $this->createUserWithPermissions(['file.upload', 'file.update'], $tenantB)['user'];

        app(TenantContextService::class)->setTenantById((int) $tenantA->id);
        $this->actingAs($userA, 'sanctum');
        $uploadedFile = UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'doc',
            tenantId: $tenantA->id,
            user: $userA
        );

        app(TenantContextService::class)->setTenantById((int) $tenantB->id);
        $this->actingAs($userB, 'sanctum');
        $this->assertFileException(403, function () use ($file, $userB) {
            $this->fileService->update($file, ['metadata' => ['x' => 1]], user: $userB);
        });
    }

    #[Test]
    public function user_without_update_permission_cannot_update(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload']);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'doc',
            tenantId: $tenant->id,
            user: $user
        );

        $this->assertFileException(403, function () use ($file, $user) {
            $this->fileService->update($file, ['metadata' => ['x' => 1]], user: $user);
        });
    }

    #[Test]
    public function file_versioning_prevents_unauthorized_access(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload', 'file.update', 'file.view']);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('v1.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'version',
            tenantId: $tenant->id,
            user: $user,
            metadata: ['version' => 1]
        );

        $newFile = UploadedFile::fake()->create('v2.pdf', 120, 'application/pdf');
        $updated = $this->fileService->update(
            file: $file,
            data: ['metadata' => ['version' => 2]],
            newFile: $newFile,
            user: $user
        );

        $this->assertNotEquals($file->id, $updated->id);
        $this->assertEquals(2, $updated->version);
        $this->assertEquals($file->id, $updated->parent_file_id);
        $this->assertSame(dirname($file->path), dirname($updated->path));

        $thirdFile = UploadedFile::fake()->create('v3.pdf', 140, 'application/pdf');
        $thirdVersion = $this->fileService->update(
            file: $updated,
            data: ['metadata' => ['version' => 3]],
            newFile: $thirdFile,
            user: $user
        );

        $history = $this->fileService->getVersionHistory($thirdVersion->id);
        $this->assertCount(3, $history);
        $this->assertSame([1, 2, 3], $history->pluck('version')->all());
        $this->assertSame($thirdVersion->id, $this->fileService->getLatestVersion($file->id)?->id);
        $this->assertSame(dirname($file->path), dirname($thirdVersion->path));
    }

    // ------------------------------------------------------------------
    // View / Find Tests
    // ------------------------------------------------------------------

    #[Test]
    public function user_can_view_file_metadata_within_tenant(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload', 'file.view']);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('meta.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'meta',
            tenantId: $tenant->id,
            user: $user,
            metadata: ['description' => 'Test file']
        );

        $found = $this->fileService->find($file->id);
        $this->assertInstanceOf(File::class, $found);
        $this->assertEquals($file->id, $found->id);
        $this->assertEquals(['description' => 'Test file'], $found->metadata);
    }

    #[Test]
    public function user_cannot_view_metadata_of_file_from_another_tenant(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $userA = $this->createUserWithPermissions(['file.upload', 'file.view'], $tenantA)['user'];
        $userB = $this->createUserWithPermissions(['file.upload', 'file.view'], $tenantB)['user'];

        app(TenantContextService::class)->setTenantById((int) $tenantA->id);
        $this->actingAs($userA, 'sanctum');
        $uploadedFile = UploadedFile::fake()->create('meta.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'meta',
            tenantId: $tenantA->id,
            user: $userA
        );

        app(TenantContextService::class)->setTenantById((int) $tenantB->id);
        $this->actingAs($userB, 'sanctum');
        $this->assertFileException(403, function () use ($file) {
            $this->fileService->find($file->id);
        });
    }

    #[Test]
    public function user_without_view_permission_cannot_find_file(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload']);
        $this->actingAs($user, 'sanctum');

        $uploadedFile = UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf');
        $file = $this->fileService->upload(
            uploadedFile: $uploadedFile,
            fileName: 'doc',
            tenantId: $tenant->id,
            user: $user
        );

        $this->assertFileException(403, function () use ($file) {
            $this->fileService->find($file->id);
        });
    }

    // ------------------------------------------------------------------
    // Download Authorization Tests (Reflection-based, no streaming)
    // ------------------------------------------------------------------

    #[Test]
    public function download_authorization_requires_authentication_for_private_file(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id);
        $file = File::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'is_public' => false,
            'original_name' => 'private.pdf',
            'name' => 'private.pdf',
            'size' => 100,
            'path' => 'tenant_' . $tenant->id . '/private.pdf',
            'disk' => 'local',
            'status' => 'published',
            'version' => 1,
        ]);

        $reflection = new ReflectionMethod($this->fileService, 'authorizeAction');
        $reflection->setAccessible(true);

        $this->assertFileException(401, function () use ($reflection, $file) {
            $reflection->invoke($this->fileService, 'file.download', $file, null);
        });
    }

    #[Test]
    public function download_authorization_requires_tenant_membership(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenantA->id);
        $this->givePermission($user, 'file.download', $tenantA);
        $file = File::create([
            'tenant_id' => $tenantB->id,
            'user_id' => $user->id,
            'is_public' => false,
            'original_name' => 'file.pdf',
            'name' => 'file.pdf',
            'size' => 100,
            'path' => 'tenant_' . $tenantB->id . '/file.pdf',
            'disk' => 'local',
            'status' => 'published',
            'version' => 1,
        ]);

        $reflection = new ReflectionMethod($this->fileService, 'authorizeAction');
        $reflection->setAccessible(true);

        $this->assertFileException(403, function () use ($reflection, $file, $user) {
            $reflection->invoke($this->fileService, 'file.download', $file, $user);
        });
    }

    #[Test]
    public function download_authorization_requires_permission(): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach($tenant->id);
        // User does NOT have 'file.download' permission
        $file = File::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'is_public' => false,
            'original_name' => 'file.pdf',
            'name' => 'file.pdf',
            'size' => 100,
            'path' => 'tenant_' . $tenant->id . '/file.pdf',
            'disk' => 'local',
            'status' => 'published',
            'version' => 1,
        ]);

        $reflection = new ReflectionMethod($this->fileService, 'authorizeAction');
        $reflection->setAccessible(true);

        $this->assertFileException(403, function () use ($reflection, $file, $user) {
            $reflection->invoke($this->fileService, 'file.download', $file, $user);
        });
    }

    #[Test]
    public function tenant_file_listing_supports_search_and_real_pagination(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload', 'file.view']);
        $this->actingAs($user, 'sanctum');

        foreach (['invoice-january.pdf', 'invoice-february.pdf', 'minutes.pdf'] as $name) {
            $this->fileService->upload(
                uploadedFile: UploadedFile::fake()->create($name, 10, 'application/pdf'),
                tenantId: $tenant->id,
                user: $user
            );
        }

        $page = $this->fileService->paginateFilesForTenant($tenant->id, [
            'search' => 'invoice',
            'per_page' => 1,
            'order_by' => 'original_name',
            'order_direction' => 'asc',
        ]);

        $this->assertSame(2, $page->total());
        $this->assertSame(1, $page->perPage());
        $this->assertSame(2, $page->lastPage());
        $this->assertSame('invoice-february.pdf', $page->items()[0]->original_name);
    }

    #[Test]
    public function recycle_bin_is_tenant_scoped_and_restore_uses_its_own_permission(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions([
            'file.upload', 'file.view', 'file.delete', 'file.restore',
        ]);
        $this->actingAs($user, 'sanctum');

        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('recoverable.pdf', 10, 'application/pdf'),
            tenantId: $tenant->id,
            user: $user
        );
        $this->fileService->delete($file, $user);

        $trash = $this->fileService->paginateTrashedFilesForTenant($tenant->id, ['per_page' => 10]);
        $this->assertSame(1, $trash->total());
        $this->assertSame($file->id, $trash->items()[0]->id);

        $restored = $this->fileService->restore($file->id, $user);
        $this->assertNull($restored->deleted_at);
        $this->assertDatabaseHas('files', ['id' => $file->id, 'deleted_at' => null]);
    }

    #[Test]
    public function recycle_bin_rejects_users_without_restore_permission(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload', 'file.view']);
        $this->actingAs($user, 'sanctum');

        $this->assertFileException(403, function () use ($tenant): void {
            $this->fileService->paginateTrashedFilesForTenant($tenant->id);
        });
    }

    #[Test]
    public function file_metadata_rename_preserves_the_stored_binary_path(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload', 'file.update']);
        $this->actingAs($user, 'sanctum');

        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('original.pdf', 10, 'application/pdf'),
            tenantId: $tenant->id,
            user: $user
        );
        $storedPath = $file->path;

        $renamed = $this->fileService->update($file, ['original_name' => 'renamed.pdf'], user: $user);

        $this->assertSame('renamed.pdf', $renamed->original_name);
        $this->assertSame($storedPath, $renamed->path);
        $this->assertTrue(Storage::disk('local')->exists($storedPath));
    }



    #[Test]
    public function tenant_storage_summary_separates_active_and_recoverable_files(): void
    {
        ['user' => $user, 'tenant' => $tenant] = $this->createUserWithPermissions([
            'file.upload', 'file.view', 'file.delete',
        ]);
        $this->actingAs($user, 'sanctum');

        $active = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('active.pdf', 12, 'application/pdf'),
            tenantId: $tenant->id,
            user: $user
        );
        $trashed = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('trashed.pdf', 8, 'application/pdf'),
            tenantId: $tenant->id,
            user: $user
        );
        $this->fileService->delete($trashed, $user);

        $summary = $this->fileService->getStorageSummaryForTenant($tenant->id);

        $this->assertSame(1, $summary['active_files']);
        $this->assertSame(1, $summary['trashed_files']);
        $this->assertSame((int) $active->size, $summary['active_bytes']);
        $this->assertSame((int) $trashed->size, $summary['trashed_bytes']);
        $this->assertSame('application/pdf', $summary['by_mime_type'][0]['mime_type']);
    }



    #[Test]
    public function file_update_permission_is_sufficient_to_upload_a_new_version(): void
    {
        ['user' => $uploader, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload', 'file.view']);
        $this->actingAs($uploader, 'sanctum');
        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('policy-v1.pdf', 20, 'application/pdf'),
            tenantId: $tenant->id,
            user: $uploader
        );

        ['user' => $editor] = $this->createUserWithPermissions(['file.view', 'file.update'], $tenant);
        $this->actingAs($editor, 'sanctum');
        $newVersion = $this->fileService->update(
            file: $file,
            data: [],
            newFile: UploadedFile::fake()->create('policy-v2.pdf', 24, 'application/pdf'),
            user: $editor
        );

        $this->assertSame(2, $newVersion->version);
        $this->assertSame($file->id, $newVersion->parent_file_id);
    }



    #[Test]
    public function restore_permission_is_independent_of_soft_delete_permission(): void
    {
        ['user' => $deleter, 'tenant' => $tenant] = $this->createUserWithPermissions([
            'file.upload', 'file.view', 'file.delete',
        ]);
        $this->actingAs($deleter, 'sanctum');
        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('restore-me.pdf', 12, 'application/pdf'),
            tenantId: $tenant->id,
            user: $deleter
        );
        $this->fileService->delete($file, $deleter);

        ['user' => $restorer] = $this->createUserWithPermissions(['file.view', 'file.restore'], $tenant);
        $this->actingAs($restorer, 'sanctum');
        $restored = $this->fileService->restore($file->id, $restorer);

        $this->assertNull($restored->deleted_at);
    }



    #[Test]
    public function new_file_versions_retain_folder_acl_and_cannot_escape_visibility(): void
    {
        ['user' => $owner, 'tenant' => $tenant] = $this->createUserWithPermissions([
            'file.upload', 'file.view', 'file.update', 'file.download',
        ]);
        $this->actingAs($owner, 'sanctum');

        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('restricted-v1.pdf', 20, 'application/pdf'),
            tenantId: $tenant->id,
            user: $owner
        );
        $folderId = DB::table('file_folders')->insertGetId([
            'tenant_id' => $tenant->id, 'parent_id' => null, 'name' => 'Version ACL',
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $file->folder_id = $folderId;
        $file->save();

        ['user' => $editor] = $this->createUserWithPermissions([
            'file.view', 'file.update', 'file.download',
        ], $tenant);
        DB::table('file_folders')->where('id', $folderId)->update(['acl_enabled' => true]);
        DB::table('file_folder_permissions')->insert([
            'tenant_id' => $tenant->id, 'folder_id' => $folderId, 'user_id' => $editor->id,
            'permission_slug' => 'file.update', 'granted_by' => $owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($editor, 'sanctum');
        $newVersion = $this->fileService->update(
            file: $file,
            newFile: UploadedFile::fake()->create('restricted-v2.pdf', 24, 'application/pdf'),
            user: $editor
        );

        $this->assertSame($folderId, $newVersion->folder_id);
        $this->assertSame($file->id, $newVersion->parent_file_id);
        $this->assertFileException(403, fn () => $this->fileService->find($newVersion->id, user: $editor));
        $this->assertFileException(403, fn () => $this->fileService->download($newVersion, $editor));
    }

    #[Test]
    public function workspace_foreign_keys_reject_cross_tenant_folder_assignments(): void
    {
        ['user' => $owner, 'tenant' => $tenantA] = $this->createUserWithPermissions(['file.upload']);
        $tenantB = Tenant::factory()->create();
        $this->actingAs($owner, 'sanctum');
        $folderId = DB::table('file_folders')->insertGetId([
            'tenant_id' => $tenantA->id, 'parent_id' => null, 'name' => 'Tenant A folder',
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('tenant-bound.pdf', 12, 'application/pdf'),
            tenantId: $tenantA->id,
            user: $owner,
            folderId: $folderId
        );

        try {
            DB::table('files')->where('id', $file->id)->update(['tenant_id' => $tenantB->id]);
            $this->fail('A file must not be reassigned to another tenant while retaining its folder.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame($tenantA->id, (int) DB::table('files')->where('id', $file->id)->value('tenant_id'));
        }
    }

    #[Test]
    public function share_scope_mismatch_does_not_consume_access_quota(): void
    {
        ['user' => $owner, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload']);
        $this->actingAs($owner, 'sanctum');
        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('view-only.pdf', 10, 'application/pdf'),
            tenantId: $tenant->id,
            user: $owner
        );
        $token = str_repeat('a', 64);
        $shareId = DB::table('file_shares')->insertGetId([
            'tenant_id' => $tenant->id, 'file_id' => $file->id, 'created_by' => $owner->id,
            'token_hash' => hash('sha256', $token), 'scope' => 'view',
            'expires_at' => now()->addHour(), 'password_hash' => null,
            'max_accesses' => 1, 'access_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $controller = app(FileWorkspaceController::class);
        try {
            $controller->publicShareDownload(Request::create('/share', 'GET'), $token);
            $this->fail('A view-only share must not permit download.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame(0, (int) DB::table('file_shares')->where('id', $shareId)->value('access_count'));
        $this->assertSame(0, DB::table('file_share_events')->where('share_id', $shareId)->count());
    }

    #[Test]
    public function successful_share_view_consumes_one_access_after_metadata_is_resolved(): void
    {
        ['user' => $owner, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload']);
        $this->actingAs($owner, 'sanctum');
        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('share-view.pdf', 10, 'application/pdf'),
            tenantId: $tenant->id,
            user: $owner
        );
        $token = str_repeat('b', 64);
        $shareId = DB::table('file_shares')->insertGetId([
            'tenant_id' => $tenant->id, 'file_id' => $file->id, 'created_by' => $owner->id,
            'token_hash' => hash('sha256', $token), 'scope' => 'view',
            'expires_at' => now()->addHour(), 'password_hash' => null,
            'max_accesses' => 1, 'access_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = app(FileWorkspaceController::class)->publicShare(
            Request::create('/share', 'GET'),
            $token
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) DB::table('file_shares')->where('id', $shareId)->value('access_count'));
        $this->assertSame(1, DB::table('file_share_events')->where('share_id', $shareId)->count());

        try {
            app(FileWorkspaceController::class)->publicShare(
                Request::create('/share', 'GET'),
                $token
            );
            $this->fail('A share at its access limit must reject further access.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(410, $exception->getStatusCode());
        }
        $this->assertSame(1, (int) DB::table('file_shares')->where('id', $shareId)->value('access_count'));
    }

    #[Test]
    public function password_protected_share_requires_posted_password_and_counts_only_success(): void
    {
        ['user' => $owner, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload']);
        $this->actingAs($owner, 'sanctum');
        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('password-share.pdf', 10, 'application/pdf'),
            tenantId: $tenant->id,
            user: $owner
        );
        $token = str_repeat('c', 64);
        $shareId = DB::table('file_shares')->insertGetId([
            'tenant_id' => $tenant->id, 'file_id' => $file->id, 'created_by' => $owner->id,
            'token_hash' => hash('sha256', $token), 'scope' => 'view',
            'expires_at' => now()->addHour(), 'password_hash' => Hash::make('CorrectPass123'),
            'max_accesses' => 2, 'access_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $controller = app(FileWorkspaceController::class);

        foreach ([
            Request::create('/share', 'GET'),
            Request::create('/share', 'POST', ['password' => 'WrongPass123']),
        ] as $request) {
            try {
                $controller->publicShare($request, $token);
                $this->fail('A protected share must reject missing or incorrect passwords.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertSame(0, (int) DB::table('file_shares')->where('id', $shareId)->value('access_count'));

        $response = $controller->publicShare(
            Request::create('/share', 'POST', ['password' => 'CorrectPass123']),
            $token
        );
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, (int) DB::table('file_shares')->where('id', $shareId)->value('access_count'));
    }

    #[Test]
    public function folder_acl_inherits_through_nested_folder_ancestors(): void
    {
        ['user' => $owner, 'tenant' => $tenant] = $this->createUserWithPermissions([
            'file.upload', 'file.view',
        ]);
        $this->actingAs($owner, 'sanctum');
        $parentId = DB::table('file_folders')->insertGetId([
            'tenant_id' => $tenant->id, 'parent_id' => null, 'name' => 'Restricted parent',
            'acl_enabled' => true, 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $childId = DB::table('file_folders')->insertGetId([
            'tenant_id' => $tenant->id, 'parent_id' => $parentId, 'name' => 'Open child',
            'acl_enabled' => false, 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('nested-restricted.pdf', 10, 'application/pdf'),
            tenantId: $tenant->id,
            user: $owner,
            folderId: $childId
        );
        ['user' => $editor] = $this->createUserWithPermissions(['file.view'], $tenant);

        $this->assertFileException(403, fn () => $this->fileService->find($file->id, user: $editor));

        DB::table('file_folder_permissions')->insert([
            'tenant_id' => $tenant->id, 'folder_id' => $parentId, 'user_id' => $editor->id,
            'permission_slug' => 'file.view', 'granted_by' => $owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame($file->id, $this->fileService->find($file->id, user: $editor)?->id);

        DB::table('file_folders')->where('id', $childId)->update(['acl_enabled' => true]);
        $this->assertFileException(403, fn () => $this->fileService->find($file->id, user: $editor));

        DB::table('file_folder_permissions')->insert([
            'tenant_id' => $tenant->id, 'folder_id' => $childId, 'user_id' => $editor->id,
            'permission_slug' => 'file.view', 'granted_by' => $owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame($file->id, $this->fileService->find($file->id, user: $editor)?->id);
    }

    #[Test]
    public function folder_acl_restricts_file_reads_and_mutations_within_the_same_tenant(): void
    {
        ['user' => $actor, 'tenant' => $tenant] = $this->createUserWithPermissions([
            'file.upload', 'file.view', 'file.update',
        ]);
        ['user' => $grantee] = $this->createUserWithPermissions(['file.view'], $tenant);
        $this->actingAs($actor, 'sanctum');

        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('folder-acl.pdf', 16, 'application/pdf'),
            tenantId: $tenant->id,
            user: $actor
        );
        $folderId = DB::table('file_folders')->insertGetId([
            'tenant_id' => $tenant->id, 'parent_id' => null, 'name' => 'Restricted',
            'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $file->folder_id = $folderId;
        $file->save();
        DB::table('file_folders')->where('id', $folderId)->update(['acl_enabled' => true]);
        DB::table('file_folder_permissions')->insert([
            'tenant_id' => $tenant->id, 'folder_id' => $folderId, 'user_id' => $grantee->id,
            'permission_slug' => 'file.view', 'granted_by' => $actor->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertFileException(403, function () use ($file, $actor): void {
            $this->fileService->find($file->id, user: $actor);
        });
        $this->assertFileException(403, function () use ($file, $actor): void {
            $this->fileService->update($file, ['metadata' => ['blocked' => true]], user: $actor);
        });

        // Revoking the final grant must not turn a restricted folder public.
        DB::table('file_folder_permissions')->where('tenant_id', $tenant->id)
            ->where('folder_id', $folderId)->delete();
        $this->assertFileException(403, function () use ($file, $actor): void {
            $this->fileService->find($file->id, user: $actor);
        });
    }


    #[Test]
    public function file_listing_requires_file_list_in_addition_to_file_view(): void
    {
        ['user' => $reader, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.view']);

        $response = $this->actingAs($reader, 'sanctum')->getJson('/api/files', [
            'X-Tenant-ID' => (string) $tenant->id,
        ]);

        $response->assertForbidden();
    }

    #[Test]
    public function version_creation_cannot_cross_the_active_tenant_context(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $user = User::factory()->create();
        $user->tenants()->attach([$tenantA->id, $tenantB->id]);
        foreach (['file.upload', 'file.view', 'file.update'] as $permission) {
            $this->givePermission($user, $permission, $tenantB);
            $this->givePermission($user, $permission, $tenantA);
        }

        app(TenantContextService::class)->setTenantById((int) $tenantB->id);
        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('tenant-b-original.pdf', 10, 'application/pdf'),
            tenantId: $tenantB->id,
            user: $user
        );

        $response = $this->actingAs($user, 'sanctum')->post(
            '/api/files/' . $file->id . '/versions',
            ['file' => UploadedFile::fake()->create('tenant-b-replacement.pdf', 12, 'application/pdf')],
            ['X-Tenant-ID' => (string) $tenantA->id]
        );

        $response->assertNotFound();
        $this->assertSame(1, DB::table('files')->where('tenant_id', $tenantB->id)->count());
    }

    #[Test]
    public function password_protected_download_share_requires_post_and_counts_only_valid_access(): void
    {
        ['user' => $owner, 'tenant' => $tenant] = $this->createUserWithPermissions(['file.upload']);
        $this->actingAs($owner, 'sanctum');
        $file = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('password-download.pdf', 10, 'application/pdf'),
            tenantId: $tenant->id,
            user: $owner
        );
        Storage::disk($file->disk)->put($file->path, 'secure-download-content');

        $token = str_repeat('d', 64);
        $shareId = DB::table('file_shares')->insertGetId([
            'tenant_id' => $tenant->id, 'file_id' => $file->id, 'created_by' => $owner->id,
            'token_hash' => hash('sha256', $token), 'scope' => 'download',
            'expires_at' => now()->addHour(), 'password_hash' => Hash::make('CorrectPass123'),
            'max_accesses' => 1, 'access_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $controller = app(FileWorkspaceController::class);

        foreach ([
            Request::create('/share/download', 'GET'),
            Request::create('/share/download', 'POST', ['password' => 'WrongPass123']),
        ] as $request) {
            try {
                $controller->publicShareDownload($request, $token);
                $this->fail('A protected download must reject GET and an incorrect password.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertSame(0, (int) DB::table('file_shares')->where('id', $shareId)->value('access_count'));

        $response = $controller->publicShareDownload(
            Request::create('/share/download', 'POST', ['password' => 'CorrectPass123']),
            $token
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('secure-download-content', $response->getContent());
        $this->assertSame(1, (int) DB::table('file_shares')->where('id', $shareId)->value('access_count'));
        $this->assertSame(1, DB::table('file_share_events')->where('share_id', $shareId)->count());
    }


    #[Test]
    public function file_workspace_management_routes_cover_lifecycle_and_reject_cross_tenant_resources(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $permissions = [
            'file.upload', 'file.view', 'file.update', 'file.folder.view', 'file.folder.manage',
            'file.tag.view', 'file.tag.manage', 'file.tag.assign', 'file.favorite', 'file.share',
        ];
        ['user' => $ownerA] = $this->createUserWithPermissions($permissions, $tenantA);
        ['user' => $ownerB] = $this->createUserWithPermissions($permissions, $tenantB);
        app(TenantContextService::class)->setTenantById((int) $tenantA->id);
        $fileA = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('workspace-a.pdf', 12, 'application/pdf'),
            tenantId: $tenantA->id,
            user: $ownerA
        );
        app(TenantContextService::class)->setTenantById((int) $tenantB->id);
        $fileB = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('workspace-b.pdf', 12, 'application/pdf'),
            tenantId: $tenantB->id,
            user: $ownerB
        );
        $headersA = ['X-Tenant-ID' => (string) $tenantA->id];
        $headersB = ['X-Tenant-ID' => (string) $tenantB->id];

        $this->actingAs($ownerA, 'sanctum');
        $root = $this->postJson('/api/files/folders', ['name' => 'Workspace root'], $headersA)
            ->assertCreated()->assertJsonPath('data.name', 'Workspace root');
        $rootId = (int) $root->json('data.id');
        $child = $this->postJson('/api/files/folders', ['name' => 'Workspace child', 'parent_id' => $rootId], $headersA)
            ->assertCreated();
        $childId = (int) $child->json('data.id');

        $this->getJson('/api/files/folders', $headersA)
            ->assertOk()->assertJsonFragment(['id' => $rootId])->assertJsonFragment(['id' => $childId]);
        // Static workspace endpoints must not be consumed by the dynamic /{id} file route.
        $this->getJson('/api/files/tags', $headersA)->assertOk();
        $this->getJson('/api/files/favorites', $headersA)->assertOk();
        $this->putJson('/api/files/folders/' . $rootId . '/move', ['parent_id' => $childId], $headersA)
            ->assertUnprocessable();
        $this->deleteJson('/api/files/folders/' . $rootId, [], $headersA)->assertStatus(409);

        $this->putJson('/api/files/' . $fileA->id . '/folder', ['folder_id' => $childId], $headersA)
            ->assertOk()->assertJsonPath('data.folder_id', $childId);
        $this->deleteJson('/api/files/folders/' . $childId, [], $headersA)->assertStatus(409);
        $this->putJson('/api/files/' . $fileA->id . '/folder', ['folder_id' => null], $headersA)
            ->assertOk()->assertJsonPath('data.folder_id', null);
        $this->deleteJson('/api/files/folders/' . $childId, [], $headersA)->assertOk();
        $this->deleteJson('/api/files/folders/' . $rootId, [], $headersA)->assertOk();

        $tag = $this->postJson('/api/files/tags', ['name' => 'Contract'], $headersA)
            ->assertCreated()->assertJsonPath('data.name', 'Contract');
        $tagId = (int) $tag->json('data.id');
        $this->getJson('/api/files/tags', $headersA)->assertOk()->assertJsonFragment(['id' => $tagId]);
        $this->putJson('/api/files/' . $fileA->id . '/tags', ['tag_ids' => [$tagId]], $headersA)
            ->assertOk()->assertJsonPath('data.tag_ids.0', $tagId);

        $this->putJson('/api/files/' . $fileA->id . '/favorite', [], $headersA)
            ->assertOk()->assertJsonPath('data.favorite', true);
        $this->getJson('/api/files/favorites', $headersA)
            ->assertOk()->assertJsonFragment(['id' => $fileA->id]);
        $this->putJson('/api/files/' . $fileA->id . '/favorite', [], $headersA)
            ->assertOk()->assertJsonPath('data.favorite', false);

        $share = $this->postJson('/api/files/' . $fileA->id . '/shares', [
            'scope' => 'view', 'expires_at' => now()->addDay()->toIso8601String(), 'max_accesses' => 3,
        ], $headersA)->assertCreated();
        $shareId = (int) $share->json('data.id');
        $this->assertNotEmpty($share->json('data.token'));
        $this->getJson('/api/files/' . $fileA->id . '/shares', $headersA)
            ->assertOk()->assertJsonFragment(['id' => $shareId]);
        $this->deleteJson('/api/files/shares/' . $shareId, [], $headersA)->assertOk();
        $this->assertNotNull(DB::table('file_shares')->where('id', $shareId)->value('revoked_at'));

        $shareEvent = DB::table('file_share_events')->where('share_id', $shareId)->whereNotNull('file_id')->first();
        $this->assertNotNull($shareEvent);
        $this->assertSame((int) $tenantA->id, (int) $shareEvent->tenant_id);
        $this->assertSame((int) $fileA->id, (int) $shareEvent->file_id);

        $tagB = $this->actingAs($ownerB, 'sanctum')
            ->postJson('/api/files/tags', ['name' => 'Tenant B only'], $headersB)
            ->assertCreated();
        $tagBId = (int) $tagB->json('data.id');
        $shareB = $this->postJson('/api/files/' . $fileB->id . '/shares', [
            'scope' => 'view', 'expires_at' => now()->addDay()->toIso8601String(),
        ], $headersB)->assertCreated();
        $shareBId = (int) $shareB->json('data.id');
        $folderB = $this->postJson('/api/files/folders', ['name' => 'Tenant B folder'], $headersB)
            ->assertCreated();
        $folderBId = (int) $folderB->json('data.id');

        $this->actingAs($ownerA, 'sanctum');
        $this->putJson('/api/files/' . $fileB->id . '/folder', ['folder_id' => null], $headersA)->assertNotFound();
        $this->putJson('/api/files/' . $fileA->id . '/tags', ['tag_ids' => [$tagBId]], $headersA)->assertUnprocessable();
        $this->deleteJson('/api/files/shares/' . $shareBId, [], $headersA)->assertNotFound();
        $crossTenantRoot = $this->postJson('/api/files/folders', ['name' => 'Cross-tenant move target'], $headersA)
            ->assertCreated();
        $crossTenantRootId = (int) $crossTenantRoot->json('data.id');
        $this->putJson('/api/files/folders/' . $crossTenantRootId . '/move', ['parent_id' => $folderBId], $headersA)
            ->assertUnprocessable();
        $this->putJson('/api/files/folders/' . $crossTenantRootId . '/permissions', [
            'user_id' => $ownerB->id, 'permission_slug' => 'file.view', 'enabled' => true,
        ], $headersA)->assertNotFound();
        $this->assertDatabaseHas('file_shares', ['id' => $shareBId, 'tenant_id' => $tenantB->id, 'revoked_at' => null]);
    }

    #[Test]
    public function share_event_database_guard_rejects_cross_tenant_and_mismatched_file_references(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('The production MySQL migration installs the share-event integrity triggers.');
        }

        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        ['user' => $ownerA] = $this->createUserWithPermissions(['file.upload'], $tenantA);
        ['user' => $ownerB] = $this->createUserWithPermissions(['file.upload'], $tenantB);
        app(TenantContextService::class)->setTenantById((int) $tenantA->id);
        $fileA = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('event-a.pdf', 10, 'application/pdf'),
            tenantId: $tenantA->id,
            user: $ownerA
        );
        app(TenantContextService::class)->setTenantById((int) $tenantB->id);
        $fileB = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('event-b.pdf', 10, 'application/pdf'),
            tenantId: $tenantB->id,
            user: $ownerB
        );
        app(TenantContextService::class)->setTenantById((int) $tenantA->id);
        $otherFileA = $this->fileService->upload(
            uploadedFile: UploadedFile::fake()->create('event-a-other.pdf', 10, 'application/pdf'),
            tenantId: $tenantA->id,
            user: $ownerA
        );
        $shareToken = str_repeat('e', 64);
        $shareId = DB::table('file_shares')->insertGetId([
            'tenant_id' => $tenantA->id, 'file_id' => $fileA->id, 'created_by' => $ownerA->id,
            'token_hash' => hash('sha256', $shareToken), 'scope' => 'view',
            'expires_at' => now()->addHour(), 'password_hash' => null,
            'max_accesses' => null, 'access_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            DB::table('file_share_events')->insert([
                'tenant_id' => $tenantA->id, 'share_id' => $shareId, 'file_id' => $otherFileA->id,
                'actor_id' => $ownerA->id, 'event' => 'share.accessed',
                'ip_hash' => hash('sha256', 'insert-test'), 'context' => json_encode(['scope' => 'view']),
                'created_at' => now(),
            ]);
            $this->fail('The insert guard must reject a share paired with another file.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('share/file mismatch', $exception->getMessage());
        }

        $eventId = DB::table('file_share_events')->insertGetId([
            'tenant_id' => $tenantA->id, 'share_id' => $shareId, 'file_id' => $fileA->id,
            'actor_id' => $ownerA->id, 'event' => 'share.accessed',
            'ip_hash' => hash('sha256', 'update-test'), 'context' => json_encode(['scope' => 'view']),
            'created_at' => now(),
        ]);

        try {
            DB::table('file_share_events')->where('id', $eventId)->update(['tenant_id' => $tenantB->id]);
            $this->fail('The update guard must reject a share moved to another tenant.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('share tenant mismatch', $exception->getMessage());
        }

        try {
            DB::table('file_share_events')->where('id', $eventId)->update(['file_id' => $otherFileA->id]);
            $this->fail('The update guard must reject a share paired with another tenant file.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('share/file mismatch', $exception->getMessage());
        }
    }

}
