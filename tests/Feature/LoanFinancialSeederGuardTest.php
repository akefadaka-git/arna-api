<?php

declare(strict_types=1);

namespace Tests\Feature;

use LogicException;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductRulesPolicySeeder;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductsSeeder;
use Tests\TestCase;

final class LoanFinancialSeederGuardTest extends TestCase
{
    public function test_legacy_loan_product_seeder_fails_closed_without_writing_products(): void
    {
        $this->expectException(LogicException::class);
        (new LoanProductsSeeder())->run();
    }

    public function test_legacy_loan_policy_seeder_fails_closed_without_activating_financial_terms(): void
    {
        $this->expectException(LogicException::class);
        (new LoanProductRulesPolicySeeder())->run();
    }
}
