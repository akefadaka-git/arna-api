<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Dashboard\Services;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailure;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailureCode;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderResult;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderStatus;
use MaaleArna\Arna\Core\Dashboard\Exceptions\DashboardFamilyNotFoundException;
use MaaleArna\Arna\Core\Dashboard\Registry\DashboardFamilyRegistry;
use MaaleArna\Arna\Core\Dashboard\Registry\DashboardWidgetProviderRegistry;
use MaaleArna\Arna\Core\Dashboard\Security\DashboardFamilyAccessPolicy;
use Throwable;
final class DashboardFamilyCompositionService {
    public function __construct(
        private readonly DashboardFamilyRegistry $families,
        private readonly DashboardWidgetProviderRegistry $providers,
        private readonly DashboardFamilyAccessPolicy $access,
        private readonly DashboardWidgetProviderExecutor $executor,
        private readonly int $perProviderBudgetMs = 1200,
        private readonly int $familyBudgetMs = 2000,
    ) {}
    public function discover(User $user): array {
        $visible = [];
        foreach ($this->families->all() as $family) {
            $widgets = $this->access->visibleWidgets($user, $family);
            if ($widgets !== []) $visible[] = ['family_id' => $family['family_id'], 'visible_widget_count' => count($widgets)];
        }
        return ['contract_version' => '1.0.0', 'generated_at' => (new DateTimeImmutable('now'))->format(DATE_ATOM), 'families' => $visible];
    }
    public function compose(User $user, string $familyId): array {
        $family = $this->families->find($familyId);
        if ($family === null) throw new DashboardFamilyNotFoundException();
        $visible = $this->access->visibleWidgets($user, $family, true);
        if ($visible === []) throw new DashboardFamilyNotFoundException();
        $asOf = new DateTimeImmutable('now');
        $widgets = [];
        $deadline = hrtime(true) + ($this->familyBudgetMs * 1_000_000);
        foreach ($visible as $entry) {
            $definition = $entry['definition'];
            $maxAge = $definition['freshness']['max_age_seconds'];
            $lineage = $definition['lineage'];
            $provider = $this->providers->get($definition['provider']);
            if ($provider === null) {
                $widgets[] = $this->errorWidget($definition['id'], $maxAge, $lineage, 'PROVIDER_NOT_CONFIGURED', 'unavailable');
                continue;
            }
            try {
                $context = new DashboardWidgetProviderContext($entry['tenant_id'], null, null, $asOf);
                $remainingMs = (int) floor(($deadline - hrtime(true)) / 1_000_000);
                $budgetMs = min($this->perProviderBudgetMs, $remainingMs);
                if ($budgetMs < 1) {
                    throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Timeout);
                }
                $result = $this->executor->execute($provider, $context, $budgetMs);
                $widgets[] = $this->serializeResult($definition['id'], $maxAge, $lineage, $result, $asOf);
            } catch (DashboardWidgetProviderFailure $failure) {
                $widgets[] = $this->errorWidget($definition['id'], $maxAge, $lineage, $failure->failureCode->value);
            } catch (Throwable $failure) {
                Log::warning('Dashboard widget provider failed.', [
                    'family_id' => $familyId, 'widget_id' => $definition['id'],
                    'provider_key' => $definition['provider'], 'exception' => $failure::class,
                ]);
                $widgets[] = $this->errorWidget($definition['id'], $maxAge, $lineage, 'PROVIDER_FAILED');
            }
        }
        $statuses = array_column($widgets, 'status');
        $healthy = count(array_filter($statuses, static fn ($s) => in_array($s, ['available', 'empty', 'not_applicable'], true)));
        $unavailable = count(array_filter($statuses, static fn ($s) => in_array($s, ['unavailable', 'error'], true)));
        $status = match (true) {
            $healthy === count($statuses) => 'complete',
            $unavailable === count($statuses) => 'unavailable',
            default => 'partial',
        };
        return ['contract_version' => '1.0.0', 'family_id' => $family['family_id'], 'generated_at' => $asOf->format(DATE_ATOM), 'status' => $status, 'widgets' => $widgets];
    }
    private function serializeResult(string $id, int $maxAge, array $lineage, DashboardWidgetProviderResult $result, DateTimeImmutable $asOf): array {
        $observed = $result->observedAt;
        $stale = $result->status === DashboardWidgetProviderStatus::Available
            && $observed !== null && ($asOf->getTimestamp() - $observed->getTimestamp()) > $maxAge;
        $status = match ($result->status) {
            DashboardWidgetProviderStatus::Available => $stale ? 'stale' : 'available',
            DashboardWidgetProviderStatus::Empty => 'empty',
            DashboardWidgetProviderStatus::NotApplicable => 'not_applicable',
        };
        $widget = [
            'id' => $id, 'status' => $status,
            'freshness' => ['max_age_seconds' => $maxAge, 'observed_at' => $observed?->format(DATE_ATOM), 'is_stale' => $stale],
            'lineage' => $lineage,
        ];
        if ($result->status === DashboardWidgetProviderStatus::Available) $widget['value'] = $result->value;
        return $widget;
    }
    private function errorWidget(string $id, int $maxAge, array $lineage, string $code, string $status = 'error'): array {
        return [
            'id' => $id, 'status' => $status,
            'freshness' => ['max_age_seconds' => $maxAge, 'observed_at' => null, 'is_stale' => false],
            'lineage' => $lineage, 'error_code' => $code,
        ];
    }
}