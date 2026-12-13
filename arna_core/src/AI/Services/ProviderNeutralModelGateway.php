<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use MaaleArna\Arna\Core\AI\Contracts\ModelGatewayContract;
use MaaleArna\Arna\Core\AI\Contracts\ModelTransportContract;

final class ProviderNeutralModelGateway implements ModelGatewayContract
{
    public function __construct(
        private readonly ModelExecutionPolicy $executionPolicy,
        private readonly ModelTransportContract $transport,
    ) {
    }

    public function generate(array $messages, array $options = []): array
    {
        $inputTokens = 0;
        foreach ($messages as $message) {
            $content = $message['content'] ?? null;
            $role = $message['role'] ?? null;
            if (! is_string($content) || ! is_string($role) || ! in_array($role, ['system', 'user', 'assistant'], true)) {
                throw new \InvalidArgumentException('Model message content must be a string.');
            }

            $inputTokens += (int) ceil(mb_strlen($content, 'UTF-8') / 4);
        }

        $outputTokens = (int) ($options['max_tokens'] ?? 0);
        $estimatedCostEtb = (float) ($options['estimated_cost_etb'] ?? 0.0);

        $this->executionPolicy->assertAllowed($inputTokens, $outputTokens, $estimatedCostEtb);

        // The transport is deliberately unavailable by default. No provider,
        // credentials, network client, or outbound endpoint is selected here.
        return $this->transport->complete($messages, $options);
    }
}
