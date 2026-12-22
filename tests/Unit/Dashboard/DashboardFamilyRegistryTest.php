<?php
declare(strict_types=1);
namespace Tests\Unit\Dashboard;
use InvalidArgumentException;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardFamilyManifestValidator;
use MaaleArna\Arna\Core\Dashboard\Registry\DashboardFamilyRegistry;
use MaaleArna\Arna\Core\Dashboard\Registry\DashboardWidgetProviderRegistry;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProvider;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderResult;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
final class DashboardFamilyRegistryTest extends TestCase {
    #[Test] public function validates_and_sorts_manifests(): void {
        $registry = new DashboardFamilyRegistry([$this->manifest('db03.board'), $this->manifest('db02.executive')], new DashboardFamilyManifestValidator());
        self::assertSame(['db02.executive', 'db03.board'], array_column($registry->all(), 'family_id'));
        self::assertSame('db02.executive', $registry->find('db02.executive')['family_id']);
        self::assertNull($registry->find('db99.unknown'));
    }
    #[Test] public function rejects_duplicate_family_ids(): void {
        $m = $this->manifest('db02.executive');
        $this->expectException(InvalidArgumentException::class);
        new DashboardFamilyRegistry([$m, $m], new DashboardFamilyManifestValidator());
    }
    #[Test] public function rejects_duplicate_provider_keys(): void {
        $p = new class implements DashboardWidgetProvider {
            public function key(): string { return 'executive.overview'; }
            public function provide(DashboardWidgetProviderContext $context): DashboardWidgetProviderResult { return DashboardWidgetProviderResult::notApplicable(); }
        };
        $this->expectException(InvalidArgumentException::class);
        new DashboardWidgetProviderRegistry([$p, $p]);
    }
    private function manifest(string $id): array {
        return ['schema_version' => '1.1.0', 'family_id' => $id, 'entry_permission' => 'dashboard.executive.view', 'audiences' => ['ceo'], 'widgets' => [[
            'id' => 'executive.overview', 'provider' => 'executive.overview', 'permission' => 'dashboard.executive.view',
            'audiences' => ['ceo'], 'scope' => ['tenant' => 'required', 'legal_entity' => 'not_applicable', 'currency' => 'not_applicable'],
            'freshness' => ['max_age_seconds' => 300], 'cache' => ['mode' => 'private_no_store'], 'empty_state' => 'unavailable',
            'lineage' => ['domain' => 'executive', 'source_key' => 'overview', 'calculation_version' => 'v1'],
        ]]];
    }
}