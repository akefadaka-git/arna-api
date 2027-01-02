<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Domains\Documents\Services\PleskDocumentExtractionAdapter;
use MaaleArna\Arna\Core\Domains\FileManagement\Models\File;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class BrowserOcrControllerTest extends TestCase
{
    use RefreshDatabase;

    private function actor(Tenant $tenant): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $user->tenants()->attach($tenant->id);
        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'file.view'],
            [
                'name_am' => 'ፋይል ይመልከቱ',
                'name_en' => 'View files',
                'description_am' => 'ፋይሎችን ይመልከቱ።',
                'description_en' => 'View tenant files.',
                'category' => 'files',
                'scope' => 'tenant',
                'tenant_id' => null,
                'application_id' => null,
                'is_active' => true,
            ],
        );
        $role = Role::create([
            'name_am' => 'OCR feature fixture',
            'name_en' => 'OCR feature fixture',
            'slug' => 'ocr_feature_' . $user->id,
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);

        return $user;
    }

    private function sourceFile(Tenant $tenant, User $user, string $path = 'tenant/source.pdf'): File
    {
        Storage::disk('local')->put($path, "%PDF-1.4\nARNA OCR fixture\n%%EOF");
        return File::query()->create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'original_name' => 'source.pdf',
            'name' => basename($path),
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size' => Storage::disk('local')->size($path),
            'path' => $path,
            'disk' => 'local',
            'version' => 1,
            'status' => 'draft',
            'is_public' => false,
        ]);
    }

    private function result(array $source): array
    {
        return [
            'schema' => 'arna.document-extraction.v1',
            'source' => $source,
            'text' => 'ARNA OCR fixture',
            'pages' => [['page' => 1, 'text' => 'ARNA OCR fixture', 'confidence' => 0.98]],
            'languages' => ['amh', 'eng'],
            'engine' => 'tesseract.js@7.0.0',
        ];
    }

    #[Test]
    public function it_rejects_a_file_from_another_tenant_before_issuing_a_handoff(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $actor = $this->actor($tenant);
        $file = $this->sourceFile($otherTenant, $actor);

        $this->actingAs($actor, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson("/api/ai/documents/{$file->id}/ocr/handoff")
            ->assertNotFound();
    }

    #[Test]
    public function private_source_requires_the_user_bound_handoff_token(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = $this->actor($tenant);
        $file = $this->sourceFile($tenant, $actor);
        $this->mock(PleskDocumentExtractionAdapter::class)->shouldNotReceive('extract');

        $handoff = $this->actingAs($actor, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson("/api/ai/documents/{$file->id}/ocr/handoff")
            ->assertCreated()
            ->json('data');

        $this->withHeader('X-ARNA-OCR-Handoff', 'invalid-token')
            ->get("/api/ai/documents/{$file->id}/ocr/source")
            ->assertForbidden();

        $this->withHeader('X-ARNA-OCR-Handoff', $handoff['handoff_token'])
            ->get("/api/ai/documents/{$file->id}/ocr/source")
            ->assertOk()
            ->assertHeader('Cache-Control', 'private, no-store, max-age=0');
    }

    #[Test]
    public function it_accepts_a_valid_result_once_and_rejects_replay(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = $this->actor($tenant);
        $file = $this->sourceFile($tenant, $actor);

        $handoff = $this->actingAs($actor, 'sanctum')
            ->withHeader('X-Tenant-ID', (string) $tenant->id)
            ->postJson("/api/ai/documents/{$file->id}/ocr/handoff")
            ->assertCreated()
            ->json('data');

        $payload = ['handoff_token' => $handoff['handoff_token'], 'result' => $this->result($handoff['source'])];
        $this->postJson("/api/ai/documents/{$file->id}/ocr/results", $payload)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.mode', 'browser_ocr');

        $this->postJson("/api/ai/documents/{$file->id}/ocr/results", $payload)
            ->assertUnprocessable();
    }
}
