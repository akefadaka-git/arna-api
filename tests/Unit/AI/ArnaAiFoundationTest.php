<?php

declare(strict_types=1);

namespace Tests\Unit\AI;

use DomainException;
use InvalidArgumentException;
use MaaleArna\Arna\Core\AI\Contracts\ModelTransportContract;
use MaaleArna\Arna\Core\AI\Registry\AgentDefinition;
use MaaleArna\Arna\Core\AI\Registry\AgentRegistry;
use MaaleArna\Arna\Core\AI\Services\DenyAllToolPermission;
use MaaleArna\Arna\Core\AI\Services\DisabledModelGateway;
use MaaleArna\Arna\Core\AI\Services\ModelExecutionPolicy;
use MaaleArna\Arna\Core\AI\Services\ProviderNeutralModelGateway;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tests\TestCase;

final class ArnaAiFoundationTest extends TestCase
{
    public function test_gateway_is_disabled_and_never_attempts_execution(): void
    {
        $this->expectException(ServiceUnavailableHttpException::class);

        (new DisabledModelGateway())->generate([
            ['role' => 'user', 'content' => 'hello'],
        ]);
    }

    public function test_provider_neutral_gateway_obeys_kill_switch_before_transport(): void
    {
        config()->set('arna_ai.execution.enabled', false);
        $transport = $this->createMock(ModelTransportContract::class);
        $transport->expects(self::never())->method('complete');

        $this->expectException(DomainException::class);

        (new ProviderNeutralModelGateway(new ModelExecutionPolicy(), $transport))->generate([
            ['role' => 'user', 'content' => 'hello'],
        ]);
    }

    public function test_provider_neutral_gateway_cannot_egress_without_provider_approval(): void
    {
        config()->set('arna_ai.execution.enabled', true);
        config()->set('arna_ai.provider.enabled', false);
        config()->set('arna_ai.provider.egress_enabled', false);
        $transport = $this->createMock(ModelTransportContract::class);
        $transport->expects(self::never())->method('complete');

        $this->expectException(DomainException::class);

        (new ProviderNeutralModelGateway(new ModelExecutionPolicy(), $transport))->generate([
            ['role' => 'user', 'content' => 'hello'],
        ]);
    }

    public function test_provider_neutral_gateway_cannot_egress_when_egress_gate_is_off(): void
    {
        config()->set('arna_ai.execution.enabled', true);
        config()->set('arna_ai.provider.enabled', true);
        config()->set('arna_ai.provider.egress_enabled', false);
        $transport = $this->createMock(ModelTransportContract::class);
        $transport->expects(self::never())->method('complete');

        $this->expectException(DomainException::class);

        (new ProviderNeutralModelGateway(new ModelExecutionPolicy(), $transport))->generate([
            ['role' => 'user', 'content' => 'hello'],
        ]);
    }

    public function test_zero_approved_budget_cannot_be_overridden_by_environment_budget(): void
    {
        config()->set('arna_ai.execution.enabled', true);
        config()->set('arna_ai.provider.enabled', true);
        config()->set('arna_ai.provider.egress_enabled', true);
        config()->set('arna_ai.execution.approved_budget_etb', 0.0);
        config()->set('arna_ai.execution.monthly_budget_etb', 100000.0);

        $this->expectException(DomainException::class);

        (new ModelExecutionPolicy())->assertAllowed(1, 1, 0.0);
    }

    public function test_tool_permissions_deny_by_default(): void
    {
        self::assertFalse((new DenyAllToolPermission())->allows('finance.read', [
            'tenant_id' => 1,
            'actor_id' => 2,
        ]));
    }

    public function test_agent_registry_rejects_duplicate_keys(): void
    {
        $agent = new AgentDefinition('finance_intelligence', 'Finance', 'Read-only finance analysis.');
        $this->expectException(InvalidArgumentException::class);

        new AgentRegistry([$agent, $agent]);
    }

    public function test_agent_registry_rejects_enabled_or_higher_autonomy_agents(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AgentDefinition('unsafe_agent', 'Unsafe', 'Must not activate.', enabled: true);
    }

    public function test_execution_policy_fails_closed_when_disabled(): void
    {
        config()->set('arna_ai.execution.enabled', false);

        $this->expectException(DomainException::class);

        (new ModelExecutionPolicy())->assertAllowed(10, 10, 0.0);
    }

    public function test_execution_policy_enforces_token_and_budget_bounds(): void
    {
        config()->set('arna_ai.execution.enabled', true);
        config()->set('arna_ai.provider.enabled', true);
        config()->set('arna_ai.provider.egress_enabled', true);
        config()->set('arna_ai.execution.approved_budget_etb', 2.0);
        config()->set('arna_ai.execution.max_input_tokens', 100);
        config()->set('arna_ai.execution.max_output_tokens', 50);
        config()->set('arna_ai.execution.monthly_budget_etb', 2.0);

        $this->expectException(DomainException::class);

        (new ModelExecutionPolicy())->assertAllowed(101, 10, 1.0);
    }
}
