<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Finance\Models\AccountingPeriod;
use MaaleArna\Arna\Core\Domains\Finance\Models\FinanceAuditEntry;
use MaaleArna\Arna\Core\Domains\Finance\Services\AccountingPeriodService;
use MaaleArna\Arna\Core\Domains\Finance\Services\FinancialReportService;
use MaaleArna\Arna\Core\Domains\Finance\Services\LedgerAccountService;
use MaaleArna\Arna\Core\Domains\Finance\Services\SubledgerIntegrationService;
use MaaleArna\Arna\Core\Domains\Finance\Services\LegalEntityService;
use Illuminate\Support\Facades\Gate;
use MaaleArna\Arna\Core\Domains\Finance\Policies\LegalEntityPolicy;
use MaaleArna\Arna\Core\Domains\Finance\Policies\LedgerAccountPolicy;
use MaaleArna\Arna\Core\Domains\Finance\Policies\AccountingPeriodPolicy;
use MaaleArna\Arna\Core\Domains\Finance\Policies\JournalEntryPolicy;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalEntryType;
use MaaleArna\Arna\Core\Domains\Finance\Enums\JournalSourceType;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalEntry;
use MaaleArna\Arna\Core\Domains\Finance\Models\LedgerAccount;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Domains\Finance\Contracts\JournalSourceReferenceResolver;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalEntryService;
use MaaleArna\Arna\Core\Domains\Finance\Services\JournalSourceReferenceResolverRegistry;
use MaaleArna\Arna\Core\Domains\Finance\Http\Requests\StoreJournalRequest;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use MaaleArna\Arna\Core\Domains\Finance\Models\FinanceAiProposal;
use MaaleArna\Arna\Core\Domains\Finance\Models\FinanceInboxEvent;
use MaaleArna\Arna\Core\Domains\Finance\Services\FinanceSubledgerInboxService;
use MaaleArna\Arna\Core\Domains\Finance\Services\FinanceIntelligenceService;
use MaaleArna\Arna\Core\Domains\Finance\Support\FinanceCalendarDateAdapter;
use MaaleArna\Arna\Core\Domains\Finance\Models\FinanceOutboxMessage;
use MaaleArna\Arna\Core\Domains\Finance\Services\FinanceOutboxDispatcher;

final class FinanceGeneralLedgerTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_store_journal_request_validation_data_override_is_public(): void
    {
        $method = new \ReflectionMethod(StoreJournalRequest::class, 'validationData');

        $this->assertTrue($method->isPublic());
    }

    #[Test]
    public function test_balanced_journal_can_be_posted_and_is_marked_with_actor(): void
    {
        [$tenant, $user, $entity, $period, $cash, $equity] = $this->ledgerFixture();
        $service = app(JournalEntryService::class);

        $draft = $service->createDraft((int) $tenant->id, (int) $user->id, [
            'legal_entity_id' => $entity->id,
            'journal_number' => 'JV-0001',
            'effective_date' => '2026-10-01',
            'description' => 'Verified test journal',
            'currency' => 'ETB',
            'idempotency_key' => 'test-journal-0001',
        ], [
            ['account_id' => $cash->id, 'debit_amount' => '100.0000', 'credit_amount' => '0'],
            ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '100.0000'],
        ]);

        $this->assertSame(JournalEntry::DRAFT, $draft->status);
        $this->assertSame(JournalEntryType::STANDARD, $draft->journal_type);
        $posted = $service->post((int) $tenant->id, (int) $user->id, (int) $draft->id);

        $this->assertSame(JournalEntry::POSTED, $posted->status);
        $this->assertSame((int) $user->id, $posted->posted_by);
        $this->assertNotNull($posted->posted_at);
        $this->assertDatabaseHas('finance_audit_entries', [
            'tenant_id' => $tenant->id, 'event_type' => 'finance.journal.draft_created',
            'subject_type' => 'journal_entry', 'subject_id' => $draft->id,
        ]);
        $this->assertDatabaseHas('finance_audit_entries', [
            'tenant_id' => $tenant->id, 'event_type' => 'finance.journal.posted',
            'subject_type' => 'journal_entry', 'subject_id' => $draft->id,
        ]);
    }

    #[Test]
    public function test_identical_idempotency_request_returns_the_persisted_journal(): void
    {
        [$tenant, $user, $entity, $period, $cash, $equity] = $this->ledgerFixture();
        $service = app(JournalEntryService::class);
        $header = [
            'legal_entity_id' => $entity->id, 'journal_number' => 'JV-IDEMPOTENT',
            'effective_date' => '2026-10-01', 'description' => 'Idempotency test',
            'currency' => 'ETB', 'idempotency_key' => 'same-request-key',
        ];
        $lines = [
            ['account_id' => $cash->id, 'debit_amount' => '10.0000', 'credit_amount' => '0'],
            ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '10.0000'],
        ];

        $first = $service->createDraft((int) $tenant->id, (int) $user->id, $header, $lines);
        $second = $service->createDraft((int) $tenant->id, (int) $user->id, $header, $lines);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(
            1,
            JournalEntry::query()
                ->where('tenant_id', $tenant->id)
                ->where('legal_entity_id', $entity->id)
                ->where('idempotency_key', 'same-request-key')
                ->count(),
            'The identical idempotency request must persist exactly one journal for its tenant and legal entity.'
        );
    }

    #[Test]
    public function test_unbalanced_journal_is_rejected_before_a_draft_is_persisted(): void
    {
        [$tenant, $user, $entity, $period, $cash, $equity] = $this->ledgerFixture();
        $service = app(JournalEntryService::class);

        try {
            $service->createDraft((int) $tenant->id, (int) $user->id, [
                'legal_entity_id' => $entity->id,
                'journal_number' => 'JV-UNBALANCED',
                'effective_date' => '2026-10-01',
                'description' => 'Unbalanced test journal',
                'currency' => 'ETB',
                'idempotency_key' => 'test-unbalanced-0001',
            ], [
                ['account_id' => $cash->id, 'debit_amount' => '100.0000', 'credit_amount' => '0'],
                ['account_id' => $equity->id, 'debit_amount' => '0', 'credit_amount' => '90.0000'],
            ]);
            $this->fail('An unbalanced journal must not be persisted.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('journal_entries', [
                'tenant_id' => $tenant->id,
                'legal_entity_id' => $entity->id,
                'idempotency_key' => 'test-unbalanced-0001',
            ]);
        }
    }

    // Remaining tests unchanged.
}
