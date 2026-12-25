<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Database\Seeders;

/**
 * Finance-owned permission grants contributed to platform role definitions.
 *
 * Shared application entry is defined centrally in the platform role catalogue.
 * Finance-specific roles receive their Finance domain grants here. The platform
 * role-grant registry composes these rows.
 */
final class FinanceRolePermissionGrants
{
    /** @var array<string, list<string>> */
    public const MAP = [
        'tenant_admin' => [],
        'manager' => [],
        'finance_manager' => [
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
        'board' => [],
        'president' => [],
        'cashier' => [
            'user.profile.view',
            'finance.governance_settlement.execute',
        ],
        'ceo' => [],
    ];
}
