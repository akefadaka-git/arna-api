<?php

declare(strict_types=1);

namespace Tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareholderRegisterEvidenceDecision;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\ShareholderRegisterEvidenceService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ShareholderRegisterEvidencePersistenceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function source_provenance_is_persisted_and_requires_a_distinct_verifier(): void
    {
        $tenant = Tenant::factory()->create();
        $submitter = $this->tenantActor($tenant, 'shareholder.register_evidence.submit');
        // Give this fixture both capabilities so the policy's actor-separation
        // rule, rather than the permission gate, is what rejects self-review.
        $this->grantPermission($submitter, 'shareholder.register_evidence.verify');
        $verifier = $this->tenantActor($tenant, 'shareholder.register_evidence.verify');
        $service = app(ShareholderRegisterEvidenceService::class);

        $evidence = $service->submit($this->validEvidence(), $submitter, (int) $tenant->id);

        self::assertSame('pending_verification', $evidence->status);
        self::assertSame(1, $evidence->version);
        self::assertSame(1, $evidence->decisions->count());
        self::assertDatabaseHas('shareholder_register_evidence', [
            'id' => $evidence->id,
            'tenant_id' => $tenant->id,
            'source_reference' => 'BOARD-REGISTER-2026-001',
            'source_sha256' => str_repeat('a', 64),
        ]);

        try {
            $service->decide((int) $evidence->id, $submitter, (int) $tenant->id, 1, 'verify', 'I checked this myself.');
            self::fail('The submitter must not verify their own evidence.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('submitter_cannot_verify_own_evidence', $exception->getMessage());
        }

        $verified = $service->decide(
            (int) $evidence->id,
            $verifier,
            (int) $tenant->id,
            1,
            'verify',
            'Compared the referenced source and digest against the received record.',
        );

        self::assertSame('verified', $verified->status);
        self::assertSame(2, $verified->version);
        self::assertSame([1, 2], $verified->decisions->pluck('sequence')->all());
        self::assertSame([$submitter->id, $verifier->id], $verified->decisions->pluck('actor_user_id')->all());
        self::assertDatabaseHas('audit_logs', [
            'tenant_id' => $tenant->id,
            'action' => 'shareholder.register_evidence.verified',
            'resource_id' => (string) $evidence->id,
        ]);
        self::assertDatabaseCount('shareholders', 0);
        self::assertDatabaseCount('share_holdings', 0);
        self::assertDatabaseCount('share_holding_entries', 0);
    }

    #[Test]
    public function a_document_reference_requires_a_sha256_digest(): void
    {
        $tenant = Tenant::factory()->create();
        $submitter = $this->tenantActor($tenant, 'shareholder.register_evidence.submit');
        $input = $this->validEvidence();
        unset($input['source_sha256']);

        try {
            app(ShareholderRegisterEvidenceService::class)->submit($input, $submitter, (int) $tenant->id);
            self::fail('A referenced document must have a SHA-256 digest.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('document_digest_required', $exception->getMessage());
        }

        self::assertDatabaseCount('shareholder_register_evidence', 0);
    }

    #[Test]
    public function stale_versions_and_cross_tenant_reads_fail_closed(): void
    {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();
        $submitter = $this->tenantActor($tenant, 'shareholder.register_evidence.submit');
        $verifier = $this->tenantActor($tenant, 'shareholder.register_evidence.verify');
        $otherVerifier = $this->tenantActor($otherTenant, 'shareholder.register_evidence.verify');
        $service = app(ShareholderRegisterEvidenceService::class);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);
        $evidence = $service->submit($this->validEvidence(), $submitter, (int) $tenant->id);

        app(TenantContextService::class)->setTenantById((int) $otherTenant->id);
        try {
            $service->decide((int) $evidence->id, $otherVerifier, (int) $otherTenant->id, 1, 'verify', 'Cross-tenant attempt.');
            self::fail('Evidence must not be visible across tenants.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('not found in this tenant', $exception->getMessage());
        }

        app(TenantContextService::class)->setTenantById((int) $tenant->id);
        $service->decide((int) $evidence->id, $verifier, (int) $tenant->id, 1, 'reject', 'Source reference is incomplete.');
        try {
            $service->decide((int) $evidence->id, $verifier, (int) $tenant->id, 1, 'verify', 'Stale decision.');
            self::fail('A stale expected version must be rejected.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('changed', $exception->getMessage());
        }

        self::assertDatabaseCount('shareholder_register_evidence_decisions', 2);
    }

    #[Test]
    public function provenance_and_decision_history_are_immutable(): void
    {
        $tenant = Tenant::factory()->create();
        $submitter = $this->tenantActor($tenant, 'shareholder.register_evidence.submit');
        $evidence = app(ShareholderRegisterEvidenceService::class)->submit(
            $this->validEvidence(),
            $submitter,
            (int) $tenant->id,
        );

        try {
            $evidence->issuer_name = 'Changed issuer';
            $evidence->save();
            self::fail('Evidence provenance must not be mutable.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('provenance is immutable', $exception->getMessage());
        }

        $decision = ShareholderRegisterEvidenceDecision::query()->firstOrFail();
        $this->expectException(\LogicException::class);
        $decision->note = 'Tampered decision';
        $decision->save();
    }

    private function grantPermission(User $actor, string $permissionSlug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $permissionSlug],
            [
                'name_am' => $permissionSlug,
                'name_en' => $permissionSlug,
                'description_am' => $permissionSlug,
                'description_en' => $permissionSlug,
                'category' => 'shareholder_register',
                'scope' => 'tenant',
                'tenant_id' => null,
                'application_id' => null,
                'is_active' => true,
                'is_system' => false,
            ],
        );
        $actor->permissions()->syncWithoutDetaching([$permission->id => [
            'assigned_at' => now(),
            'assigned_by' => $actor->id,
        ]]);

        $tenantId = DB::table('tenant_memberships')
            ->where('user_id', $actor->id)
            ->where('status', 'active')
            ->value('tenant_id');

        if ($tenantId !== null) {
            DB::table('scoped_permission_assignments')->insertOrIgnore([
                'tenant_id' => (int) $tenantId,
                'subject_type' => 'user',
                'subject_id' => $actor->id,
                'permission_id' => $permission->id,
                'scope_type' => 'tenant',
                'status' => 'active',
                'assigned_at' => now(),
                'assigned_by' => $actor->id,
                'reason' => 'Shareholder register evidence test fixture',
                'valid_from' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function tenantActor(Tenant $tenant, string $permissionSlug): User
    {
        $actor = User::factory()->create(['is_active' => true]);
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $actor->id,
            'status' => 'active',
            'joined_at' => now(),
            'settings' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->grantPermission($actor, $permissionSlug);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);

        return $actor;
    }

    /** @return array<string,mixed> */
    private function validEvidence(): array
    {
        return [
            'evidence_type' => 'official_register_extract',
            'source_reference' => 'BOARD-REGISTER-2026-001',
            'issuer_name' => 'Maale Arna Share Company',
            'source_document_reference' => 'documents:shareholder-register:001',
            'source_sha256' => str_repeat('a', 64),
            'source_page_reference' => 'pages 1-4',
            'source_record_date' => '2026-11-30',
            'received_at' => '2026-12-01 08:30:00',
        ];
    }
}
