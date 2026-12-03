<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Registry;

/**
 * Versioned catalogue of the 30 ARNA dashboard families.
 *
 * This catalogue is descriptive only. It does not grant access, register a
 * data provider, activate a dashboard, or replace domain authorization.
 * Unverified families remain disabled until their audience, entry permission,
 * provider contracts and source ownership have been verified.
 */
final class DashboardFamilyRegistry
{
    public const VERSION = '1.0.0';

    /**
     * @var list<array{
     *     id: string,
     *     key: string,
     *     label_key: string,
     *     description_key: string,
     *     delivery_status: 'proposed'|'partial',
     *     enabled: bool,
     *     entry_permission: string|null,
     *     route_path: string|null
     * }>
     */
    private const FAMILIES = [
        ['id' => 'DB01', 'key' => 'global', 'label_key' => 'dashboard.families.global', 'description_key' => 'dashboard.families.global.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB02', 'key' => 'executive', 'label_key' => 'dashboard.families.executive', 'description_key' => 'dashboard.families.executive.description', 'delivery_status' => 'partial', 'enabled' => true, 'entry_permission' => 'dashboard.executive.view', 'route_path' => '/executive-overview'],
        ['id' => 'DB03', 'key' => 'board', 'label_key' => 'dashboard.families.board', 'description_key' => 'dashboard.families.board.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB04', 'key' => 'workspace', 'label_key' => 'dashboard.families.workspace', 'description_key' => 'dashboard.families.workspace.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB05', 'key' => 'governance', 'label_key' => 'dashboard.families.governance', 'description_key' => 'dashboard.families.governance.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB06', 'key' => 'strategy-planning', 'label_key' => 'dashboard.families.strategy_planning', 'description_key' => 'dashboard.families.strategy_planning.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB07', 'key' => 'performance-kpi', 'label_key' => 'dashboard.families.performance_kpi', 'description_key' => 'dashboard.families.performance_kpi.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB08', 'key' => 'admin', 'label_key' => 'dashboard.families.admin', 'description_key' => 'dashboard.families.admin.description', 'delivery_status' => 'partial', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB09', 'key' => 'security-access', 'label_key' => 'dashboard.families.security_access', 'description_key' => 'dashboard.families.security_access.description', 'delivery_status' => 'partial', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB10', 'key' => 'audit-compliance', 'label_key' => 'dashboard.families.audit_compliance', 'description_key' => 'dashboard.families.audit_compliance.description', 'delivery_status' => 'partial', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB11', 'key' => 'risk-management', 'label_key' => 'dashboard.families.risk_management', 'description_key' => 'dashboard.families.risk.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB12', 'key' => 'system-health', 'label_key' => 'dashboard.families.system_health', 'description_key' => 'dashboard.families.system_health.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB13', 'key' => 'notifications-communication', 'label_key' => 'dashboard.families.notifications_communication', 'description_key' => 'dashboard.families.communications.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB14', 'key' => 'finance', 'label_key' => 'dashboard.families.finance', 'description_key' => 'dashboard.families.finance.description', 'delivery_status' => 'partial', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB15', 'key' => 'accounting', 'label_key' => 'dashboard.families.accounting', 'description_key' => 'dashboard.families.accounting.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB16', 'key' => 'budget', 'label_key' => 'dashboard.families.budget', 'description_key' => 'dashboard.families.budget.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB17', 'key' => 'treasury-cash', 'label_key' => 'dashboard.families.treasury_cash', 'description_key' => 'dashboard.families.treasury_cash.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB18', 'key' => 'procurement', 'label_key' => 'dashboard.families.procurement', 'description_key' => 'dashboard.families.procurement.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB19', 'key' => 'inventory-assets', 'label_key' => 'dashboard.families.inventory_assets', 'description_key' => 'dashboard.families.inventory_assets.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB20', 'key' => 'shareholders', 'label_key' => 'dashboard.families.shareholders', 'description_key' => 'dashboard.families.shareholders.description', 'delivery_status' => 'partial', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB21', 'key' => 'election', 'label_key' => 'dashboard.families.election', 'description_key' => 'dashboard.families.elections.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB22', 'key' => 'general-assembly', 'label_key' => 'dashboard.families.general_assembly', 'description_key' => 'dashboard.families.general_assembly.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB23', 'key' => 'corporate-records', 'label_key' => 'dashboard.families.corporate_records', 'description_key' => 'dashboard.families.corporate_records.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB24', 'key' => 'dividends-capital', 'label_key' => 'dashboard.families.dividends_capital', 'description_key' => 'dashboard.families.dividends_capital.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB25', 'key' => 'hr-workforce', 'label_key' => 'dashboard.families.hr_workforce', 'description_key' => 'dashboard.families.workforce.description', 'delivery_status' => 'partial', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB26', 'key' => 'departmental', 'label_key' => 'dashboard.families.departmental', 'description_key' => 'dashboard.families.departmental.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB27', 'key' => 'projects-operations', 'label_key' => 'dashboard.families.projects_operations', 'description_key' => 'dashboard.families.projects_operations.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB28', 'key' => 'sales-marketing', 'label_key' => 'dashboard.families.sales_marketing', 'description_key' => 'dashboard.families.sales_marketing.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB29', 'key' => 'reports-analytics', 'label_key' => 'dashboard.families.reports_analytics', 'description_key' => 'dashboard.families.reports_analytics.description', 'delivery_status' => 'proposed', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
        ['id' => 'DB30', 'key' => 'calendar-meetings', 'label_key' => 'dashboard.families.calendar_meetings', 'description_key' => 'dashboard.families.calendar_meetings.description', 'delivery_status' => 'partial', 'enabled' => false, 'entry_permission' => null, 'route_path' => null],
    ];

    /** @return list<array<string, bool|string|null>> */
    public function all(): array
    {
        return self::FAMILIES;
    }

    /** @return array<string, bool|string|null>|null */
    public function find(string $id): ?array
    {
        foreach (self::FAMILIES as $family) {
            if ($family['id'] === $id) {
                return $family;
            }
        }

        return null;
    }

    /** @return list<array<string, bool|string|null>> */
    public function enabled(): array
    {
        return array_values(array_filter(
            self::FAMILIES,
            static fn (array $family): bool => $family['enabled'],
        ));
    }
}
