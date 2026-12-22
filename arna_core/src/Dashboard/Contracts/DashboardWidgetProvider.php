<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

/**
 * Read-only provider contract for one allow-listed dashboard widget source.
 *
 * Implementations must be registered by the server-side registry. A request
 * never selects a provider class or invokes this interface directly.
 */
interface DashboardWidgetProvider
{
    /** Stable provider key matching the manifest's provider identifier. */
    public function key(): string;

    /**
     * Produce a read-only result for an already-authorized, server-scoped context.
     *
     * Implementations must not mutate domain state, accept arbitrary SQL/table
     * selectors, resolve tenant identity from request input, or make permission
     * decisions. Timeouts and failures are bounded by the composition executor.
     */
    public function provide(DashboardWidgetProviderContext $context): DashboardWidgetProviderResult;
}
