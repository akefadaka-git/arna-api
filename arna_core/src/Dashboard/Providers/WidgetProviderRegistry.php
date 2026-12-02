<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Providers;

use InvalidArgumentException;

final class WidgetProviderRegistry
{
    /** @var array<string, DashboardWidgetProvider> */
    private array $providers = [];

    /** @param iterable<DashboardWidgetProvider> $providers */
    public function __construct(iterable $providers = [])
    {
        foreach ($providers as $provider) {
            $key = $provider->contract()->id;
            if (isset($this->providers[$key])) {
                throw new InvalidArgumentException('Duplicate dashboard widget provider contract.');
            }

            $this->providers[$key] = $provider;
        }
    }

    public function enabled(string $widgetId): ?DashboardWidgetProvider
    {
        $provider = $this->providers[$widgetId] ?? null;

        return $provider !== null && $provider->enabled() ? $provider : null;
    }

    /** @return list<string> */
    public function registeredIds(): array
    {
        return array_keys($this->providers);
    }
}
