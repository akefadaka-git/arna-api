<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Contracts;

interface ModelGatewayContract
{
    /**
     * @param list<array{role:string,content:string}> $messages
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function generate(array $messages, array $options = []): array;
}
