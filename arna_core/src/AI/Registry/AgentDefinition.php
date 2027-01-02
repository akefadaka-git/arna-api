<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Registry;

use InvalidArgumentException;

final readonly class AgentDefinition
{
    /**
     * @param list<string> $tools
     * @param list<string> $domains
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $description,
        public array $tools = [],
        public array $domains = [],
        public bool $enabled = false,
        public string $autonomyLevel = 'L0',
    ) {
        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/', $key)) {
            throw new InvalidArgumentException('Invalid ARNA AI agent key.');
        }
        if ($name === '' || $description === '') {
            throw new InvalidArgumentException('Agent name and description are required.');
        }
        if ($enabled || $autonomyLevel !== 'L0') {
            throw new InvalidArgumentException('Agents must remain disabled at L0 in this foundation.');
        }
    }
}
