<?php

declare(strict_types=1);

/**
 * Finance approval prerequisites. This register defines evidence requirements,
 * not the legal identity of the approving body. Each authority route remains
 * unresolved until certified corporate instruments and adopted resolutions
 * establish the competent organ and any valid delegation.
 */
return [
    'corporate_authority' => [
        'title' => 'Corporate authority and financial delegation',
        'authority_route' => 'Competent corporate organ established by certified operative Memorandum/Articles/bylaws and current adopted resolutions; no default approver.',
        'required_evidence' => ['certified_operative_instruments', 'current_adopted_resolution', 'signing_and_delegation_schedule', 'legal_or_company_secretary_verification'],
    ],
    'accounting_basis' => [
        'title' => 'Accounting basis and reporting framework',
        'authority_route' => 'Corporate authority verified under corporate_authority; technical or management roles cannot self-approve.',
        'required_evidence' => ['accounting_policy', 'framework_applicability_assessment', 'adoption_resolution'],
    ],
    'chart_of_accounts' => [
        'title' => 'Chart of Accounts and account classifications',
        'authority_route' => 'Competent accounting-policy approving body established by the verified corporate authority record.',
        'required_evidence' => ['coa_version_and_hash', 'account_classification_schedule', 'control_account_schedule', 'adoption_resolution'],
    ],
    'legal_entity_mapping' => [
        'title' => 'Legal-entity and tenant-to-entity mapping',
        'authority_route' => 'Competent corporate authority plus verified legal-entity source records.',
        'required_evidence' => ['entity_register', 'tenant_entity_mapping', 'source_documents', 'approval_resolution'],
    ],
    'currency_fx' => [
        'title' => 'Functional/reporting currency, precision, rounding and FX',
        'authority_route' => 'Competent accounting-policy approving body; any statutory constraints independently verified.',
        'required_evidence' => ['currency_policy', 'precision_and_rounding_schedule', 'fx_policy', 'adoption_resolution'],
    ],
    'fiscal_calendar' => [
        'title' => 'Accounting basis, fiscal year and period governance',
        'authority_route' => 'Competent accounting-policy approving body; statutory filing calendar reconciled.',
        'required_evidence' => ['fiscal_calendar_policy', 'period_close_and_reopen_authority', 'adoption_resolution'],
    ],
    'tax_statutory' => [
        'title' => 'Ethiopian tax and statutory accounting treatment',
        'authority_route' => 'Qualified Ethiopian tax review plus corporate adoption by the verified competent body.',
        'required_evidence' => ['current_tax_review', 'tax_classification_schedule', 'statutory_reporting_rules', 'adoption_resolution'],
    ],
    'journal_governance' => [
        'title' => 'Journal preparation, review, approval, posting and reversal authority',
        'authority_route' => 'Financial delegation established by certified instruments and adopted resolutions; segregation-of-duties rules separately approved.',
        'required_evidence' => ['journal_authority_matrix', 'maker_checker_rules', 'posting_and_reversal_delegation', 'adoption_resolution'],
    ],
    'loan_accounting' => [
        'title' => 'Loan principal, interest, penalties, impairment and write-off',
        'authority_route' => 'Competent accounting-policy approving body following applicable legal, tax and prudential review.',
        'required_evidence' => ['loan_accounting_policy', 'impairment_methodology', 'tax_and_regulatory_review', 'adoption_resolution'],
    ],
    'shareholder_accounting' => [
        'title' => 'Share capital, share premium, subscriptions, transfers and dividends',
        'authority_route' => 'Competent corporate organ under operative instruments; reserved shareholder matters require the relevant General Assembly resolution.',
        'required_evidence' => ['share_capital_policy', 'subscription_and_settlement_rules', 'dividend_policy', 'relevant_resolutions'],
    ],
    'opening_balance_reconciliation' => [
        'title' => 'Opening balances, cutover and source-to-GL control totals',
        'authority_route' => 'Financial delegation and sign-off authority verified first; source owners and independent reviewers formally designated.',
        'required_evidence' => ['approved_cutover_date', 'source_registers', 'opening_balance_schedule', 'source_control_totals', 'signed_reconciliation'],
    ],
];
