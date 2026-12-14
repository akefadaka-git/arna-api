<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProvider;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailure;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailureCode;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderResult;
use Throwable;

/** Bounds provider SELECTs on MySQL and enforces a monotonic request deadline. */
final class DashboardWidgetProviderExecutor
{
    public function __construct(private readonly bool $enforceDatabaseTimeouts = true) {}

    public function execute(DashboardWidgetProvider $provider, DashboardWidgetProviderContext $context, int $budgetMilliseconds): DashboardWidgetProviderResult
    {
        if ($budgetMilliseconds < 1) {
            throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Timeout);
        }

        $started = hrtime(true);
        $connection = null;
        $previousMysqlLimit = null;
        if ($this->enforceDatabaseTimeouts) {
            $connection = DB::connection();
            if ($connection->getDriverName() !== 'mysql') {
                // Do not run a blocking provider where the configured driver has no enforced native query timeout.
                throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Failed);
            }
            $row = $connection->selectOne('SELECT @@SESSION.max_execution_time AS value');
            $previousMysqlLimit = (int) ($row->value ?? 0);
            $connection->statement('SET SESSION max_execution_time = '.(int) $budgetMilliseconds);
        }

        try {
            if ((hrtime(true) - $started) > ($budgetMilliseconds * 1_000_000)) {
                throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Timeout);
            }
            $result = $provider->provide($context);
            if ((hrtime(true) - $started) > ($budgetMilliseconds * 1_000_000)) {
                throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Timeout);
            }
            return $result;
        } catch (DashboardWidgetProviderFailure $failure) {
            throw $failure;
        } catch (QueryException $failure) {
            $driverCode = (string) ($failure->errorInfo[1] ?? '');
            $sqlState = (string) ($failure->errorInfo[0] ?? '');
            if ($driverCode === '3024' || $sqlState === '70100') {
                throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Timeout, $failure);
            }
            throw $failure;
        } catch (Throwable $failure) {
            throw $failure;
        } finally {
            if ($connection !== null && $previousMysqlLimit !== null) {
                $connection->statement('SET SESSION max_execution_time = '.max(0, $previousMysqlLimit));
            }
        }
    }
}
