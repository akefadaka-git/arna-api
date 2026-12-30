<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Wallet\Events;

use Illuminate\Foundation\Events\Dispatchable;
use MaaleArna\Arna\Core\Domains\Wallet\Models\WalletEntry;

final class DividendCredited
{
    use Dispatchable;

    public function __construct(public readonly WalletEntry $entry)
    {
    }

    public function entryId(): int { return (int) $this->entry->id; }
    public function walletId(): int { return (int) $this->entry->wallet_id; }
    public function tenantId(): ?int { return $this->entry->wallet ? (int) $this->entry->wallet->tenant_id : null; }
    public function settlementId(): int { return (int) $this->entry->reference_id; }
    public function amount(): string { return (string) $this->entry->signed_quantity; }
    public function idempotencyKey(): string { return (string) $this->entry->idempotency_key; }
}
