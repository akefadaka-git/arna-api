<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Finance\Models\FinanceDocumentLink;
use MaaleArna\Arna\Core\Domains\Finance\Services\FinanceDocumentLinkService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class FinanceDocumentLinkServiceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_links_an_issued_documents_record_idempotently_without_copying_the_binary(): void
    {
        Storage::fake('local');
        [$tenantId, $entityId, $unitId, $actorId, $fileId] = $this->issuer();
        $documentId = $this->issuedDocument($tenantId, $entityId, $unitId, $fileId, $actorId, 1);

        $service = app(FinanceDocumentLinkService::class);
        $link = $service->linkIssuedDocument(
            $tenantId,
            $entityId,
            $documentId,
            'finance',
            'trial_balance',
            'trial-balance:2026-10',
            'reconciliation_evidence',
            $actorId,
            ['period' => '2026-10'],
        );

        $retry = $service->linkIssuedDocument(
            $tenantId,
            $entityId,
            $documentId,
            'finance',
            'trial_balance',
            'trial-balance:2026-10',
            'reconciliation_evidence',
            $actorId,
            ['period' => '2026-10'],
        );

        self::assertSame((int) $link->id, (int) $retry->id);
        self::assertSame($documentId, (int) $link->document_id);
        self::assertDatabaseHas('finance_document_links', [
            'id' => $link->id,
            'tenant_id' => $tenantId,
            'legal_entity_id' => $entityId,
            'document_id' => $documentId,
            'source_domain' => 'finance',
            'source_type' => 'trial_balance',
            'purpose' => 'reconciliation_evidence',
        ]);
        self::assertSame(1, FinanceDocumentLink::query()
            ->where('tenant_id', $tenantId)
            ->where('document_id', $documentId)
            ->count());
        self::assertSame('documents/source.pdf', DB::table('files')->where('id', $fileId)->value('path'));
        self::assertSame([], Storage::disk('local')->allFiles('finance-document-links'));
    }

    #[Test]
    public function it_rejects_documents_from_another_legal_entity_even_within_the_same_tenant(): void
    {
        Storage::fake('local');
        [$tenantId, $entityId, $unitId, $actorId, $fileId] = $this->issuer();
        $otherEntityId = (int) DB::table('legal_entities')->insertGetId([
            'tenant_id' => $tenantId,
            'code' => 'FIN-OTHER',
            'name_en' => 'Other Finance Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherUnitId = (int) DB::table('organization_units')->insertGetId([
            'tenant_id' => $tenantId,
            'legal_entity_id' => $otherEntityId,
            'code' => 'UNIT-OTHER',
            'unit_type' => 'department',
            'name_en' => 'Other Records',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $documentId = $this->issuedDocument($tenantId, $otherEntityId, $otherUnitId, $fileId, $actorId, 2, '02', '02');

        try {
            app(FinanceDocumentLinkService::class)->linkIssuedDocument(
                $tenantId,
                $entityId,
                $documentId,
                'finance',
                'trial_balance',
                'trial-balance:2026-10',
                'reconciliation_evidence',
                $actorId,
            );
            self::fail('A document issued by another legal entity must not be linked.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('document_id', $exception->errors());
        }

        self::assertSame(0, FinanceDocumentLink::query()->where('tenant_id', $tenantId)->count());
    }

    #[Test]
    public function it_rejects_voided_or_revoked_documents(): void
    {
        Storage::fake('local');
        [$tenantId, $entityId, $unitId, $actorId, $fileId] = $this->issuer();
        foreach (['voided', 'revoked'] as $offset => $status) {
            $documentId = $this->issuedDocument(
                $tenantId,
                $entityId,
                $unitId,
                $fileId,
                $actorId,
                3 + $offset,
                '01',
                '01',
                $status,
            );

            try {
                app(FinanceDocumentLinkService::class)->linkIssuedDocument(
                    $tenantId,
                    $entityId,
                    $documentId,
                    'finance',
                    'trial_balance',
                    'trial-balance:2026-10',
                    'reconciliation_evidence',
                    $actorId,
                );
                self::fail('A voided or revoked document must not be linked.');
            } catch (ValidationException) {
                self::assertSame(0, FinanceDocumentLink::query()->where('document_id', $documentId)->count());
            }
        }
    }

    private function issuer(): array
    {
        $tenantId = (int) Tenant::factory()->create(['is_active' => true])->getKey();
        $actorId = (int) User::factory()->create(['is_active' => true])->getKey();
        $entityId = (int) DB::table('legal_entities')->insertGetId([
            'tenant_id' => $tenantId,
            'code' => 'FIN-'.bin2hex(random_bytes(4)),
            'name_en' => 'Finance Link Test Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $unitId = (int) DB::table('organization_units')->insertGetId([
            'tenant_id' => $tenantId,
            'legal_entity_id' => $entityId,
            'code' => 'UNIT-'.bin2hex(random_bytes(4)),
            'unit_type' => 'department',
            'name_en' => 'Records',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Storage::disk('local')->put('documents/source.pdf', 'immutable source bytes');
        $fileId = (int) DB::table('files')->insertGetId([
            'tenant_id' => $tenantId,
            'user_id' => $actorId,
            'original_name' => 'source.pdf',
            'name' => 'source.pdf',
            'size' => strlen('immutable source bytes'),
            'path' => 'documents/source.pdf',
            'disk' => 'local',
            'version' => 1,
            'status' => 'published',
            'is_public' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$tenantId, $entityId, $unitId, $actorId, $fileId];
    }

    private function issuedDocument(
        int $tenantId,
        int $entityId,
        int $unitId,
        int $fileId,
        int $actorId,
        int $sequence,
        string $entityCode = '01',
        string $departmentCode = '01',
        string $status = 'issued',
    ): int {
        if (! DB::table('document_entity_code_assignments')->where('tenant_id', $tenantId)->where('legal_entity_id', $entityId)->exists()) {
            DB::table('document_entity_code_assignments')->insert([
                'tenant_id' => $tenantId,
                'legal_entity_id' => $entityId,
                'entity_code' => $entityCode,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        if (! DB::table('document_department_code_assignments')->where('tenant_id', $tenantId)->where('legal_entity_id', $entityId)->where('organization_unit_id', $unitId)->exists()) {
            DB::table('document_department_code_assignments')->insert([
                'tenant_id' => $tenantId,
                'legal_entity_id' => $entityId,
                'organization_unit_id' => $unitId,
                'entity_code' => $entityCode,
                'department_code' => $departmentCode,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return (int) DB::table('documents')->insertGetId([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'tenant_id' => $tenantId,
            'legal_entity_id' => $entityId,
            'organization_unit_id' => $unitId,
            'entity_code' => $entityCode,
            'department_code' => $departmentCode,
            'document_type_code' => 'RPT',
            'document_type_number' => '08',
            'ec_year' => 2019,
            'sequence_number' => $sequence,
            'canonical_number' => sprintf('ማዓ/%s/%s/08/2019/%04d', $entityCode, $departmentCode, $sequence),
            'replaces_document_id' => null,
            'title' => 'Finance evidence '.$sequence,
            'file_id' => $fileId,
            'file_version' => 1,
            'file_sha256' => hash('sha256', 'immutable source bytes'),
            'status' => $status,
            'request_hash' => hash('sha256', 'finance-link-request-'.$sequence.'-'.bin2hex(random_bytes(4))),
            'idempotency_key' => 'finance-link-test-'.$tenantId.'-'.$sequence.'-'.bin2hex(random_bytes(4)),
            'metadata' => null,
            'issued_by' => $actorId,
            'issued_at' => now(),
            'voided_by' => $status === 'voided' ? $actorId : null,
            'voided_at' => $status === 'voided' ? now() : null,
            'void_reason' => $status === 'voided' ? 'Test voided document' : null,
            'revoked_by' => $status === 'revoked' ? $actorId : null,
            'revoked_at' => $status === 'revoked' ? now() : null,
            'revoke_reason' => $status === 'revoked' ? 'Test revoked document' : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
