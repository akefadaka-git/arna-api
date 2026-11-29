<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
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
use Tests\TestCase;

final class FinanceOpeningBalanceIntegrityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function opening_balance_draft_persists_correct_type_and_immutable_provenance_without_posting(): void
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
            'evidence_sha256' => str_repeat('a', 64),
        ]);
        $this->assertDatabaseCount('finance_outbox_messages', 0);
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
        $sourceId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Opening Balance Source',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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

        return [$tenant, $actor, $entity, $cash, $equity, $sourceId, $mapping];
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

    private function provenance(int $sourceId): array
    {
        return [
            'source_record_type' => 'shareholder',
            'source_reference' => (string) $sourceId,
            'evidence_reference' => 'documents/finance/opening-balance-evidence.pdf',
            'evidence_sha256' => str_repeat('a', 64),
        ];
    }
}
