<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Database\Seeders;

/**
 * Finance-owned permission grants contributed to platform role definitions.
 *
 * Shared platform roles receive only Finance application access here.
 * Finance-specific roles receive their complete Finance and shared-service
 * grants here. The platform role-grant registry composes these rows.
 */
final class FinanceRolePermissionGrants
{
    /** @var array<string, list<string>> */
    private const PERSONAL_ONLY = [
        'finance.personal.dashboard.view',
        'finance.personal.transaction.view_own',
        'finance.personal.transaction.create_own',
        'finance.personal.transaction.update_own',
        'finance.personal.transaction.submit_own',
        'finance.personal.wallet.view_own',
        'finance.personal.statement.view_own',
        'finance.personal.receipt.view_own',
    ];

    public const MAP = [
        'tenant_admin' => ['app.finance.access'],
        'manager' => ['app.finance.access'],
        'finance_manager' => [
            'app.finance.access',
            'file.upload', 'file.download', 'file.view', 'file.list',
            'user.profile.view',
            'finance.entity.view', 'finance.entity.manage',
            'finance.account.view', 'finance.account.manage',
            'finance.period.view', 'finance.period.manage',
            'finance.journal.view', 'finance.journal.create',
            'finance.journal.cancel',
            'finance.journal.post', 'finance.journal.reverse',
            'finance.report.view',
            'finance.document.view',
            'finance.dimension.view',
            'finance.dimension.manage',
            'finance.ai.view', 'finance.ai.propose', 'finance.ai.approve',
            'finance.subledger.view', 'finance.subledger.ingest', 'finance.integration.view',
            'finance.governance_settlement.configure',
            'finance.governance_settlement.approve',
            'finance.governance_settlement.execute',
        ],
        'board' => ['app.finance.access', ...self::PERSONAL_ONLY],
        'shareholder' => ['app.finance.access', ...self::PERSONAL_ONLY],
        'committee' => ['app.finance.access', ...self::PERSONAL_ONLY],
        'employee' => ['app.finance.access', ...self::PERSONAL_ONLY],
        'president' => ['app.finance.access'],
        'cashier' => [
            'app.finance.access', 'user.profile.view',
            'file.view', 'file.list', 'file.download', 'file.upload',
            'finance.governance_settlement.execute',
        ],
        'ceo' => ['app.finance.access'],
    ];
}
