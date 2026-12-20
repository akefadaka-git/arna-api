<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Platform\Domains;

/** Frozen business-domain catalogue and separate cross-cutting platform capability inventory. */
final class DomainCatalogue
{
    public const STANDARD = 'ARNA-ESPPM-A1-SPEC-002';
    public const VERSION = '1.2.0';

    /** @return list<array{domain_code:string,slug:string,name_en:string,description:string,implementation_state:string}> */
    public static function domains(): array
    {
        $rows = [
            ['D01', 'corporate-strategy', 'Corporate Strategy & Enterprise Planning', 'Enterprise strategy, objectives and strategic planning.', 'planned'],
            ['D02', 'performance-management', 'Performance Management', 'Enterprise performance frameworks, measures and reviews.', 'planned'],
            ['D03', 'governance', 'Governance & Board Management', 'Corporate governance, board, committee and election records.', 'partial'],
            ['D04', 'enterprise-risk', 'Enterprise Risk Management', 'Enterprise risk identification, assessment, treatment and monitoring.', 'planned'],
            ['D05', 'compliance', 'Compliance Management', 'Regulatory obligations, controls, evidence and compliance monitoring.', 'planned'],
            ['D06', 'legal', 'Legal Management', 'Legal matters, agreements, obligations and legal records.', 'planned'],
            ['D07', 'project-programme-portfolio', 'Project, Programme & Portfolio Management', 'Project, programme and portfolio planning, delivery and control.', 'planned'],
            ['D08', 'organization', 'Organization Management', 'Organization structures, departments, positions and assignments.', 'partial'],
            ['D09', 'people-human-capital', 'People & Human Capital', 'People identity links, employment and human-capital lifecycle.', 'partial'],
            ['D10', 'shareholder-ownership', 'Shareholder & Ownership Management', 'Shareholder register, ownership, shareholding and certificates.', 'partial'],
            ['D11', 'finance-accounting', 'Finance & Accounting', 'Financial accounting, chart of accounts, journals and ledgers.', 'partial'],
            ['D12', 'treasury', 'Treasury Management', 'Cash, bank, liquidity and treasury operations.', 'planned'],
            ['D13', 'loan-credit', 'Loan & Credit Management', 'Credit products, loan lifecycle, servicing and loan subledgers.', 'partial'],
            ['D14', 'wallet-payment', 'Wallet & Payment Management', 'Wallet accounts, payment instructions and wallet transaction records.', 'partial'],
            ['D15', 'procurement', 'Procurement Management', 'Sourcing, requisitions, tenders, purchase orders and supplier contracts.', 'planned'],
            ['D16', 'inventory-supply-chain', 'Inventory & Supply Chain', 'Inventory, stock movement, warehousing and supply-chain operations.', 'planned'],
            ['D17', 'sales-marketing-crm', 'Sales, Marketing & CRM', 'Customer relationships, sales pipeline, campaigns and commercial orders.', 'planned'],
            ['D18', 'operations', 'Operations Management', 'Enterprise operational processes, service delivery and operational controls.', 'planned'],
            ['D19', 'assets-facilities', 'Assets & Facilities', 'Operational assets, facilities, maintenance and utilization.', 'planned'],
            ['D20', 'documents-records', 'Documents & Records', 'Document registry, records lifecycle, evidence and controlled issuance.', 'partial'],
            ['D21', 'communication', 'Communication', 'Announcements, conversations, messaging and communication delivery.', 'partial'],
            ['D22', 'calendar', 'Calendar', 'Events, appointments, reservations, reminders and scheduling.', 'partial'],
            ['D23', 'reporting-business-intelligence', 'Reporting & Business Intelligence', 'Governed reporting, analytics, dashboards and business intelligence.', 'planned'],
            ['D24', 'it-digital-systems', 'IT & Digital Systems', 'Enterprise IT services, digital systems and technology operations.', 'planned'],
            ['D25', 'investment-capital', 'Investment & Capital', 'Investment proposals, decisions, capital allocation and investment governance.', 'planned'],
            ['D26', 'business-development-partnerships', 'Business Development & Partnerships', 'Business development, strategic partnerships and partner lifecycle.', 'planned'],
            ['D27', 'mergers-acquisitions', 'Mergers & Acquisitions', 'Corporate development, due diligence and merger/acquisition transactions.', 'planned'],
            ['D28', 'product-service-innovation', 'Product, Service & Innovation', 'Product and service lifecycle, research and innovation portfolio.', 'planned'],
            ['D29', 'grants-funding', 'Grants & Funding', 'Grant programmes, funding applications, awards and donor obligations.', 'planned'],
            ['D30', 'enterprise-investment-asset-portfolio', 'Enterprise Investment Asset Portfolio', 'Investment asset holdings, valuations, custody and portfolio records.', 'planned'],
        ];
        return array_map(static fn (array $r): array => [
            'domain_code'=>$r[0], 'slug'=>$r[1], 'name_en'=>$r[2], 'description'=>$r[3], 'implementation_state'=>$r[4],
        ], $rows);
    }

    /** @return list<array{capability_key:string,name_en:string,description:string,implementation_state:string}> */
    public static function platformCapabilities(): array
    {
        $rows = [
            ['identity', 'Identity & Account Directory', 'Canonical user identity and account lifecycle shared across business domains.', 'partial'],
            ['authentication', 'Authentication & Session Security', 'Credential verification, sessions, device recognition, MFA and step-up authentication.', 'partial'],
            ['tenancy', 'Tenant Context & Isolation', 'Tenant resolution, membership, tenant boundaries and cross-tenant isolation.', 'partial'],
            ['authorization', 'Authorization & Policy Enforcement', 'Roles, permissions, application entry, scoped assignments and policy evaluation.', 'partial'],
            ['audit', 'Audit & Evidence', 'Actor-attributed, tenant-aware audit records and immutable evidence references.', 'partial'],
            ['security', 'Security Operations', 'Security events, throttling, verification, secrets handling and security controls.', 'partial'],
            ['localization', 'Localization & Calendar', 'Amharic-first localization, language preferences, Ethiopian calendar and timezone handling.', 'partial'],
            ['file-storage', 'File & Object Storage', 'Secure file metadata, storage abstraction, access controls, versioning and evidence links.', 'partial'],
            ['notifications', 'Notifications & Delivery', 'In-app notifications, delivery state, preferences and durable delivery workflows.', 'partial'],
            ['workflow', 'Workflow Orchestration', 'Reusable workflow state, approvals, transitions and authorization-aware actions.', 'partial'],
            ['integration', 'API & External Integration', 'Versioned API contracts, provider adapters, webhooks and integration lifecycle.', 'partial'],
            ['event-delivery', 'Domain Events & Outbox', 'Versioned domain events, transactional publication, retries and idempotent delivery.', 'partial'],
            ['observability', 'Observability & Diagnostics', 'Health, structured diagnostics, operational metrics and trace correlation.', 'partial'],
            ['administration', 'Platform Administration', 'Platform-level configuration, registries, administration and operational controls.', 'partial'],
            ['configuration', 'Configuration & Feature Governance', 'Validated platform and tenant configuration with controlled feature lifecycle.', 'partial'],
        ];
        return array_map(static fn (array $r): array => [
            'capability_key'=>$r[0], 'name_en'=>$r[1], 'description'=>$r[2], 'implementation_state'=>$r[3],
        ], $rows);
    }
}
