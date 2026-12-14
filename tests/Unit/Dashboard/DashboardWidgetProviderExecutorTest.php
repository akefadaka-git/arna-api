<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use DateTimeImmutable;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProvider;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailure;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailureCode;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderResult;
use MaaleArna\Arna\Core\Dashboard\Services\DashboardWidgetProviderExecutor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DashboardWidgetProviderExecutorTest extends TestCase
{
    #[Test]
    public function monotonic_budget_rejects_a_provider_that_returns_after_its_deadline(): void
    {
        $provider = new class implements DashboardWidgetProvider {
            public function key(): string { return 'test.slow'; }
            public function provide(DashboardWidgetProviderContext $context): DashboardWidgetProviderResult
            {
                usleep(15_000);
                return DashboardWidgetProviderResult::available(['ok' => true], new DateTimeImmutable('now'));
            }
        };

        $this->expectException(DashboardWidgetProviderFailure::class);
        $this->expectExceptionMessage('Dashboard widget provider failed.');
        (new DashboardWidgetProviderExecutor(false))->execute(
            $provider,
            new DashboardWidgetProviderContext(7, null, null, new DateTimeImmutable('now')),
            1,
        );
    }

    #[Test]
    public function provider_result_is_returned_when_it_completes_within_budget(): void
    {
        $provider = new class implements DashboardWidgetProvider {
            public function key(): string { return 'test.fast'; }
            public function provide(DashboardWidgetProviderContext $context): DashboardWidgetProviderResult
            {
                return DashboardWidgetProviderResult::available(['active_count' => 3], new DateTimeImmutable('now'));
            }
        };

        $result = (new DashboardWidgetProviderExecutor(false))->execute(
            $provider,
            new DashboardWidgetProviderContext(7, null, null, new DateTimeImmutable('now')),
            100,
        );

        self::assertSame(['active_count' => 3], $result->value);
    }

    #[Test]
    public function expired_family_budget_fails_before_provider_execution(): void
    {
        $provider = new class implements DashboardWidgetProvider {
            public function key(): string { return 'test.never'; }
            public function provide(DashboardWidgetProviderContext $context): DashboardWidgetProviderResult
            {
                self::fail('Provider must not execute after the budget expires.');
            }
        };

        $this->expectException(DashboardWidgetProviderFailure::class);
        (new DashboardWidgetProviderExecutor(false))->execute(
            $provider,
            new DashboardWidgetProviderContext(7, null, null, new DateTimeImmutable('now')),
            0,
        );
    }
}
