<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use InvalidArgumentException;
use RuntimeException;

/**
 * Machine-readable inventory and dependency graph for every runnable ARNA seeder.
 *
 * This registry is the authoritative inventory and dependency graph used by the production initialization orchestrator. Keep execution modes and safety classifications aligned with actual seeder writes.
 */
final class SeederRegistry
{
    public const EXECUTION_MODES = [
        'baseline',
        'domain_reference',
        'development_fixture',
        'authoritative_initialization',
    ];

    public const SAFETY_CLASSIFICATIONS = [
        'reference_only',
        'controlled_reference',
        'fixture_only',
        'destructive_fixture',
        'orchestrator_only',
        'authoritative_records',
    ];

    /**
     * @return array<class-string, array{
     *   owner_domain: string,
     *   purpose: string,
     *   tables_written: list<string>,
     *   prerequisites: list<class-string>,
     *   execution_mode: string,
     *   safety_classification: string,
     *   natural_keys: list<string>,
     *   write_semantics: string,
     *   operator_data_overwrite_risk: string,
     *   idempotency: string,
     *   approval_requirements: string,
     *   environment_eligibility: list<string>
     * }>
     */
    public static function definitions(): array
    {
        $baseline = ['local', 'testing', 'staging', 'production'];
        $controlled = ['local', 'testing', 'staging', 'production (explicit approval only)'];
        $fixtures = ['local', 'testing'];

        $definitions = [
            \Database\Seeders\DatabaseSeeder::class => self::entry(
                'platform', 'Laravel default entry point; executes approved ARNA production initialization references.',
                [], [
                    \Database\Seeders\ArnaCoreSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareClassSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceChartOfAccountsSeeder::class,
                ], 'authoritative_initialization', 'orchestrator_only',
                [], 'Delegates to approved production references in dependency order; no direct table writes.', 'high',
                'Repeatable initialization; existing credentials, published content and posted financial history are preserved. No loan products or financial terms are activated.',
                'Owner authorization is required for share-class and system chart catalogues. Loan products and policies remain excluded until the tenant-scoped versioned configuration workflow is implemented and approved. Active legal-entity source records are required for Finance CoA.', $controlled
            ),
            \Database\Seeders\ArnaBaselineSeeder::class => self::entry(
                'platform', 'Coordinates safe tenant, application, permission, role and domain RBAC reference data.',
                [], [
                    \Database\Seeders\TenantSeeder::class,
                    \Database\Seeders\ApplicationSeeder::class,
                    \Database\Seeders\PermissionSeeder::class,
                    \Database\Seeders\RoleSeeder::class,
                    \Database\Seeders\RolePermissionSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderPermissionsSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderRolesSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletPermissionsSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletRolesSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanPermissionsSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanRolesSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceSeeder::class,
                ], 'baseline', 'orchestrator_only',
                [], 'Delegates to registered reference seeders in dependency order.', 'low',
                'Repeatable reference-data orchestration; no identity or financial fixture creation.',
                'No additional approval; preserve the frozen baseline exclusions.', $baseline
            ),
            \Database\Seeders\TenantSeeder::class => self::entry(
                'tenancy', 'Upserts the canonical default tenant.',
                ['tenants'], [], 'baseline', 'reference_only',
                ['tenants.slug'], 'Upsert by tenant slug; updates canonical display/configuration fields.', 'medium',
                'Idempotent upsert; configured tenant fields may be reset to catalogue values.',
                'Owner approval required before changing the canonical tenant definition.', $baseline
            ),
            \Database\Seeders\ApplicationSeeder::class => self::entry(
                'authorization', 'Registers platform applications used by application-scoped permissions and roles.',
                ['platform_applications'], [], 'baseline', 'reference_only',
                ['platform_applications.slug'], 'Upsert by application slug.', 'medium',
                'Idempotent upsert; managed application metadata is reconciled to catalogue values.',
                'No per-run approval; application catalogue changes require an approved change.', $baseline
            ),
            \Database\Seeders\PermissionSeeder::class => self::entry(
                'authorization', 'Registers core permission definitions and resolves application-scoped access permissions.',
                ['permissions'], [\Database\Seeders\ApplicationSeeder::class], 'baseline', 'reference_only',
                ['permissions.slug'], 'Upsert permission catalogue; does not grant permissions to roles.', 'medium',
                'Idempotent upsert; catalogue-owned permission fields are reconciled.', 'No per-run approval; permission catalogue changes require security/governance approval.', $baseline
            ),
            \Database\Seeders\RoleSeeder::class => self::entry(
                'authorization', 'Registers platform roles with tenant/application scope references.',
                ['roles'], [\Database\Seeders\TenantSeeder::class, \Database\Seeders\ApplicationSeeder::class], 'baseline', 'reference_only',
                ['roles.slug'], 'Upsert role catalogue; does not attach users.', 'medium',
                'Idempotent upsert; managed role definitions are reconciled.', 'Role catalogue changes require governance approval.', $baseline
            ),
            \Database\Seeders\RolePermissionSeeder::class => self::entry(
                'authorization', 'Applies the core role-to-permission grant specification.',
                ['role_has_permissions'], [\Database\Seeders\RoleSeeder::class, \Database\Seeders\PermissionSeeder::class], 'baseline', 'reference_only',
                ['role_has_permissions.role_id+permission_id'], 'Adds catalogue grants without detaching unrelated grants; validates referenced permissions.', 'medium',
                'Repeatable pivot reconciliation; preserves non-catalogue grants under current implementation.', 'Changes to privilege grants require Owner/security approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderPermissionsSeeder::class => self::entry(
                'shareholder', 'Registers Shareholder-domain permission definitions.',
                ['permissions'], [], 'baseline', 'reference_only',
                ['permissions.slug'], 'Upsert permission definitions only; no role or user grants.', 'medium',
                'Idempotent slug-based upserts.', 'Permission catalogue changes require security/governance approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderRolesSeeder::class => self::entry(
                'shareholder', 'Synchronizes Shareholder-domain grants while preserving grants owned by other domains.',
                ['role_has_permissions'], [
                    \Database\Seeders\RoleSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderPermissionsSeeder::class,
                ], 'baseline', 'reference_only',
                ['roles.slug', 'permissions.slug'], 'Composite domain sync; preserves non-Shareholder permission assignments.', 'medium',
                'Repeatable domain-scoped reconciliation.', 'Changes to privilege grants require Owner/security approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletPermissionsSeeder::class => self::entry(
                'wallet', 'Registers Wallet-domain permission definitions.',
                ['permissions'], [], 'baseline', 'reference_only',
                ['permissions.slug'], 'Upsert permission definitions only.', 'medium',
                'Idempotent slug-based upserts.', 'Permission catalogue changes require security/governance approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletRolesSeeder::class => self::entry(
                'wallet', 'Synchronizes Wallet-domain grants while preserving grants owned by other domains.',
                ['role_has_permissions'], [
                    \Database\Seeders\RoleSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletPermissionsSeeder::class,
                ], 'baseline', 'reference_only',
                ['roles.slug', 'permissions.slug'], 'Composite domain sync; preserves non-Wallet permission assignments.', 'medium',
                'Repeatable domain-scoped reconciliation.', 'Changes to privilege grants require Owner/security approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanPermissionsSeeder::class => self::entry(
                'loan', 'Registers Loan-domain permission definitions.',
                ['permissions'], [], 'baseline', 'reference_only',
                ['permissions.slug'], 'Upsert permission definitions only.', 'medium',
                'Idempotent slug-based upserts.', 'Permission catalogue changes require security/governance approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanRolesSeeder::class => self::entry(
                'loan', 'Synchronizes Loan-domain grants and ensures the required shareholder role exists.',
                ['roles', 'role_has_permissions'], [
                    \Database\Seeders\RoleSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanPermissionsSeeder::class,
                ], 'baseline', 'reference_only',
                ['roles.slug', 'permissions.slug', 'role_has_permissions.role_id+permission_id'], 'Creates/updates the managed shareholder role and applies composite Loan-domain grants.', 'medium',
                'Repeatable domain-scoped reconciliation.', 'Changes to role definitions and privilege grants require Owner/security approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceSeeder::class => self::entry(
                'governance', 'Coordinates Governance application, permission and role seeders.',
                [], [
                    \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceApplicationSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernancePermissionsSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyPermissionsSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyRolePermissionsSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceElectionCommitteePermissionsSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceRolesSeeder::class,
                ], 'baseline', 'orchestrator_only',
                [], 'Delegates to Governance reference seeders; no direct table writes.', 'low',
                'Repeatable delegated orchestration.', 'Governance catalogue and grant changes require approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceApplicationSeeder::class => self::entry(
                'governance', 'Registers the Governance application in the platform application catalogue.',
                ['platform_applications'], [], 'baseline', 'reference_only',
                ['platform_applications.slug'], 'Upsert by application slug.', 'medium',
                'Idempotent upsert.', 'Application catalogue changes require an approved change.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernancePermissionsSeeder::class => self::entry(
                'governance', 'Registers Governance permission definitions including application access.',
                ['permissions'], [
                    \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceApplicationSeeder::class,
                ], 'baseline', 'reference_only',
                ['permissions.slug'], 'Upserts permission definitions; does not assign roles.', 'medium',
                'Idempotent slug-based upserts.', 'Governance permission changes require security/governance approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyPermissionsSeeder::class => self::entry(
                'governance', 'Registers proxy permission vocabulary without granting proxy authority.',
                ['permissions'], [], 'baseline', 'reference_only',
                ['permissions.slug'], 'Upserts permission definitions only; no role/user grants.', 'medium',
                'Idempotent slug-based upserts.', 'Proxy permission changes require explicit security/governance approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyRolePermissionsSeeder::class => self::entry(
                'governance', 'Grants shareholder self-service proxy permissions after the proxy catalogue is registered.',
                ['role_has_permissions'], [
                    \Database\Seeders\RoleSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyPermissionsSeeder::class,
                ], 'baseline', 'reference_only',
                ['roles.slug', 'permissions.slug', 'role_has_permissions.role_id+permission_id'],
                'Adds only the four shareholder self-service proxy permissions; does not grant reviewer or approval authority.', 'medium',
                'Repeatable additive role grant.', 'Proxy shareholder access requires explicit security/governance approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceRolesSeeder::class => self::entry(
                'governance', 'Synchronizes Governance grants for managed roles using a domain-preserving composite sync.',
                ['role_has_permissions'], [
                    \Database\Seeders\RoleSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernancePermissionsSeeder::class,
                    \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyPermissionsSeeder::class,
                ], 'baseline', 'reference_only',
                ['roles.slug', 'permissions.slug'], 'Replaces only Governance-owned grants and preserves non-Governance grants.', 'medium',
                'Repeatable Governance-scoped reconciliation.', 'Governance privilege changes require Owner/security approval.', $baseline
            ),
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceElectionCommitteePermissionsSeeder::class => self::entry(
                'governance', 'Registers election committee permission definitions; deliberately grants no role or user authority.',
                ['permissions'], [], 'baseline', 'reference_only',
                ['permissions.slug'], 'Upserts permission definitions only; does not assign election committee authority.', 'medium',
                'Idempotent slug-based upserts.', 'Explicit approval required before enabling or assigning election committee authority.', $baseline
            ),
            \Database\Seeders\            \Database\Seeders\DomainCatalogueSeeder::class => self::entry(
                'platform', 'Registers the frozen D01-D30 business-domain catalogue and separate platform capability inventory.',
                ['business_domains', 'platform_capabilities'], [], 'domain_reference', 'reference_only',
                ['business_domains.domain_code', 'business_domains.slug', 'platform_capabilities.capability_key'],
                'Transactional idempotent upserts of architecture reference records only.', 'low',
                'Repeatable catalogue reconciliation; no tenant, identity, role, permission or business transaction writes.',
                'No per-run approval; catalogue version or ownership changes require an approved architecture change.', $baseline
            ),
LegalEntityBootstrapSeeder::class => self::entry(
                'finance', 'Creates the confirmed legal entity on first install without inventing registration data or configuring Finance policy.',
                ['legal_entities', 'finance_entity_profiles', 'finance_audit_entries'], [
                    \Database\Seeders\TenantSeeder::class,
                ], 'authoritative_initialization', 'authoritative_records',
                ['legal_entities.tenant_id+code'], 'Tenant-locked create-if-missing; preserves existing records and fails closed on source conflicts.', 'low',
                'Idempotent first-install bootstrap; never overwrites the legal name, profile approval, tax configuration or existing Finance setup.',
                'Initial creation uses the Owner-confirmed legal name and ETB currency; any subsequent source-record changes require separate governance approval. Finance profile remains pending.', $controlled
            ),
            \Database\Seeders\ArnaCoreSeeder::class => self::entry(
                'platform identity', 'Production initialization orchestrator for canonical administrator and shareholder records.',
                [
                    'users', 'shareholders', 'tenant_memberships', 'tenant_user', 'user_has_tenants',
                    'user_has_roles', 'role_user', 'user_has_permissions', 'permission_user',
                    'role_has_permissions', 'personal_access_tokens', 'shareholder_number_reservations',
                    'shareholder_legacy_aliases', 'business_domains', 'platform_capabilities',
                ], [
                    \Database\Seeders\ArnaBaselineSeeder::class,
                    \\Database\\Seeders\\DomainCatalogueSeeder::class,
                    \Database\Seeders\LegalEntityBootstrapSeeder::class,
                    \Database\Seeders\AdminUserSeeder::class,
                    \Database\Seeders\ShareholderSeeder::class,
                    \Database\Seeders\CorporateSiteBaselineSeeder::class,
                ], 'authoritative_initialization', 'orchestrator_only',
                ['users.email', 'shareholders.user_id'], 'Additive, idempotent upserts and guarded pivot attachment; never clears identities or permanent numbering.', 'high',
                'Preserves existing credentials, verification state, login audit fields, disabled account states, unrelated grants and permanent numbering.', 'Separate controlled provisioning only after approved administrator and shareholder source records are reconciled.', $controlled
            ),
            \Database\Seeders\AdminUserSeeder::class => self::entry(
                'platform identity', 'Creates or reconciles the two canonical bootstrap administrator accounts and attaches tenant/role memberships.',
                ['users', 'tenant_memberships', 'user_has_roles'], [
                    \Database\Seeders\TenantSeeder::class,
                    \Database\Seeders\RoleSeeder::class,
                ], 'authoritative_initialization', 'authoritative_records',
                ['users.email', 'tenant_user.user_id+tenant_id', 'user_has_roles.user_id+role_id'], 'Upserts the canonical two administrator records and adds missing tenant/role pivots without resetting existing credentials or account state.', 'high',
                'Repeatable; existing password, email-verification state, login audit fields and disabled status are preserved.', 'Separate controlled provisioning; named administrator identities and appointments must be approved before execution.', $controlled
            ),
            \Database\Seeders\ShareholderSeeder::class => self::entry(
                'shareholder identity', 'Creates or reconciles the canonical 100-entry shareholder register cohort, account profiles and tenant/role memberships.',
                ['users', 'shareholders', 'tenant_memberships', 'user_has_roles'], [
                    \Database\Seeders\TenantSeeder::class,
                    \Database\Seeders\RoleSeeder::class,
                    \Database\Seeders\AdminUserSeeder::class,
                ], 'authoritative_initialization', 'authoritative_records',
                ['users.email', 'shareholders.user_id'], 'Upserts the canonical shareholder register users, profiles and shareholder rows; attaches missing tenant and role pivots without deleting existing records.', 'high',
                'Repeatable; preserves existing credentials, verification state, login audit fields, disabled account states, entity representative links and permanent shareholder numbers.', 'Separate controlled provisioning; current shareholder register and competent-organ approval must be verified before execution.', $controlled
            ),
            \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareClassSeeder::class => self::entry(
                'shareholder', 'Seeds legal/economic share-class definitions and configured par values.',
                ['share_classes'], [], 'domain_reference', 'controlled_reference',
                ['share_classes.code'], 'Upserts share-class names, par value, currency and eligibility fields.', 'critical',
                'Repeatable upsert can overwrite legal/economic settings on existing share classes.', 'Owner approval and reconciliation against operative Articles/resolutions required.', $controlled
            ),
            \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductsSeeder::class => self::entry(
                'loan', 'Retired fail-closed legacy seeder; loan products must be created through the tenant-scoped configuration workflow.',
                [], [], 'domain_reference', 'controlled_reference',
                [], 'Throws LogicException before any database write; no static product catalogue is applied.', 'none',
                'No writes; invocation fails closed until the approved configurable workflow is available.', 'Owner approval is required for each tenant-scoped product catalogue; use the versioned configuration workflow.', $controlled
            ),
            \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductRulesPolicySeeder::class => self::entry(
                'loan', 'Retired fail-closed legacy seeder; lending terms must be database-configurable, versioned and approved before activation.',
                [], [], 'domain_reference', 'controlled_reference',
                [], 'Throws LogicException before any database write; no default interest, grace or penalty terms are applied.', 'none',
                'No writes; invocation fails closed until the approved versioned policy workflow is available.', 'Explicit Owner/Board approval is required for every tenant-specific interest, arrears and penalty policy.', $controlled
            ),
            \MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceChartOfAccountsSeeder::class => self::entry(
                'finance', 'Seeds canonical system chart-of-accounts rows for each active legal entity after preflight.',
                ['ledger_accounts'], [], 'domain_reference', 'controlled_reference',
                ['ledger_accounts.tenant_id+legal_entity_id+code'], 'Transactional preflight then maintains system-owned accounts only; does not create opening balances.', 'high',
                'Idempotent for system-owned accounts; preserves tenant accounts and posted history.', 'Owner approval and active legal-entity/source-register preflight required.', $controlled
            ),
            \Database\Seeders\CorporateSiteBaselineSeeder::class => self::entry(
                'corporate site', 'Inserts source-grounded corporate-site pages as drafts only.',
                ['corporate_site_pages'], [], 'authoritative_initialization', 'reference_only',
                ['corporate_site_pages.page_key'], 'Insert-only when page_key is absent; never overwrites existing pages or publishes content.', 'low',
                'Repeatable insert-if-missing; existing administrator edits remain untouched.', 'Draft insertion only; any separate publication action requires content approval.', $baseline
            ),
        ];

        // Exact migration files are kept beside each seeder's direct write set.
        // Orchestrators have no direct writes; their prerequisites carry the schema map.
        $migrations = [
            \Database\Seeders\TenantSeeder::class => ['database/migrations/2026_09_07_000001_create_tenants_table.php'],
            \Database\Seeders\ApplicationSeeder::class => ['database/migrations/2026_09_07_000004_create_platform_applications_table.php'],
            \Database\Seeders\PermissionSeeder::class => ['database/migrations/2026_09_07_000006_create_permissions_table.php'],
            \Database\Seeders\RoleSeeder::class => ['database/migrations/2026_09_07_000005_create_roles_table.php'],
            \Database\Seeders\RolePermissionSeeder::class => ['database/migrations/2026_09_07_000007_create_role_has_permissions_table.php'],
            \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderPermissionsSeeder::class => ['database/migrations/2026_09_07_000006_create_permissions_table.php'],
            \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderRolesSeeder::class => ['database/migrations/2026_09_07_000007_create_role_has_permissions_table.php'],
            \MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletPermissionsSeeder::class => ['database/migrations/2026_09_07_000006_create_permissions_table.php'],
            \MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletRolesSeeder::class => ['database/migrations/2026_09_07_000007_create_role_has_permissions_table.php'],
            \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanPermissionsSeeder::class => ['database/migrations/2026_09_07_000006_create_permissions_table.php'],
            \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanRolesSeeder::class => [
                'database/migrations/2026_09_07_000005_create_roles_table.php',
                'database/migrations/2026_09_07_000007_create_role_has_permissions_table.php',
            ],
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceApplicationSeeder::class => ['database/migrations/2026_09_07_000004_create_platform_applications_table.php'],
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernancePermissionsSeeder::class => ['database/migrations/2026_09_07_000006_create_permissions_table.php'],
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyPermissionsSeeder::class => ['database/migrations/2026_09_07_000006_create_permissions_table.php'],
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyRolePermissionsSeeder::class => ['database/migrations/2026_09_07_000007_create_role_has_permissions_table.php'],
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceRolesSeeder::class => ['database/migrations/2026_09_07_000007_create_role_has_permissions_table.php'],
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceElectionCommitteePermissionsSeeder::class => ['database/migrations/2026_09_07_000006_create_permissions_table.php'],
            \Database\Seeders\            \Database\Seeders\DomainCatalogueSeeder::class => [
                'database/migrations/2026_12_20_000001_create_platform_domain_foundation_tables.php',
            ],
LegalEntityBootstrapSeeder::class => [
                'arna_core/src/Domains/Finance/Database/Migrations/2026_10_28_000003_create_financial_ledger_foundation.php',
                'arna_core/src/Domains/Finance/Database/Migrations/2026_11_29_160000_create_finance_entity_profiles.php',
            ],
            \Database\Seeders\ArnaCoreSeeder::class => [
                'database/migrations/2026_09_07_000001_create_tenants_table.php',
                'database/migrations/2026_09_07_000002_create_users_table.php',
                'database/migrations/2026_09_07_000003_create_tenant_memberships_table.php',
                'database/migrations/2026_09_07_000005_create_roles_table.php',
                'database/migrations/2026_09_07_000006_create_permissions_table.php',
                'database/migrations/2026_09_07_000007_create_role_has_permissions_table.php',
                'database/migrations/2026_09_07_000008_create_user_has_roles_table.php',
                'database/migrations/2026_09_07_000009_create_user_has_permissions_table.php',
                'database/migrations/2026_09_09_000014_create_personal_access_tokens_table.php',
                'arna_core/src/Domains/Shareholder/Database/Migrations/2026_09_11_000002_create_shareholders_table.php',
                'arna_core/src/Domains/Shareholder/Database/Migrations/2026_10_21_000001_reconcile_existing_shareholder_numbers.php',
                'database/migrations/2026_12_20_000001_create_platform_domain_foundation_tables.php',
            ],
            \Database\Seeders\AdminUserSeeder::class => [
                'database/migrations/2026_09_07_000002_create_users_table.php',
                'database/migrations/2026_09_07_000003_create_tenant_memberships_table.php',
                'database/migrations/2026_09_07_000008_create_user_has_roles_table.php',
            ],
            \Database\Seeders\ShareholderSeeder::class => [
                'database/migrations/2026_09_07_000002_create_users_table.php',
                'database/migrations/2026_09_07_000003_create_tenant_memberships_table.php',
                'database/migrations/2026_09_07_000008_create_user_has_roles_table.php',
                'arna_core/src/Domains/Shareholder/Database/Migrations/2026_09_11_000002_create_shareholders_table.php',
                'arna_core/src/Domains/Shareholder/Database/Migrations/2026_10_21_000001_reconcile_existing_shareholder_numbers.php',
            ],
            \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareClassSeeder::class => ['arna_core/src/Domains/Shareholder/Database/Migrations/2026_09_11_000001_create_share_classes_table.php'],
            \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductsSeeder::class => [],
            \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductRulesPolicySeeder::class => [],
            \MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceChartOfAccountsSeeder::class => [
                'arna_core/src/Domains/Finance/Database/Migrations/2026_10_28_000003_create_financial_ledger_foundation.php',
                'arna_core/src/Domains/Finance/Database/Migrations/2026_10_28_120000_add_canonical_coa_metadata_to_ledger_accounts.php',
            ],
            \Database\Seeders\CorporateSiteBaselineSeeder::class => ['database/migrations/2026_11_03_000001_create_corporate_site_pages_table.php'],
        ];

        foreach ($definitions as $class => &$definition) {
            $definition['required_migrations'] = $migrations[$class] ?? [];
        }
        unset($definition);

        return $definitions;
    }

