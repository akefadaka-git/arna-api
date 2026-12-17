<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Loan\Support;

/**
 * Canonical typed keys for loan_product_rules payloads; services must use constants instead of raw strings.
 *
 * @package MaaleArna\Arna\Core\Domains\Loan\Support
 * @version 1.0.0
 */
final class LoanPolicyKeys
{
    // 01. Top-level sections.

    /** Required interest-policy object; readers reject a missing section. */
    public const INTEREST_SECTION = 'interest';

    /** Required term-policy object for every loan product. */
    public const TERM_SECTION = 'term';

    /** Required arrears object; set ARREARS_ENABLED=false when penalties are disabled. */
    public const ARREARS_SECTION = 'arrears';

    /** Required collateral object; set COLLATERAL_REQUIRED=false for unsecured products. */
    public const COLLATERAL_SECTION = 'collateral';

    /** Fee schedule; an empty list means the product has no fees. */
    public const FEES_SECTION = 'fees';

    // 02. Interest sub-keys.
    //
    // Read by `LoanScheduleService` (A.23) and, for the annual rate,
    // by `LoanInterestAccrualService` (A.28). The A9 freeze fixes the
    // METHOD (declining balance, annual rate, monthly, Actual/365,
    // half-up, 4dp, BCMath); the values stored under these keys record
    // which method the product uses. A product whose payload records a
    // method that differs from A9's freeze is a data defect and must be
    // rejected by the reading service.
    // =========================================================================

    /** A9 requires 'declining_balance'. */
    public const INTEREST_BASIS = 'basis';

    /** A9 requires 'annual_percentage'. */
    public const INTEREST_RATE_REPRESENTATION = 'rate_representation';

    /** D135 requires 'annuity'. */
    public const INTEREST_COMPUTATION_METHOD = 'computation_method';

    /** A9 requires 'monthly'. */
    public const INTEREST_PERIODICITY = 'periodicity';

    /** A9 records 'actual_365'; used for future partial-period support. */
    public const INTEREST_DAY_COUNT = 'day_count';

    /** A9 requires 'half_up'. */
    public const INTEREST_ROUNDING = 'rounding';

    /** A9 requires 4 decimal places (DECIMAL(20,4)). */
    public const INTEREST_PRECISION = 'precision';

    /** Non-negative decimal fraction; product catalogue owns the permitted rate range. */
    public const INTEREST_ANNUAL_RATE = 'annual_rate';

    // 03. Term sub-keys.
    //
    // Read by `LoanApplicationService` (A.24) at request-validation time
    // and by `LoanScheduleService` (A.23) at schedule-generation time.
    // D132 freezes the unit (`months`) and the frequency (`monthly`);
    // the specific bounds and grace periods are product policy data.
    // =========================================================================

    /** Minimum loan term in months; must be at least 1. */
    public const TERM_MIN_MONTHS = 'min_months';

    /** Maximum loan term in months; must be at least TERM_MIN_MONTHS. */
    public const TERM_MAX_MONTHS = 'max_months';

    /** D132 requires 'monthly' repayment frequency. */
    public const TERM_FREQUENCY = 'frequency';

    /** Leading installments without principal repayment; 0 disables principal grace. */
    public const TERM_PRINCIPAL_GRACE_MONTHS = 'principal_grace_months';

    /** Leading installments without interest payment; 0 disables interest grace. */
    public const TERM_INTEREST_GRACE_MONTHS = 'interest_grace_months';

    // 04. Arrears sub-keys.
    //
    // Read by `LoanArrearsService` (A.29) when the
    // `DetectArrearsCommand` (A.88) runs. D133 freezes the FORM (a
    // penalty/late-charge obligation, no compounding, no
    // capitalization); the specific rate, grace threshold, and cap are
    // product policy data.
    // =========================================================================

    /** When false, arrears detection skips loans under this product. */
    public const ARREARS_ENABLED = 'enabled';

    /** Decimal fraction applied to the arrearage basis when arrears are enabled. */
    public const ARREARS_PENALTY_RATE = 'penalty_rate';

    /** Days after due date before arrears; 0 means no grace. */
    public const ARREARS_GRACE_DAYS = 'grace_days';

    /** D133 requires 'overdue_installment'. */
    public const ARREARS_BASIS = 'basis';

    /** Maximum penalty per overdue installment; null means uncapped. */
    public const ARREARS_CAP = 'cap';

    // 05. Collateral sub-keys.
    //
    // Read by `LoanCollateralService` (A.33) at registration time, to
    // validate that a proposed collateral is consistent with the
    // product's collateral policy. A10 freezes the optionality and the
    // product-configurability of collateral; the specific requirements
    // are product policy data.
    // =========================================================================

    /** When true, collateral is required before loan approval or disbursement. */
    public const COLLATERAL_REQUIRED = 'required';

    /** Allowed CollateralType values; an empty list is invalid when collateral is required. */
    public const COLLATERAL_PERMITTED_TYPES = 'permitted_types';

    /** Minimum collateral-to-principal ratio; null means no ratio requirement. */
    public const COLLATERAL_COVERAGE_RATIO = 'coverage_ratio';

    // 06. Fees sub-keys.
    //
    // Read by `LoanDisbursementService` (A.26) at disbursement time, to
    // record one fee obligation per entry in the `FEES_SECTION` list.
    // D130 places fees in the product catalogue; the specific fee
    // entries are product policy data.
    //
    // Each entry of the `FEES_SECTION` list is an object with the keys
    // declared below. A malformed entry (missing a required key,
    // wrong-typed value) is a data defect.
    // =========================================================================

    /** Stable product-catalogue identifier for a fee. */
    public const FEES_CODE = 'code';

    /** Positive decimal fee amount recorded as a Wallet fee obligation. */
    public const FEES_AMOUNT = 'amount';

    /** Wallet obligation component; Phase 2C records fees as 'fee'. */
    public const FEES_COMPONENT = 'component';

    // 07. Non-instantiability.

    /**
     * Private constructor.
     *
     * The class is a registry of constants; there is nothing to
     * instantiate. Declaring the constructor `private` prevents
     * `new LoanPolicyKeys()` at the language level. The `final` class
     * modifier prevents subclassing, which would be an obscure way to
     * introduce an unrelated constant namespace under the same name.
     *
     * @codeCoverageIgnore
     */
    private function __construct()
    {
        // Intentionally empty. Never reached.
    }
}