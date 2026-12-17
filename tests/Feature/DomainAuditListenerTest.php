<?php

declare(strict_types=1);

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Audit\Models\AuditLog;
use MaaleArna\Arna\Core\Domains\Loan\Events\LoanApproved;
use MaaleArna\Arna\Core\Domains\Loan\Listeners\AuditLoanEvent;
use MaaleArna\Arna\Core\Domains\Loan\Models\Loan;
use MaaleArna\Arna\Core\Domains\Wallet\Events\WalletOpened;
use MaaleArna\Arna\Core\Domains\Wallet\Listeners\AuditWalletEvent;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Wallet;
use Tests\TestCase;

final class DomainAuditListenerTest extends TestCase
{
    use RefreshDatabase;

    public function test_loan_listener_persists_approved_event_using_audit_action_argument(): void
    {
        $loan = new Loan();
        $loan->setRawAttributes([
            'id' => 4101,
            'tenant_id' => 71,
            'borrower_shareholder_id' => 81,
            'loan_product_id' => 91,
            'frozen_policy_version_id' => 101,
            'approved_by' => 111,
            'decision_date' => CarbonImmutable::parse('2026-12-16T10:00:00Z'),
        ]);

        app(AuditLoanEvent::class)->handle(new LoanApproved($loan));

        $record = AuditLog::query()->where('action', 'loan.approved')->first();

        $this->assertNotNull($record, 'Loan audit listener must persist the event through AuditService::log(action: ...).');
        $this->assertSame(71, $record->metadata['tenant_id'] ?? null);
        $this->assertSame(4101, $record->metadata['loan_id'] ?? null);
    }

    public function test_wallet_listener_persists_opened_event_using_audit_action_argument(): void
    {
        $wallet = new Wallet();
        $wallet->setRawAttributes([
            'id' => 5101,
            'tenant_id' => 72,
            'shareholder_id' => 82,
            'currency' => 'ETB',
        ]);

        app(AuditWalletEvent::class)->handle(new WalletOpened($wallet));

        $record = AuditLog::query()->where('action', 'wallet.opened')->first();

        $this->assertNotNull($record, 'Wallet audit listener must persist the event through AuditService::log(action: ...).');
        $this->assertSame(72, $record->metadata['tenant_id'] ?? null);
        $this->assertSame(5101, $record->metadata['wallet_id'] ?? null);
    }
}
