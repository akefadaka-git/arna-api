<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Services;

use InvalidArgumentException;
use LogicException;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProvider;

/**
 * Server-owned allow-list of typed widget providers.
 *
 * Providers are registered by trusted application composition, never by a
 * request, manifest value, class name, or container binding supplied by a client.
 */
final class DashboardWidgetProviderRegistry
{
    /** @var array<string, DashboardWidgetProvider> */
    private array $providers = [];

    /** @var array<string, true> */
    private array $registeredKeys = [];

    /** @param iterable<DashboardWidgetProvider> $providers */
    public function __construct(iterable $providers = [])
    {
        foreach ($providers as $provider) {
            $this->register($provider);
        }
    }

    public function register(DashboardWidgetProvider $provider, bool $enabled = true): void
    {
        $key = $provider->key();
        if (preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D', $key) !== 1) {
            throw new InvalidArgumentException('Dashboard provider key has an invalid format.');
        }

        if (isset($this->registeredKeys[$key])) {
            throw new LogicException('Dashboard provider key is already registered.');
        }

        $this->registeredKeys[$key] = true;
        if ($enabled) {
            $this->providers[$key] = $provider;
        }
    }

    public function resolve(string $key): ?DashboardWidgetProvider
    {
        if (preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D', $key) !== 1) {
            return null;
        }

        return $this->providers[$key] ?? null;
    }

    public function isEnabled(string $key): bool
    {
        return $this->resolve($key) !== null;
    }
}
