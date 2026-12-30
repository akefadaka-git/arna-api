<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Documents\Services\DocumentEvidenceCaptureLifecycle;
use MaaleArna\Arna\Core\Domains\Finance\Models\AccountingPeriod;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalEntry;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalSourceEntityMapping;
use MaaleArna\Arna\Core\Domains\Finance\Models\LedgerAccount;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalEntryService;
use MaaleArna\Arna\Core\Domains\Finance\Services\OpeningBalanceService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Tests\TestCase;

final class FinanceOpeningBalanceIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private int $evidenceFileId = 0;
    private string $evidenceDisk = '';
    private string $evidenceBytes = '';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // Isolate sealed evidence snapshots when rolled-back fixtures reuse IDs.
        $evidenceDisk = 'finance-evidence-test-'.bin2hex(random_bytes(6));
        Storage::fake($evidenceDisk);
        $this->evidenceDisk = $evidenceDisk;
        config(['arna.documents.evidence_disk' => $evidenceDisk]);
    }

    #[Test]
    public function opening_balance_draft_persists_verified_immutable_documents_provenance_without_posting(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->fixture();

        $draft = app(OpeningBalanceService::class)->createDraft(
            (int) $tenant->id,
            (int) $actor->id,
            $this->header($entity, 'ob-idempotency-001'),
            $this->lines($cash, $equity),
            $this->provenance($sourceId),
        );

        $this->assertSame(JournalEntry::DRAFT, $draft->status);
        $this->assertSame('opening_balance', $draft->journal_type->value);
        $this->assertDatabaseHas('journal_opening_balance_provenance', [
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'journal_entry_id' => $draft->id,
            'source_record_type' => 'shareholder',
            'source_reference' => (string) $sourceId,
            'evidence_reference' => 'document_file_versions:'.DB::table('document_file_versions')
                ->where('tenant_id', $tenant->id)->where('file_id', $this->evidenceFileId)->value('id'),
            'evidence_sha256' => hash('sha256', $this->evidenceBytes),
        ]);

        $record = DB::table('journal_opening_balance_provenance')
            ->where('journal_entry_id', $draft->id)->first();
        $this->assertNotNull($record);
        $this->assertSame('linked', DB::table('document_evidence_capture_intents')
            ->where('tenant_id', $tenant->id)->where('id', $record->capture_intent_id)->value('status'));
        $this->assertSame((int) $record->evidence_version_id, (int) DB::table('document_file_versions')
            ->where('tenant_id', $tenant->id)->where('file_id', $this->evidenceFileId)->value('id'));
        $this->assertDatabaseCount('finance_outbox_messages', 0);
    }

    #[Test]
    public function nonexistent_evidence_file_is_rejected_without_creating_a_journal(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->fixture();
        $provenance = $this->provenance($sourceId);
        $provenance['evidence_file_id'] = 99999999;

        try {
            app(OpeningBalanceService::class)->createDraft(
                (int) $tenant->id,
                (int) $actor->id,
                $this->header($entity, 'ob-missing-evidence'),
                $this->lines($cash, $equity),
                $provenance,
            );
            $this->fail('A nonexistent File Management evidence record must be rejected.');
        } catch (UnprocessableEntityHttpException $exception) {
            $this->assertStringContainsString('existing', strtolower($exception->getMessage()));
        }

        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('journal_opening_balance_provenance', 0);
    }

    #[Test]
    public function evidence_file_owned_by_another_tenant_is_rejected(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->fixture();
        $otherTenant = Tenant::factory()->create(['is_active' => true]);
        $otherFileId = $this->createEvidenceFile((int) $otherTenant->id, (int) $actor->id, 'foreign tenant evidence');
        $provenance = $this->provenance($sourceId);
        $provenance['evidence_file_id'] = $otherFileId;

        $this->expectException(UnprocessableEntityHttpException::class);
        app(OpeningBalanceService::class)->createDraft(
            (int) $tenant->id,
            (int) $actor->id,
            $this->header($entity, 'ob-cross-tenant-evidence'),
            $this->lines($cash, $equity),
            $provenance,
        );
    }

    #[Test]
    public function tampered_immutable_evidence_is_quarantined_and_rejected(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->fixture();
        $prepared = app(DocumentEvidenceCaptureLifecycle::class)->prepare(
            (int) $tenant->id,
            $this->evidenceFileId,
            1,
            (int) $actor->id,
        );

        $absolutePath = Storage::disk($this->evidenceDisk)->path($prepared['snapshot']['path']);
        chmod($absolutePath, 0600);
        file_put_contents($absolutePath, 'tampered immutable evidence bytes');

        try {
            app(OpeningBalanceService::class)->createDraft(
                (int) $tenant->id,
                (int) $actor->id,
                $this->header($entity, 'ob-tampered-evidence'),
                $this->lines($cash, $equity),
                $this->provenance($sourceId),
            );
            $this->fail('Tampered immutable evidence must not be accepted.');
        } catch (UnprocessableEntityHttpException $exception) {
            $this->assertStringContainsString('integrity', strtolower($exception->getMessage()));
        }

        $this->assertSame('quarantined', DB::table('document_evidence_capture_intents')
            ->where('id', $prepared['intent_id'])->value('status'));
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('journal_opening_balance_provenance', 0);
    }

    #[Test]
    public function ordinary_manual_workflow_cannot_create_opening_balance_type(): void
    {
        [$tenant, $actor, $entity, $cash, $equity] = $this->fixture();
        $header = $this->header($entity, 'ob-manual-bypass');
        $header['journal_type'] = 'opening_balance';

        try {
            app(JournalEntryService::class)->createDraft(
                (int) $tenant->id,
                (int) $actor->id,
                $header,
                $this->lines($cash, $equity),
            );
            $this->fail('The ordinary journal workflow must reject opening_balance.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('journal_type', $exception->errors());
        }

        $this->assertDatabaseMissing('journal_entries', ['idempotency_key' => 'ob-manual-bypass']);
    }

    #[Test]
    public function opening_balance_posting_requires_provenance_and_explicit_post_action(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->fixture();
        $header = $this->header($entity, 'ob-post-gate');
        $header['source_type'] = 'shareholder';
        $header['source_id'] = (string) $sourceId;
        $draft = app(JournalEntryService::class)->createOpeningBalanceDraft(
            (int) $tenant->id,
            (int) $actor->id,
            $header,
            $this->lines($cash, $equity),
        );

        try {
            app(JournalEntryService::class)->post((int) $tenant->id, (int) $actor->id, (int) $draft->id);
            $this->fail('Opening-balance posting must require persisted provenance.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('provenance', $exception->errors());
        }

        $this->assertSame(JournalEntry::DRAFT, $draft->fresh()->status);
    }

    #[Test]
    public function source_mapping_revocation_after_draft_creation_blocks_posting(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId, $mapping] = $this->fixture();
        $draft = app(OpeningBalanceService::class)->createDraft(
            (int) $tenant->id,
            (int) $actor->id,
            $this->header($entity, 'ob-revoked-mapping'),
            $this->lines($cash, $equity),
            $this->provenance($sourceId),
        );

        $mapping->forceFill([
            'status' => JournalSourceEntityMapping::STATUS_REVOKED,
            'revoked_at' => now(),
            'revocation_reason' => 'Acceptance test revocation',
        ])->save();

        try {
            app(JournalEntryService::class)->post((int) $tenant->id, (int) $actor->id, (int) $draft->id);
            $this->fail('A revoked source mapping must block posting.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source_id', $exception->errors());
        }

        $this->assertSame(JournalEntry::DRAFT, $draft->fresh()->status);
    }

    #[Test]
    public function duplicate_source_import_is_idempotent_only_for_the_same_request(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->fixture();
        $service = app(OpeningBalanceService::class);
        $header = $this->header($entity, 'ob-duplicate-001');
        $lines = $this->lines($cash, $equity);
        $provenance = $this->provenance($sourceId);

        $first = $service->createDraft((int) $tenant->id, (int) $actor->id, $header, $lines, $provenance);
        $replay = $service->createDraft((int) $tenant->id, (int) $actor->id, $header, $lines, $provenance);
        $this->assertSame($first->id, $replay->id);

        $header['journal_number'] = 'OB-DUPLICATE-SECOND';
        $header['idempotency_key'] = 'ob-duplicate-002';
        $this->expectException(ConflictHttpException::class);
        $service->createDraft((int) $tenant->id, (int) $actor->id, $header, $lines, $provenance);
    }

    #[Test]
    public function source_mapping_cannot_be_used_to_import_one_source_into_a_second_entity(): void
    {
        [$tenant, $actor, $entity, , , $sourceId] = $this->fixture();
        [$otherEntity, $otherCash, $otherEquity] = $this->secondEntity($tenant);

        $provenance = $this->provenance($sourceId);
        $this->expectException(ValidationException::class);
        app(OpeningBalanceService::class)->createDraft(
            (int) $tenant->id,
            (int) $actor->id,
            $this->header($otherEntity, 'ob-wrong-entity'),
            $this->lines($otherCash, $otherEquity),
            $provenance,
        );
    }

    #[Test]
    public function revoked_mapping_reassignment_cannot_reimport_source_into_another_entity(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId, $mapping] = $this->fixture();
        $service = app(OpeningBalanceService::class);
        $first = $service->createDraft(
            (int) $tenant->id,
            (int) $actor->id,
            $this->header($entity, 'ob-reassignment-original'),
            $this->lines($cash, $equity),
            $this->provenance($sourceId),
        );
        [$otherEntity, $otherCash, $otherEquity] = $this->secondEntity($tenant);

        // Reproduce the persisted revoke -> reassignment request -> approval
        // state transition performed by SourceLegalEntityMappingService. The
        // mapping remains one row, and the source identity never changes.
        $mapping->forceFill([
            'status' => JournalSourceEntityMapping::STATUS_REVOKED,
            'revoked_at' => now(),
            'revocation_reason' => 'Approved entity reassignment',
        ])->save();
        $mapping->forceFill([
            'legal_entity_id' => $otherEntity->id,
            'status' => JournalSourceEntityMapping::STATUS_PENDING,
            'approved_by' => null,
            'approved_at' => null,
            'revoked_at' => null,
            'approval_reason' => null,
            'revocation_reason' => null,
            'mapping_reason' => 'Reassignment after source ownership review',
        ])->save();
        $mapping->forceFill([
            'status' => JournalSourceEntityMapping::STATUS_APPROVED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ])->save();

        $secondFileId = $this->createEvidenceFile(
            (int) $tenant->id,
            (int) $actor->id,
            'second entity must not duplicate the source opening balance',
        );
        $secondProvenance = $this->provenance($sourceId, $secondFileId);

        try {
            $service->createDraft(
                (int) $tenant->id,
                (int) $actor->id,
                $this->header($otherEntity, 'ob-reassignment-second-import'),
                $this->lines($otherCash, $otherEquity),
                $secondProvenance,
            );
            $this->fail('Reassignment must not permit a second opening-balance import.');
        } catch (ConflictHttpException $exception) {
            $this->assertStringContainsString('already has opening-balance provenance', $exception->getMessage());
        }

        $this->assertSame(JournalEntry::DRAFT, $first->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('journal_opening_balance_provenance', 1);
        $this->assertSame((int) $otherEntity->id, (int) $mapping->fresh()->legal_entity_id);
    }

    #[Test]
    public function mysql_rejects_provenance_update_and_delete(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Append-only trigger acceptance requires MySQL.');
        }

        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->fixture();
        $draft = app(OpeningBalanceService::class)->createDraft(
            (int) $tenant->id,
            (int) $actor->id,
            $this->header($entity, 'ob-immutable-001'),
            $this->lines($cash, $equity),
            $this->provenance($sourceId),
        );

        try {
            DB::table('journal_opening_balance_provenance')
                ->where('journal_entry_id', $draft->id)
                ->update(['evidence_reference' => 'tampered.pdf']);
            $this->fail('MySQL must reject provenance mutation.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('immutable', strtolower($exception->getMessage()));
        }

        try {
            DB::table('journal_opening_balance_provenance')
                ->where('journal_entry_id', $draft->id)
                ->delete();
            $this->fail('MySQL must reject provenance deletion.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('append-only', strtolower($exception->getMessage()));
        }
    }

    #[Test]
    public function approved_evidence_backed_opening_balance_can_be_explicitly_posted(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->fixture();
        $draft = app(OpeningBalanceService::class)->createDraft(
            (int) $tenant->id,
            (int) $actor->id,
            $this->header($entity, 'ob-explicit-post'),
            $this->lines($cash, $equity),
            $this->provenance($sourceId),
        );

        $posted = app(JournalEntryService::class)->post(
            (int) $tenant->id,
            (int) $actor->id,
            (int) $draft->id,
        );

        $this->assertSame(JournalEntry::POSTED, $posted->status);
        $this->assertSame('opening_balance', $posted->journal_type->value);
        $this->assertSame((int) $actor->id, (int) $posted->posted_by);
        $this->assertNotNull($posted->posted_at);
        $this->assertDatabaseHas('journal_entries', [
            'id' => $draft->id,
            'status' => JournalEntry::POSTED,
            'journal_type' => 'opening_balance',
        ]);
    }

    private function fixture(): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create();
        $approver = User::factory()->create();
        $entity = LegalEntity::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'OB-TEST',
            'name_en' => 'Opening Balance Test Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
        ]);
        AccountingPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'code' => '2026-10',
            'starts_on' => '2026-10-01',
            'ends_on' => '2026-10-31',
            'status' => AccountingPeriod::OPEN,
        ]);
        $cash = LedgerAccount::query()->create([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'code' => '1000',
            'name_en' => 'Cash',
            'account_type' => 'asset',
            'normal_balance' => 'debit',
            'is_posting_allowed' => true,
            'status' => 'active',
        ]);
        $equity = LedgerAccount::query()->create([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'code' => '3000',
            'name_en' => 'Opening Equity',
            'account_type' => 'equity',
            'normal_balance' => 'credit',
            'is_posting_allowed' => true,
            'status' => 'active',
        ]);
        $shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Opening Balance Source',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $shareClassId = (int) DB::table('share_classes')->insertGetId([
            'code' => 'OB-SOURCE-CLASS',
            'name_en' => 'Opening balance source class',
            'par_value' => '1.0000',
            'currency' => 'ETB',
            'is_active' => true,
            'is_treasury_eligible' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $holdingId = (int) DB::table('share_holdings')->insertGetId([
            'shareholder_id' => $shareholderId,
            'share_class_id' => $shareClassId,
            'current_quantity' => '1.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $entryId = (int) DB::table('share_holding_entries')->insertGetId([
            'share_holding_id' => $holdingId,
            'entry_type' => 'subscription',
            'quantity' => '1.0000',
            'balance_before' => '0.0000',
            'balance_after' => '1.0000',
            'occurred_at' => now(),
            'created_at' => now(),
        ]);
        $sourceId = 'share_holding_entry:' . $entryId;
        $mapping = JournalSourceEntityMapping::query()->create([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'source_type' => 'shareholder',
            'source_id' => (string) $sourceId,
            'created_by' => $actor->id,
            'mapping_reason' => 'Approved opening-balance source fixture',
        ]);
        $mapping->forceFill([
            'status' => JournalSourceEntityMapping::STATUS_APPROVED,
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ])->save();

        $this->evidenceBytes = 'authoritative opening balance evidence for tenant '.$tenant->id;
        $this->evidenceFileId = $this->createEvidenceFile(
            (int) $tenant->id,
            (int) $actor->id,
            $this->evidenceBytes,
        );

        return [$tenant, $actor, $entity, $cash, $equity, $sourceId, $mapping];
    }

    private function secondEntity(Tenant $tenant): array
    {
        $entity = LegalEntity::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'OB-TEST-SECOND',
            'name_en' => 'Second Opening Balance Test Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
        ]);
        AccountingPeriod::query()->create([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'code' => '2026-10-SECOND',
            'starts_on' => '2026-10-01',
            'ends_on' => '2026-10-31',
            'status' => AccountingPeriod::OPEN,
        ]);
        $cash = LedgerAccount::query()->create([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'code' => '1000',
            'name_en' => 'Second Entity Cash',
            'account_type' => 'asset',
            'normal_balance' => 'debit',
            'is_posting_allowed' => true,
            'status' => 'active',
        ]);
        $equity = LedgerAccount::query()->create([
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'code' => '3000',
            'name_en' => 'Second Entity Opening Equity',
            'account_type' => 'equity',
            'normal_balance' => 'credit',
            'is_posting_allowed' => true,
            'status' => 'active',
        ]);

        return [$entity, $cash, $equity];
    }

    private function createEvidenceFile(int $tenantId, int $userId, string $bytes): int
    {
        $path = 'documents/finance/opening-balance-'.$tenantId.'-'.bin2hex(random_bytes(5)).'.pdf';
        Storage::disk('local')->put($path, $bytes);

        $fileId = (int) DB::table('files')->insertGetId([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'original_name' => 'opening-balance-evidence.pdf',
            'name' => 'opening-balance-evidence.pdf',
            'size' => strlen($bytes),
            'path' => $path,
            'disk' => 'local',
            'version' => 1,
            'status' => 'published',
            'is_public' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $fileId;
    }

    private function header(LegalEntity $entity, string $key): array
    {
        return [
            'legal_entity_id' => $entity->id,
            'journal_number' => strtoupper($key),
            'effective_date' => '2026-10-01',
            'description' => 'Opening balance acceptance fixture',
            'currency' => 'ETB',
            'idempotency_key' => $key,
        ];
    }

    private function lines(LedgerAccount $cash, LedgerAccount $equity): array
    {
        return [
            ['account_id' => $cash->id, 'debit_amount' => '100.0000', 'credit_amount' => '0'],
            ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '100.0000'],
        ];
    }

    private function provenance(string $sourceId, ?int $fileId = null): array
    {
        return [
            'source_record_type' => 'shareholder',
            'source_reference' => (string) $sourceId,
            'evidence_file_id' => $fileId ?? $this->evidenceFileId,
            'evidence_file_version' => 1,
        ];
    }
}
