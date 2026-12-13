<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use DomainException;

final class ModelExecutionPolicy
{
    public function assertAllowed(int $inputTokens, int $outputTokens, float $estimatedCostEtb = 0.0): void
    {
        if (!(bool) config('arna_ai.execution.enabled', false)) {
            throw new DomainException('ARNA AI execution is disabled by the kill switch.');
        }

        if (!(bool) config('arna_ai.provider.enabled', false)) {
            throw new DomainException('ARNA AI provider execution is not approved.');
        }

        if (!(bool) config('arna_ai.provider.egress_enabled', false)) {
            throw new DomainException('ARNA AI outbound egress is disabled.');
        }

        $maxInput = max(0, (int) config('arna_ai.execution.max_input_tokens', 0));
        $maxOutput = max(0, (int) config('arna_ai.execution.max_output_tokens', 0));
        $approvedBudget = max(0.0, (float) config('arna_ai.execution.approved_budget_etb', 0));
        $configuredBudget = max(0.0, (float) config('arna_ai.execution.monthly_budget_etb', 0));

        if ($inputTokens < 0 || $outputTokens < 0 || $estimatedCostEtb < 0) {
            throw new DomainException('ARNA AI usage values cannot be negative.');
        }
        if ($inputTokens > $maxInput || $outputTokens > $maxOutput) {
            throw new DomainException('ARNA AI token limit exceeded.');
        }
        if ($approvedBudget <= 0.0) {
            throw new DomainException('ARNA AI has no approved execution budget.');
        }
        if ($estimatedCostEtb > min($approvedBudget, $configuredBudget)) {
            throw new DomainException('ARNA AI estimated cost exceeds the approved budget.');
        }
    }
}