    /**
     * Return only executable reference seeders in dependency-first baseline order.
     * Orchestrators are excluded; fixture and controlled-reference modes are never
     * promoted into the default baseline by this selector.
     *
     * @param array<class-string, array<string, mixed>>|null $definitions
     * @return list<class-string>
     */
    public static function baselineExecutionOrder(?array $definitions = null): array
    {
        $definitions ??= self::definitions();
        self::validate($definitions);

        return array_values(array_filter(
            self::executionOrder($definitions),
            static fn (string $class): bool =>
                $definitions[$class]['execution_mode'] === 'baseline'
                && $definitions[$class]['safety_classification'] !== 'orchestrator_only'
        ));
    }

    /**
     * Validate the complete registry and its dependency graph.
     *
     * @param array<class-string, array<string, mixed>>|null $definitions
     */
    public static function validate(?array $definitions = null): void
    {
        $definitions ??= self::definitions();
        self::assertDefinitions($definitions);
        self::assertAcyclic($definitions);
    }

    /**
     * Return a deterministic dependency-first order for the supplied registry.
     *
     * @param array<class-string, array<string, mixed>>|null $definitions
     * @return list<class-string>
     */
    public static function executionOrder(?array $definitions = null): array
    {
        $definitions ??= self::definitions();
        self::validate($definitions);

        $ordered = [];
        $visited = [];
        $visit = function (string $class) use (&$visit, &$ordered, &$visited, $definitions): void {
            if (isset($visited[$class])) {
                return;
            }

            $visited[$class] = true;
            foreach ($definitions[$class]['prerequisites'] as $dependency) {
                $visit($dependency);
            }
            $ordered[] = $class;
        };

        foreach (array_keys($definitions) as $class) {
            $visit($class);
        }

        return $ordered;
    }

