<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Finance\Models\AccountingPeriod;
use MaaleArna\Arna\Core\Domains\Finance\Models\FinanceEntityProfile;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalEntry;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalOpeningBalanceProvenance;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalSourceEntityMapping;
use MaaleArna\Arna\Core\Domains\Finance\Models\LedgerAccount;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Domains\Finance\Services\LegalEntityService;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalEntryService;
use MaaleArna\Arna\Core\Domains\Finance\Services\OpeningBalanceService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class FinanceAccountingProfileAndOpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function legal_entity_and_default_accounting_profile_are_created_together(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create();

        $entity = app(LegalEntityService::class)->create((int) $tenant->id, [
            'code' => 'PROFILE-01',
            'name_en' => 'Profile Test Entity',
            'base_currency' => 'ETB',
        ], (int) $actor->id);

        $profile = FinanceEntityProfile::query()->where('legal_entity_id', $entity->id)->firstOrFail();
        $this->assertSame((int) $tenant->id, (int) $profile->tenant_id);
        $this->assertSame('accrual', $profile->accounting_basis);
        $this->assertSame('ETB', $profile->functional_currency);
        $this->assertSame('ETB', $profile->reporting_currency);
        $this->assertSame('gregorian', $profile->calendar_system);
        $this->assertSame('setup_required', $profile->status);
        $this->assertNull($profile->fiscal_year_start_month);
        $this->assertNull($profile->fiscal_year_start_day);
    }

    #[Test]
    public function unsupported_accounting_profile_is_rejected_before_entity_creation(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create();

        try {
            app(LegalEntityService::class)->create((int) $tenant->id, [
                'code' => 'PROFILE-INVALID',
                'name_en' => 'Invalid Profile Entity',
                'base_currency' => 'ETB',
                'accounting_profile' => ['accounting_basis' => 'cash'],
            ], (int) $actor->id);
            $this->fail('Unsupported accounting basis must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('accounting_profile', $exception->errors());
        }

        $this->assertDatabaseMissing('legal_entities', [
            'tenant_id' => $tenant->id,
            'code' => 'PROFILE-INVALID',
        ]);
    }

    #[Test]
    public function opening_balance_draft_persists_balanced_lines_and_complete_provenance_atomically(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->ledgerFixture();
        $draft = app(OpeningBalanceService::class)->createDraft(
            (int) $tenant->id,
            (int) $actor->id,
            [
                'legal_entity_id' => $entity->id,
                'journal_number' => 'OB-2026-001',
                'effective_date' => '2026-10-01',
                'description' => 'Verified opening balances',
                'currency' => 'ETB',
                'idempotency_key' => 'opening-balance-2026-001',
            ],
            [
                ['account_id' => $cash->id, 'debit_amount' => '1000.0000', 'credit_amount' => '0'],
                ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '1000.0000'],
            ],
            [
                'source_record_type' => 'shareholder',
                'source_reference' => (string) $sourceId,
                'evidence_reference' => 'documents/finance/opening-tb-2026.pdf',
                'evidence_sha256' => str_repeat('a', 64),
            ],
        );

        $this->assertSame(JournalEntry::DRAFT, $draft->status);
        $this->assertSame('opening_balance', $draft->journal_type->value);
        $this->assertCount(2, $draft->lines);
        $totals = DB::table('journal_lines')->where('journal_entry_id', $draft->id)->selectRaw('SUM(debit_amount) AS debits, SUM(credit_amount) AS credits')->first();
        $this->assertSame(0, bccomp((string) $totals->debits, (string) $totals->credits, 4));
        $this->assertSame(0, bccomp((string) $totals->debits, '1000.0000', 4));
        $this->assertDatabaseHas('journal_opening_balance_provenance', [
            'tenant_id' => $tenant->id,
            'legal_entity_id' => $entity->id,
            'journal_entry_id' => $draft->id,
            'source_record_type' => 'shareholder',
            'source_reference' => (string) $sourceId,
            'effective_date' => '2026-10-01',
            'currency' => 'ETB',
            'created_by' => $actor->id,
            'evidence_reference' => 'documents/finance/opening-tb-2026.pdf',
            'evidence_sha256' => str_repeat('a', 64),
        ]);
    }

    #[Test]
    public function opening_balance_requires_supporting_evidence_before_creating_a_journal(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->ledgerFixture();

        try {
            app(OpeningBalanceService::class)->createDraft(
                (int) $tenant->id,
                (int) $actor->id,
                [
                    'legal_entity_id' => $entity->id,
                    'journal_number' => 'OB-NO-EVIDENCE',
                    'effective_date' => '2026-10-01',
                    'description' => 'Missing evidence must fail closed',
                    'currency' => 'ETB',
                    'idempotency_key' => 'opening-balance-no-evidence',
                ],
                [
                    ['account_id' => $cash->id, 'debit_amount' => '25', 'credit_amount' => '0'],
                    ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '25'],
                ],
                [
                    'source_record_type' => 'shareholder',
                    'source_reference' => (string) $sourceId,
                    'evidence_reference' => '',
                    'evidence_sha256' => str_repeat('d', 64),
                ],
            );
            $this->fail('Opening balances require evidence.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('evidence', $exception->errors());
        }

        $this->assertDatabaseMissing('journal_entries', [
            'tenant_id' => $tenant->id,
            'idempotency_key' => 'opening-balance-no-evidence',
        ]);
    }

    #[Test]
    public function opening_balance_rejects_unbalanced_lines_without_persisting(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->ledgerFixture();
        try {
            app(OpeningBalanceService::class)->createDraft(
                (int) $tenant->id,
                (int) $actor->id,
                [
                    'legal_entity_id' => $entity->id,
                    'journal_number' => 'OB-INVALID-01',
                    'effective_date' => '2026-10-01',
                    'description' => 'Invalid opening balance',
                    'currency' => 'ETB',
                    'idempotency_key' => 'opening-balance-invalid-01',
                ],
                [
                    ['account_id' => $cash->id, 'debit_amount' => '100', 'credit_amount' => '0'],
                    ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '90'],
                ],
                [
                    'source_record_type' => 'shareholder',
                    'source_reference' => (string) $sourceId,
                    'evidence_reference' => 'documents/finance/invalid.pdf',
                    'evidence_sha256' => str_repeat('b', 64),
                ],
            );
            $this->fail('An unbalanced opening-balance journal must fail closed.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('journal_entries', [
                'tenant_id' => $tenant->id,
                'idempotency_key' => 'opening-balance-invalid-01',
            ]);
            $this->assertDatabaseCount('journal_opening_balance_provenance', 0);
        }
    }

    #[Test]
    public function opening_balance_source_reference_cannot_be_imported_twice(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->ledgerFixture();
        $service = app(OpeningBalanceService::class);
        $header = [
            'legal_entity_id' => $entity->id,
            'journal_number' => 'OB-DUPLICATE-01',
            'effective_date' => '2026-10-01',
            'description' => 'Opening balance duplicate guard',
            'currency' => 'ETB',
            'idempotency_key' => 'opening-balance-duplicate-01',
        ];
        $lines = [
            ['account_id' => $cash->id, 'debit_amount' => '50', 'credit_amount' => '0'],
            ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '50'],
        ];
        $provenance = [
            'source_record_type' => 'shareholder',
            'source_reference' => (string) $sourceId,
            'evidence_reference' => 'documents/finance/duplicate.pdf',
            'evidence_sha256' => str_repeat('c', 64),
        ];

        $first = $service->createDraft((int) $tenant->id, (int) $actor->id, $header, $lines, $provenance);
        $this->assertSame($first->id, $service->createDraft((int) $tenant->id, (int) $actor->id, $header, $lines, $provenance)->id);

        $header['journal_number'] = 'OB-DUPLICATE-02';
        $header['idempotency_key'] = 'opening-balance-duplicate-02';
        try {
            $service->createDraft((int) $tenant->id, (int) $actor->id, $header, $lines, $provenance);
            $this->fail('A source reference may only be imported once per legal entity.');
        } catch (ConflictHttpException) {
            $this->assertSame(1, JournalOpeningBalanceProvenance::query()->count());
            $this->assertSame(1, JournalEntry::query()->where('journal_type', 'opening_balance')->count());
        }
    }

    #[Test]
    public function opening_balance_source_mapped_to_another_legal_entity_is_rejected(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->ledgerFixture();
        $otherEntity = LegalEntity::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'OB-OTHER',
            'name_en' => 'Other Opening Balance Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
        ]);

        try {
            app(OpeningBalanceService::class)->createDraft(
                (int) $tenant->id,
                (int) $actor->id,
                [
                    'legal_entity_id' => $otherEntity->id,
                    'journal_number' => 'OB-CROSS-ENTITY',
                    'effective_date' => '2026-10-01',
                    'description' => 'Cross-entity source must fail closed',
                    'currency' => 'ETB',
                    'idempotency_key' => 'opening-balance-cross-entity',
                ],
                [
                    ['account_id' => $cash->id, 'debit_amount' => '10', 'credit_amount' => '0'],
                    ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '10'],
                ],
                [
                    'source_record_type' => 'shareholder',
                    'source_reference' => (string) $sourceId,
                    'evidence_reference' => 'documents/finance/cross-entity.pdf',
                    'evidence_sha256' => str_repeat('f', 64),
                ],
            );
            $this->fail('An opening-balance source mapped to another entity must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source_id', $exception->errors());
        }

        $this->assertDatabaseMissing('journal_entries', [
            'tenant_id' => $tenant->id,
            'idempotency_key' => 'opening-balance-cross-entity',
        ]);
        $this->assertDatabaseCount('journal_opening_balance_provenance', 0);
    }

    #[Test]
    public function opening_balance_posting_revalidates_source_mapping_after_draft_creation(): void
    {
        [$tenant, $actor, $entity, $cash, $equity, $sourceId] = $this->ledgerFixture();
        $draft = app(OpeningBalanceService::class)->createDraft(
            (int) $tenant->id,
            (int) $actor->id,
            [
                'legal_entity_id' => $entity->id,
                'journal_number' => 'OB-MAPPING-REVOKED',
                'effective_date' => '2026-10-01',
                'description' => 'Mapping revocation must block posting',
                'currency' => 'ETB',
                'idempotency_key' => 'opening-balance-mapping-revoked',
            ],
            [
                ['account_id' => $cash->id, 'debit_amount' => '15', 'credit_amount' => '0'],
                ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '15'],
            ],
            [
                'source_record_type' => 'shareholder',
                'source_reference' => (string) $sourceId,
                'evidence_reference' => 'documents/finance/revoked-source.pdf',
                'evidence_sha256' => str_repeat('9', 64),
            ],
        );

        JournalSourceEntityMapping::query()
            ->where('tenant_id', $tenant->id)
            ->where('legal_entity_id', $entity->id)
            ->where('source_type', 'shareholder')
            ->where('source_id', (string) $sourceId)
            ->update(['status' => JournalSourceEntityMapping::STATUS_REVOKED, 'revoked_at' => now()]);

        try {
            app(JournalEntryService::class)->post((int) $tenant->id, (int) $actor->id, (int) $draft->id);
            $this->fail('Posting must revalidate current source ownership and mapping approval.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source_id', $exception->errors());
        }

        $this->assertSame(JournalEntry::DRAFT, $draft->fresh()->status);
    }

    private function ledgerFixture(): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create();
        $entity = LegalEntity::query()->create([
            'tenant_id' => $tenant->id,
            'code' => 'OB-MAIN',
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
            'tenant_id' => $tenant->id, 'legal_entity_id' => $entity->id, 'code' => '1000',
            'name_en' => 'Cash', 'account_type' => 'asset', 'normal_balance' => 'debit',
            'is_posting_allowed' => true, 'status' => 'active',
        ]);
        $equity = LedgerAccount::query()->create([
            'tenant_id' => $tenant->id, 'legal_entity_id' => $entity->id, 'code' => '3000',
            'name_en' => 'Opening Equity', 'account_type' => 'equity', 'normal_balance' => 'credit',
            'is_posting_allowed' => true, 'status' => 'active',
        ]);

        $sourceId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Opening Balance Source',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $approver = User::factory()->create();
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

        return [$tenant, $actor, $entity, $cash, $equity, $sourceId];
    }
}
