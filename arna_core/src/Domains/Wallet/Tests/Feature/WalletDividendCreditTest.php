<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Wallet\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Wallet\Enums\WalletEntryType;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Wallet;
use MaaleArna\Arna\Core\Domains\Wallet\Services\WalletService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class WalletDividendCreditTest extends TestCase
{
    use RefreshDatabase;

    public function test_dividend_credit_is_exactly_once_for_a_wallet_and_source_key(): void
    {
        [$tenant, $actor, $shareholder, $wallet] = $this->fixture();
        $service = app(WalletService::class);
        $key = 'dividend-wallet:'.$tenant->id.':91';

        $first = $service->creditDividendSettlement((int) $tenant->id, (int) $shareholder->id, $wallet, '125.5000', 91, $key, (int) $actor->id);
        $replay = $service->creditDividendSettlement((int) $tenant->id, (int) $shareholder->id, $wallet->fresh(), '125.5000', 91, $key, (int) $actor->id);

        $this->assertSame($first->id, $replay->id);
        $this->assertSame(WalletEntryType::DividendCredit, $first->entry_type);
        $this->assertDatabaseCount('wallet_entries', 1);
        $this->assertSame('125.5000', $wallet->fresh()->current_balance);
    }

    public function test_dividend_credit_rejects_idempotency_key_reuse_for_a_different_amount(): void
    {
        [$tenant, $actor, $shareholder, $wallet] = $this->fixture();
        $service = app(WalletService::class);
        $key = 'dividend-wallet:'.$tenant->id.':91';
        $service->creditDividendSettlement((int) $tenant->id, (int) $shareholder->id, $wallet, '125.5000', 91, $key, (int) $actor->id);

        $this->expectException(ConflictHttpException::class);
        $service->creditDividendSettlement((int) $tenant->id, (int) $shareholder->id, $wallet->fresh(), '126.0000', 91, $key, (int) $actor->id);
    }

    public function test_a_dividend_credit_cannot_be_reversed_twice(): void
    {
        [$tenant, $actor, $shareholder, $wallet] = $this->fixture();
        $service = app(WalletService::class);
        $credit = $service->creditDividendSettlement((int) $tenant->id, (int) $shareholder->id, $wallet, '125.5000', 91, 'dividend-wallet:'.$tenant->id.':91', (int) $actor->id);
        $service->reverseEntry($credit, (int) $actor->id);

        $this->expectException(ValidationException::class);
        $service->reverseEntry($credit, (int) $actor->id);
    }

    public function test_dividend_credit_requires_matching_active_etb_wallet(): void
    {
        [$tenant, $actor, $shareholder, $wallet] = $this->fixture();
        DB::table('wallets')->where('id', $wallet->id)->update(['currency' => 'USD']);

        $this->expectException(ValidationException::class);
        app(WalletService::class)->creditDividendSettlement((int) $tenant->id, (int) $shareholder->id, $wallet->fresh(), '125.5000', 91, 'dividend-wallet:'.$tenant->id.':91', (int) $actor->id);
    }

    public function test_dividend_credit_reversal_is_a_linked_compensating_entry(): void
    {
        [$tenant, $actor, $shareholder, $wallet] = $this->fixture();
        $service = app(WalletService::class);
        $credit = $service->creditDividendSettlement((int) $tenant->id, (int) $shareholder->id, $wallet, '125.5000', 91, 'dividend-wallet:'.$tenant->id.':91', (int) $actor->id);
        $reversal = $service->reverseEntry($credit, (int) $actor->id);

        $this->assertSame((int) $credit->id, (int) $reversal->reversed_entry_id);
        $this->assertSame('-125.5000', $reversal->signed_quantity);
        $this->assertSame('0.0000', $wallet->fresh()->current_balance);
        $this->assertDatabaseCount('wallet_entries', 2);
    }

    private function fixture(): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create();
        $shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id, 'shareholder_number' => 'SH-WALLET-DIV-001',
            'shareholder_type' => 'individual', 
            'first_name_am' => 'አበበ', 'father_name_am' => 'ከበደ', 'first_name_en' => 'Dividend Wallet Test',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $shareholder = Shareholder::query()->findOrFail($shareholderId);
        $wallet = Wallet::query()->create([
            'tenant_id' => $tenant->id,
            'shareholder_id' => $shareholder->id,
            'currency' => 'ETB',
            'current_balance' => '0.0000',
            'is_active' => true,
            'opened_at' => now(),
        ]);

        return [$tenant, $actor, $shareholder, $wallet];
    }
}
