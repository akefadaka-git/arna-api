<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Registry;

/**
 * Descriptive role-family crosswalk for dashboard composition.
 *
 * Only DB02 has a verified, existing audience policy. The other families
 * remain non-authoritative proposals until their exact role slugs, tenant
 * grants, domain sources and Owner-approved visibility rules are reconciled.
 */
final class DashboardAudienceRegistry
{
    public const VERSION = '1.0.0';

    /** @var list<array{id:string,audience_key:string,governance_basis:string,activation_state:'enabled'|'policy_unverified',role_slugs:list<string>}> */
    private const FAMILIES = [
        ['id' => 'DB01', 'audience_key' => 'owner_general_manager', 'governance_basis' => 'GM shareholder strategic authority', 'activation_state' => 'policy_unverified', 'role_slugs' => []],
        ['id' => 'DB02', 'audience_key' => 'executive', 'governance_basis' => 'Existing frozen ExecutiveOverviewAccessPolicy', 'activation_state' => 'enabled', 'role_slugs' => ['ceo', 'president', 'finance_manager']],
        ['id' => 'DB03', 'audience_key' => 'board', 'governance_basis' => 'Board strategy oversight; approved board visibility required', 'activation_state' => 'policy_unverified', 'role_slugs' => []],
        ['id' => 'DB04', 'audience_key' => 'department', 'governance_basis' => 'Department execution; department-scoped source authorization required', 'activation_state' => 'policy_unverified', 'role_slugs' => []],
        ['id' => 'DB08', 'audience_key' => 'platform_administration', 'governance_basis' => 'Platform administration separated from tenant executive reporting', 'activation_state' => 'policy_unverified', 'role_slugs' => []],
        ['id' => 'DB14', 'audience_key' => 'finance_cfo', 'governance_basis' => 'Finance domain permissions and entity scope required', 'activation_state' => 'policy_unverified', 'role_slugs' => []],
        ['id' => 'DB25', 'audience_key' => 'workforce', 'governance_basis' => 'People domain and workforce privacy permissions required', 'activation_state' => 'policy_unverified', 'role_slugs' => []],
        ['id' => 'DB26', 'audience_key' => 'operations', 'governance_basis' => 'Operational domain source and site scope required', 'activation_state' => 'policy_unverified', 'role_slugs' => []],
    ];

    /** @return list<array{id:string,audience_key:string,governance_basis:string,activation_state:'enabled'|'policy_unverified',role_slugs:list<string>} */
    public function all(): array
    {
        return self::FAMILIES;
    }

    /** @return array{id:string,audience_key:string,governance_basis:string,activation_state:'enabled'|'policy_unverified',role_slugs:list<string>}|null */
    public function find(string $id): ?array
    {
        foreach (self::FAMILIES as $family) {
            if ($family['id'] === $id) {
                return $family;
            }
        }

        return null;
    }
}
