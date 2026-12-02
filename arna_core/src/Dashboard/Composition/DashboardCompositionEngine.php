<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Composition;

use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetExecutionContext;
use MaaleArna\Arna\Core\Dashboard\Providers\WidgetProviderRegistry;
use Throwable;

final readonly class DashboardCompositionEngine
{
    public function __construct(private WidgetProviderRegistry $providers) {}

    /**
     * Compose only explicitly requested widget IDs. Missing, disabled,
     * unauthorized, incompatible, or failing providers produce sanitized
     * unavailable entries and never leak provider exceptions or raw details.
     *
     * @param list<string> $widgetIds
     * @return array{contract_version: string, widgets: list<array<string, mixed>>}
     */
    public function compose(array $widgetIds, WidgetExecutionContext $context): array
    {
        $widgets = [];

        foreach (array_values(array_unique($widgetIds)) as $widgetId) {
            $provider = $this->providers->enabled($widgetId);

            if ($provider === null) {
                $widgets[] = $this->unavailable($widgetId, 'PROVIDER_UNAVAILABLE');
                continue;
            }

            $contract = $provider->contract();
            $requiredPermissions = array_merge([$contract->permission], $contract->additionalPermissions);
            if (array_any($requiredPermissions, static fn (string $permission): bool => !$context->allows($permission))) {
                $widgets[] = $this->unavailable($widgetId, 'WIDGET_FORBIDDEN');
                continue;
            }

            try {
                $payload = $provider->provide($context);
                if ($payload->schemaVersion !== $contract->responseVersion) {
                    $widgets[] = $this->unavailable($widgetId, 'CONTRACT_VERSION_MISMATCH');
                    continue;
                }

                $widgets[] = [
                    'id' => $contract->id,
                    'contract_version' => $contract->version,
                    'schema_version' => $payload->schemaVersion,
                    'status' => 'available',
                    'generated_at' => $payload->generatedAt->format(DATE_ATOM),
                    'data' => $payload->data,
                ];
            } catch (Throwable) {
                $widgets[] = $this->unavailable($widgetId, 'PROVIDER_FAILED');
            }
        }

        return [
            'contract_version' => '1.0.0',
            'widgets' => $widgets,
        ];
    }

    /** @return array<string, mixed> */
    private function unavailable(string $widgetId, string $code): array
    {
        return [
            'id' => $widgetId,
            'status' => 'unavailable',
            'error' => ['code' => $code],
            'data' => null,
        ];
    }
}
