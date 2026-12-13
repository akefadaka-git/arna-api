<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Contracts;

interface ModelTransportContract
{
    /**
     * Provider-neutral transport boundary. Implementations must be registered
     * only after provider, egress, budget, and security approval.
     *
     * @param list<array{role:string,content:string}> $messages
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function complete(array $messages, array $options = []): array;
}
