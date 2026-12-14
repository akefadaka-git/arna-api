<?php

declare(strict_types=1);

namespace Tests\\Unit;

use MaaleArna\\Arna\\Core\\Domains\\Wallet\\Database\\Seeders\\WalletRolesSeeder;
use PHPUnit\\Framework\\Attributes\\Test;
use Tests\\TestCase;

final class WalletRoleAccessMatrixTest extends TestCase
{
    #[Test]
    public function shareholders_receive_only_own_wallet_and_statement_permissions(): void
    {
        $matrix = (new \\ReflectionClass(WalletRolesSeeder::class))->getConstant('ROLE_PERMISSIONS');
        $grants = $matrix['shareholder'];

        self::assertSame([
            'wallet.view_own',
            'wallet.statement.view_own',
        ], $grants);

        foreach ([
            'wallet.view',
            'wallet.open',
            'wallet.adjust',
            'wallet.payment.record',
            'wallet.allocation.create',
            'wallet.allocation.reverse',
            'wallet.statement.view',
        ] as $restrictedPermission) {
            self::assertNotContains($restrictedPermission, $grants);
        }
    }
}
