<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Authorization\ExecutiveOverviewAccessPolicy;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Composition\DashboardCompositionEngine;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetExecutionContext;
use MaaleArna\Arna\Core\Dashboard\Providers\ExecutiveFinanceTrialBalanceProvider;
use MaaleArna\Arna\Core\Dashboard\Providers\ExecutiveTenantPermissionResolver;
use MaaleArna\Arna\Core\Dashboard\Providers\ExecutiveWorkforceProvider;
use MaaleArna\Arna\Core\Dashboard\Providers\WidgetProviderRegistry;
use MaaleArna\Arna\Core\Dashboard\Registry\DashboardAudienceRegistry;
use MaaleArna\Arna\Core\Dashboard\Registry\DashboardFamilyRegistry;
use MaaleArna\Arna\Core\Domains\Finance\Contracts\FinancialReportContract;
use MaaleArna\Arna\Core\Domains\People\Services\WorkforceAggregateProvider;

final readonly class DashboardCompositionController
{
    public function __construct(
        private DashboardFamilyRegistry $families,
        private DashboardAudienceRegistry $audiences,
        private ExecutiveOverviewAccessPolicy $executiveAudience,
        private ExecutiveTenantPermissionResolver $permissions,
        private FinancialReportContract $financialReports,
        private WorkforceAggregateProvider $workforce,
    ) {}

    public function show(Request $request, string $family): JsonResponse
    {
        $user = $request->user();
        $tenantId = arna_tenant_id();

        if (!$user instanceof User || $tenantId === null) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'TENANT_REQUIRED', 'message' => 'A verified tenant context is required.'],
            ], 400)->header('Cache-Control', 'private, no-store');
        }

        $familyDefinition = $this->families->find($family);
        $audienceDefinition = $this->audiences->find($family);

        // Never reveal whether a disabled family has data or providers.
        if ($familyDefinition === null || !$familyDefinition['enabled'] || $audienceDefinition === null
            || $audienceDefinition['activation_state'] !== 'enabled' || $family !== 'DB02') {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'DASHBOARD_UNAVAILABLE', 'message' => 'This dashboard is not available.'],
            ], 404)->header('Cache-Control', 'private, no-store');
        }

        if (!$this->executiveAudience->allows($user, (int) $tenantId)) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'AUTH_PERMISSION_DENIED', 'message' => 'You are not authorized to perform this action.'],
            ], 403)->header('Cache-Control', 'private, no-store');
        }

        $validated = $request->validate([
            'widgets' => ['sometimes', 'array', 'max:12'],
            'widgets.*' => ['string', 'min:3', 'max:80'],
        ]);

        $widgetIds = $validated['widgets'] ?? [
            'finance.trial_balance',
            'people.workforce.active',
        ];

        $context = new WidgetExecutionContext(
            (int) $tenantId,
            (int) $user->id,
            in_array($user->locale, ['am', 'en'], true) ? $user->locale : 'am',
            $this->permissions->resolve($user, (int) $tenantId),
        );

        $providers = new WidgetProviderRegistry([
            new ExecutiveFinanceTrialBalanceProvider($this->financialReports),
            new ExecutiveWorkforceProvider($this->workforce),
        ]);
        $composition = (new DashboardCompositionEngine($providers))->compose($widgetIds, $context);

        return response()->json([
            'success' => true,
            'data' => [
                'family_id' => 'DB02',
                'audience_key' => 'executive',
                'generated_at' => now()->toIso8601String(),
                ...$composition,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }
}
