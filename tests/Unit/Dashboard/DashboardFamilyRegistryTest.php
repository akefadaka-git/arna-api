<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use MaaleArna\Arna\Core\Dashboard\Registry\DashboardFamilyRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DashboardFamilyRegistryTest extends TestCase
{
    #[Test]
    public function it_exposes_exactly_the_30_canonical_dashboard_family_ids(): void
    {
        $registry = new DashboardFamilyRegistry();
        $families = $registry->all();

        $this->assertCount(30, $families);
        $this->assertSame(
            array_map(static fn (int $number): string => sprintf('DB%02d', $number), range(1, 30)),
            array_column($families, 'id'),
        );
        $this->assertSame(30, count(array_unique(array_column($families, 'key'))));
    }

    #[Test]
    public function every_family_has_a_complete_non_granting_catalogue_contract(): void
    {
        $registry = new DashboardFamilyRegistry();

        foreach ($registry->all() as $family) {
            $this->assertSame(
                ['id', 'key', 'label_key', 'description_key', 'delivery_status', 'enabled', 'entry_permission', 'route_path'],
                array_keys($family),
            );
            $this->assertMatchesRegularExpression('/^DB[0-9]{2}$/', $family['id']);
            $this->assertNotSame('', $family['key']);
            $this->assertNotSame('', $family['label_key']);
            $this->assertNotSame('', $family['description_key']);
            $this->assertContains($family['delivery_status'], ['proposed', 'partial']);
            $this->assertSame($family['enabled'], $family['id'] === 'DB02', 'Only the existing Executive Overview compatibility slice may be enabled.');
        }
    }

    #[Test]
    public function executive_overview_retains_its_frozen_entry_permission_and_route(): void
    {
        $family = (new DashboardFamilyRegistry())->find('DB02');

        $this->assertNotNull($family);
        $this->assertSame('executive', $family['key']);
        $this->assertSame('dashboard.executive.view', $family['entry_permission']);
        $this->assertTrue($family['enabled']);
        $this->assertSame('/executive-overview', $family['route_path']);
    }

    #[Test]
    public function family_keys_follow_the_canonical_catalogue_names(): void
    {
        $registry = new DashboardFamilyRegistry();

        $this->assertSame('risk-management', $registry->find('DB11')['key']);
        $this->assertSame('notifications-communication', $registry->find('DB13')['key']);
        $this->assertSame('election', $registry->find('DB21')['key']);
        $this->assertSame('hr-workforce', $registry->find('DB25')['key']);
        $this->assertSame('admin', $registry->find('DB08')['key']);
    }

    #[Test]
    public function unknown_families_are_not_resolved(): void
    {
        $this->assertNull((new DashboardFamilyRegistry())->find('DB31'));
        $this->assertNull((new DashboardFamilyRegistry())->find('D08'));
    }

    #[Test]
    public function only_the_existing_executive_compatibility_slice_is_enabled(): void
    {
        $enabled = (new DashboardFamilyRegistry())->enabled();
        $this->assertCount(1, $enabled);
        $this->assertSame(['DB02'], array_column($enabled, 'id'));
    }
}