    /**
     * @param array<class-string, array<string, mixed>> $definitions
     */
    private static function assertDefinitions(array $definitions): void
    {
        if ($definitions === []) {
            throw new InvalidArgumentException('Seeder registry must not be empty.');
        }

        $required = [
            'owner_domain', 'purpose', 'tables_written', 'required_migrations', 'prerequisites',
            'execution_mode', 'safety_classification', 'natural_keys',
            'write_semantics', 'operator_data_overwrite_risk', 'idempotency',
            'approval_requirements', 'environment_eligibility',
        ];
        $seenClasses = [];

        foreach ($definitions as $class => $definition) {
            if (! is_string($class) || $class === '') {
                throw new InvalidArgumentException('Every registry key must be a non-empty seeder class name.');
            }
            if (isset($seenClasses[$class])) {
                throw new InvalidArgumentException("Duplicate seeder class registered: {$class}");
            }
            $seenClasses[$class] = true;

            foreach ($required as $field) {
                if (! array_key_exists($field, $definition)) {
                    throw new InvalidArgumentException("{$class} is missing registry field '{$field}'.");
                }
            }

            foreach (['owner_domain', 'purpose', 'write_semantics', 'operator_data_overwrite_risk', 'idempotency', 'approval_requirements'] as $field) {
                if (! is_string($definition[$field]) || trim($definition[$field]) === '') {
                    throw new InvalidArgumentException("{$class}.{$field} must be a non-empty string.");
                }
            }

            if (! in_array($definition['execution_mode'], self::EXECUTION_MODES, true)) {
                throw new InvalidArgumentException("{$class} has an unsupported execution mode.");
            }
            if (! in_array($definition['safety_classification'], self::SAFETY_CLASSIFICATIONS, true)) {
                throw new InvalidArgumentException("{$class} has an unsupported safety classification.");
            }

            foreach (['tables_written', 'required_migrations', 'prerequisites', 'natural_keys', 'environment_eligibility'] as $field) {
                if (! is_array($definition[$field]) || array_filter($definition[$field], static fn ($value): bool => ! is_string($value) || trim($value) === '') !== []) {
                    throw new InvalidArgumentException("{$class}.{$field} must be a list of non-empty strings.");
                }
            }

            foreach ($definition['prerequisites'] as $dependency) {
                if (! array_key_exists($dependency, $definitions)) {
                    throw new InvalidArgumentException("{$class} depends on unregistered seeder {$dependency}.");
                }
                if ($dependency === $class) {
                    throw new InvalidArgumentException("{$class} cannot depend on itself.");
                }
            }

            if (
                $definition['execution_mode'] === 'development_fixture'
                && ! in_array($definition['safety_classification'], ['fixture_only', 'destructive_fixture'], true)
            ) {
                throw new InvalidArgumentException("{$class} development fixtures must be classified as fixture-only or destructive-fixture.");
            }
            if (
                $definition['safety_classification'] === 'destructive_fixture'
                && $definition['execution_mode'] !== 'development_fixture'
            ) {
                throw new InvalidArgumentException("{$class} destructive fixture must use development_fixture mode.");
            }
        }
    }

