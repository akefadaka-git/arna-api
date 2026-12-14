<?php
declare(strict_types=1);
namespace Tests\Unit\Dashboard;
use DateTimeImmutable;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardFamilyManifestValidator;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProvider;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailure;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailureCode;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderResult;
use MaaleArna\Arna\Core\Dashboard\Exceptions\DashboardFamilyNotFoundException;
use MaaleArna\Arna\Core\Dashboard\Registry\DashboardFamilyRegistry;
use MaaleArna\Arna\Core\Dashboard\Registry\DashboardWidgetProviderRegistry;
use MaaleArna\Arna\Core\Dashboard\Security\DashboardFamilyAccessPolicy;
use MaaleArna\Arna\Core\Dashboard\Services\DashboardFamilyCompositionService;
use MaaleArna\Arna\Core\Dashboard\Services\DashboardWidgetProviderExecutor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
final class DashboardFamilyCompositionServiceTest extends TestCase {
    #[Test] public function missing_provider_is_unavailable_and_sanitized(): void {
        $r = $this->service(new DashboardWidgetProviderRegistry([]))->compose(new User(), 'db02.executive');
        self::assertSame('unavailable', $r['status']);
        self::assertSame('PROVIDER_NOT_CONFIGURED', $r['widgets'][0]['error_code']);
        self::assertArrayNotHasKey('value', $r['widgets'][0]);
    }
    #[Test] public function stale_data_keeps_value_and_marks_freshness(): void {
        $p = new class implements DashboardWidgetProvider {
            public function key(): string { return 'people.workforce.active'; }
            public function provide(DashboardWidgetProviderContext $context): DashboardWidgetProviderResult {
                return DashboardWidgetProviderResult::available(['revenue' => 125], new DateTimeImmutable('-2 hours'));
            }
        };
        $r = $this->service(new DashboardWidgetProviderRegistry([$p]))->compose(new User(), 'db02.executive');
        self::assertSame('stale', $r['widgets'][0]['status']);
        self::assertSame(['revenue' => 125], $r['widgets'][0]['value']);
        self::assertTrue($r['widgets'][0]['freshness']['is_stale']);
        self::assertSame('partial', $r['status']);
    }
    #[Test] public function provider_failure_exposes_only_allowlisted_code(): void {
        $p = new class implements DashboardWidgetProvider {
            public function key(): string { return 'people.workforce.active'; }
            public function provide(DashboardWidgetProviderContext $context): DashboardWidgetProviderResult {
                throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Timeout, new \RuntimeException('secret SQL must not leak'));
            }
        };
        $r = $this->service(new DashboardWidgetProviderRegistry([$p]))->compose(new User(), 'db02.executive');
        self::assertSame('error', $r['widgets'][0]['status']);
        self::assertSame('PROVIDER_TIMEOUT', $r['widgets'][0]['error_code']);
        self::assertArrayNotHasKey('message', $r['widgets'][0]);
    }
    #[Test] public function unknown_family_throws_canonical_not_found(): void {
        $this->expectException(DashboardFamilyNotFoundException::class);
        $this->service(new DashboardWidgetProviderRegistry([]))->compose(new User(), 'db99.unknown');
    }
    private function service(DashboardWidgetProviderRegistry $providers): DashboardFamilyCompositionService {
        $policy = new class extends DashboardFamilyAccessPolicy {
            public function __construct() {}
            public function visibleWidgets(User $user, array $manifest, bool $strictTenant = false): array {
                return array_map(static fn ($w) => ['definition' => $w, 'tenant_id' => 7], $manifest['widgets']);
            }
        };
        $manifest = ['schema_version' => '1.1.0', 'family_id' => 'db02.executive', 'entry_permission' => 'dashboard.executive.view', 'audiences' => ['ceo'], 'widgets' => [[
            'id' => 'people.workforce.active', 'provider' => 'people.workforce.active', 'permission' => 'people.workforce.view',
            'audiences' => ['ceo'], 'scope' => ['tenant' => 'required', 'legal_entity' => 'not_applicable', 'currency' => 'not_applicable'],
            'freshness' => ['max_age_seconds' => 60], 'cache' => ['mode' => 'private_no_store'], 'empty_state' => 'unavailable',
            'lineage' => ['domain' => 'people', 'source_key' => 'workforce.active_employee_count', 'calculation_version' => 'v1'],
        ]]];
        return new DashboardFamilyCompositionService(new DashboardFamilyRegistry([$manifest], new DashboardFamilyManifestValidator()), $providers, $policy, new DashboardWidgetProviderExecutor(false));
    }
}