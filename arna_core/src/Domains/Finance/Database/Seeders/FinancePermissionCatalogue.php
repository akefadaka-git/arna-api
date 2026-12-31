<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Finance\Database\Seeders;

/**
 * Canonical Finance-owned authorization capabilities.
 *
 * The platform permission catalogue composes these rows so that Finance
 * remains the source of truth for its permission names, categories and scopes.
 *
 * @phpstan-type PermissionRow array{
 *   slug:string,
 *   name_am:string,
 *   name_en:string,
 *   category:string,
 *   scope:string,
 *   is_system:bool
 * }
 */
final class FinancePermissionCatalogue
{
    /** @var list<array{slug:string,name_am:string,name_en:string,category:string,scope:string,is_system:bool}> */
    public const ROWS = [
        ['slug' => 'app.finance.access',  'name_am' => 'ፋይናንስ መድረስ',              'name_en' => 'Access Finance',  'category' => 'app_access', 'scope' => 'application', 'is_system' => false],
        ['slug' => 'finance.entity.view', 'name_am' => 'የሕጋዊ አካላትን ማየት', 'name_en' => 'View Legal Entities', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.entity.manage', 'name_am' => 'ሕጋዊ አካላትን ማስተዳደር', 'name_en' => 'Manage Legal Entities', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.account.view', 'name_am' => 'የሂሳብ መዝገብ ማየት', 'name_en' => 'View Chart of Accounts', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.account.manage', 'name_am' => 'የሂሳብ መዝገብ ማስተዳደር', 'name_en' => 'Manage Chart of Accounts', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.period.view', 'name_am' => 'የሂሳብ ጊዜዎችን ማየት', 'name_en' => 'View Accounting Periods', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.period.manage', 'name_am' => 'የሂሳብ ጊዜዎችን ማስተዳደር', 'name_en' => 'Manage Accounting Periods', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.journal.view', 'name_am' => 'የመዝገብ ማስታወሻዎችን ማየት', 'name_en' => 'View Journal Entries', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.journal.create', 'name_am' => 'የመዝገብ ማስታወሻ መፍጠር', 'name_en' => 'Create Journal Entries', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.journal.cancel', 'name_am' => 'የሂሳብ ረቂቅ ማስታወሻዎችን መሰረዝ', 'name_en' => 'Cancel Draft Journal Entries', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.journal.post', 'name_am' => 'የመዝገብ ማስታወሻ መለጠፍ', 'name_en' => 'Post Journal Entries', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.journal.reverse', 'name_am' => 'የመዝገብ ማስታወሻ መቀልበስ', 'name_en' => 'Reverse Journal Entries', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.report.view', 'name_am' => 'የፋይናንስ ሪፖርቶችን ማየት', 'name_en' => 'View Financial Reports', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.document.view', 'name_am' => 'የፋይናንስ ሰነድ ማስረጃዎችን ማየት', 'name_en' => 'View Finance Document Evidence', 'category' => 'documents', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.dimension.view', 'name_am' => 'የሂሳብ መለኪያዎችን ማየት', 'name_en' => 'View Accounting Dimensions', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.dimension.manage', 'name_am' => 'የሂሳብ መለኪያዎችን ማስተዳደር', 'name_en' => 'Manage Accounting Dimensions', 'category' => 'accounting', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.governance_settlement.configure', 'name_am' => 'የአስተዳደር ቅጣት ክፍያ ማዋቀር', 'name_en' => 'Configure Governance Settlements', 'category' => 'governance_settlement', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.governance_settlement.approve', 'name_am' => 'የአስተዳደር ቅጣት ክፍያ ማጽደቅ', 'name_en' => 'Approve Governance Settlements', 'category' => 'governance_settlement', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.governance_settlement.execute', 'name_am' => 'የአስተዳደር ቅጣት ክፍያ መፈጸም', 'name_en' => 'Execute Governance Settlements', 'category' => 'governance_settlement', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.ai.view', 'name_am' => 'የፋይናንስ አይአይ ማስረጃ ማየት', 'name_en' => 'View Finance Intelligence Evidence', 'category' => 'intelligence', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.ai.propose', 'name_am' => 'የፋይናንስ አይአይ ሀሳብ ማመንጨት', 'name_en' => 'Generate Finance AI Proposals', 'category' => 'intelligence', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.ai.approve', 'name_am' => 'የፋይናንስ አይአይ ሀሳቦችን መገምገም', 'name_en' => 'Review Finance AI Proposals', 'category' => 'intelligence', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.subledger.view', 'name_am' => 'የፋይናንስ የምንጭ ክስተቶችን ማየት', 'name_en' => 'View Finance Subledger Inbox', 'category' => 'integration', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.subledger.ingest', 'name_am' => 'የፋይናንስ የምንጭ ክስተት መቀበል', 'name_en' => 'Ingest Finance Subledger Events', 'category' => 'integration', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.integration.view', 'name_am' => 'የፋይናንስ ውህደት ጤና ማየት', 'name_en' => 'View Finance Integration Health', 'category' => 'integration', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.personal.dashboard.view', 'name_am' => 'የግል ፋይናንስ ዳሽቦርድ ማየት', 'name_en' => 'View Personal Finance Dashboard', 'category' => 'personal_finance', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.personal.transaction.view_own', 'name_am' => 'የራስን የፋይናንስ ግብይት ማየት', 'name_en' => 'View Own Financial Transactions', 'category' => 'personal_finance', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.personal.transaction.create_own', 'name_am' => 'የግል የፋይናንስ ግብይት መፍጠር', 'name_en' => 'Create Own Financial Transactions', 'category' => 'personal_finance', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.personal.transaction.update_own', 'name_am' => 'የራስን የፋይናንስ ግብይት ማዘመን', 'name_en' => 'Update Own Eligible Financial Transactions', 'category' => 'personal_finance', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.personal.transaction.submit_own', 'name_am' => 'የግል የፋይናንስ ግብይት ማስገባት', 'name_en' => 'Submit Own Eligible Financial Transactions', 'category' => 'personal_finance', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.personal.wallet.view_own', 'name_am' => 'የግል ዋሌት ማየት', 'name_en' => 'View Own Wallet', 'category' => 'personal_finance', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.personal.statement.view_own', 'name_am' => 'የግል የሂሳብ መግለጫ ማየት', 'name_en' => 'View Own Financial Statements', 'category' => 'personal_finance', 'scope' => 'tenant', 'is_system' => false],
        ['slug' => 'finance.personal.receipt.view_own', 'name_am' => 'የግል ደረሰኝ ማየት', 'name_en' => 'View Own Receipts', 'category' => 'personal_finance', 'scope' => 'tenant', 'is_system' => false],
    ];
}
