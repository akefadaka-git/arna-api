<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Dashboard\Registry;
use InvalidArgumentException;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProvider;
final class DashboardWidgetProviderRegistry {
    private array $providers = [];
    public function __construct(iterable $providers = []) {
        foreach ($providers as $provider) {
            if (!$provider instanceof DashboardWidgetProvider) throw new InvalidArgumentException('Every dashboard provider must implement DashboardWidgetProvider.');
            $key = $provider->key();
            if (preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D', $key) !== 1) throw new InvalidArgumentException('Dashboard provider key is invalid.');
            if (isset($this->providers[$key])) throw new InvalidArgumentException('Dashboard provider keys must be unique.');
            $this->providers[$key] = $provider;
        }
        ksort($this->providers, SORT_STRING);
    }
    public function get(string $key): ?DashboardWidgetProvider { return $this->providers[$key] ?? null; }
    public function has(string $key): bool { return isset($this->providers[$key]); }
    public function keys(): array { return array_keys($this->providers); }
}