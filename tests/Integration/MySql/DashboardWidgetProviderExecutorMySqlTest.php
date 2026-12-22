<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProvider;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderResult;
use MaaleArna\Arna\Core\Dashboard\Services\DashboardWidgetProviderExecutor;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class DashboardWidgetProviderExecutorMySqlTest extends TestCase
{
    #[Test]
    public function applies_mysql_select_budget_during_provider_execution_and_restores_pooled_session(): void
    {
        self::assertSame('mysql', DB::connection()->getDriverName());

        $before = (int) DB::selectOne('SELECT @@SESSION.max_execution_time AS value')->value;
        $provider = new class implements DashboardWidgetProvider {
            public ?int $observedBudget = null;

            public function key(): string
            {
                return 'test.mysql-timeout-budget';
            }

            public function provide(DashboardWidgetProviderContext $context): DashboardWidgetProviderResult
            {
                $this->observedBudget = (int) DB::selectOne('SELECT @@SESSION.max_execution_time AS value')->value;
                return DashboardWidgetProviderResult::available(
                    ['active_count' => 0],
                    new DateTimeImmutable('now'),
                );
            }
        };

        (new DashboardWidgetProviderExecutor())->execute(
            $provider,
            new DashboardWidgetProviderContext(7, null, null, new DateTimeImmutable('now')),
            750,
        );

        $after = (int) DB::selectOne('SELECT @@SESSION.max_execution_time AS value')->value;
        self::assertSame(750, $provider->observedBudget, 'Provider must execute under the requested native MySQL SELECT limit.');
        self::assertSame($before, $after, 'The pooled MySQL session limit must be restored after provider execution.');
    }
}
