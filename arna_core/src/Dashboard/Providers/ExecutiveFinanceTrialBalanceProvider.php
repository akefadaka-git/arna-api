<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Providers;

use DateTimeImmutable;
use Illuminate\Support\Facades\Gate;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetContract;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetExecutionContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetPayload;
use MaaleArna\Arna\Core\Domains\Finance\Contracts\FinancialReportContract;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;

final readonly class ExecutiveFinanceTrialBalanceProvider implements DashboardWidgetProvider
{
    public function __construct(private FinancialReportContract $reports) {}

    public function contract(): WidgetContract
    {
        return new WidgetContract('finance.trial_balance', '1.0.0', 'finance', '1.0.0', 'finance.report.view', 'sensitive', ['finance.entity.view']);
    }

    public function enabled(): bool
    {
        return true;
    }

    public function provide(WidgetExecutionContext $context): WidgetPayload
    {
        $user = User::query()->find($context->actorId);
        if ($user === null || !$context->allows('finance.entity.view')) {
            return new WidgetPayload('1.0.0', new DateTimeImmutable(), ['entities' => []]);
        }

        $entities = [];
        $records = LegalEntity::query()
            ->where('tenant_id', $context->tenantId)
            ->orderBy('code')
            ->get();

        foreach ($records as $entity) {
            if (!Gate::forUser($user)->allows('view', $entity)) {
                continue;
            }

            $report = $this->reports->trialBalance(
                $context->tenantId,
                (int) $entity->id,
                now()->toDateString(),
            );

            if ($report['accounts']->isEmpty()) {
                continue;
            }

            $entities[] = [
                'entity' => [
                    'code' => (string) $entity->code,
                    'name_am' => (string) $entity->name_am,
                    'name_en' => (string) $entity->name_en,
                ],
                'as_of' => $report['as_of'],
                'currency' => $report['currency'],
                'value' => $report['summary'],
            ];
        }

        return new WidgetPayload('1.0.0', new DateTimeImmutable(), ['entities' => $entities]);
    }
}