    /**
     * @param array<class-string, array<string, mixed>> $definitions
     */
    private static function assertAcyclic(array $definitions): void
    {
        $visiting = [];
        $visited = [];
        $visit = function (string $class) use (&$visit, &$visiting, &$visited, $definitions): void {
            if (isset($visiting[$class])) {
                throw new RuntimeException("Seeder dependency cycle detected at {$class}.");
            }
            if (isset($visited[$class])) {
                return;
            }

            $visiting[$class] = true;
            foreach ($definitions[$class]['prerequisites'] as $dependency) {
                $visit($dependency);
            }
            unset($visiting[$class]);
            $visited[$class] = true;
        };

        foreach (array_keys($definitions) as $class) {
            $visit($class);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(
        string $owner,
        string $purpose,
        array $tables,
        array $prerequisites,
        string $mode,
        string $safety,
        array $naturalKeys,
        string $writeSemantics,
        string $overwriteRisk,
        string $idempotency,
        string $approval,
        array $environments
    ): array {
        return [
            'owner_domain' => $owner,
            'purpose' => $purpose,
            'tables_written' => $tables,
            'prerequisites' => $prerequisites,
            'execution_mode' => $mode,
            'safety_classification' => $safety,
            'natural_keys' => $naturalKeys,
            'write_semantics' => $writeSemantics,
            'operator_data_overwrite_risk' => $overwriteRisk,
            'idempotency' => $idempotency,
            'approval_requirements' => $approval,
            'environment_eligibility' => $environments,
        ];
    }
}
