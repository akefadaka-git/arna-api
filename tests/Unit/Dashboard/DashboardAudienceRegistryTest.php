<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use MaaleArna\Arna\Core\Dashboard\Registry\DashboardAudienceRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DashboardAudienceRegistryTest extends TestCase
{
    #[Test]
    public function it_defines_owner_board_admin_finance_and_operational_audiences_without_activating_unverified_families(): void
    {
        $registry = new DashboardAudienceRegistry();

        foreach (['DB01', 'DB03', 'DB04', 'DB08', 'DB14', 'DB25', 'DB26'] as $id) {
            $family = $registry->find($id);
            $this->assertNotNull($family);
            $this->assertSame('policy_unverified', $family['activation_state']);
            $this->assertSame([], $family['role_slugs']);
        }

        $this->assertSame('owner_general_manager', $registry->find('DB01')['audience_key']);
        $this->assertSame('board', $registry->find('DB03')['audience_key']);
        $this->assertSame('platform_administration', $registry->find('DB08')['audience_key']);
        $this->assertSame('finance_cfo', $registry->find('DB14')['audience_key']);
    }

    #[Test]
    public function only_the_existing_frozen_executive_audience_is_marked_enabled(): void
    {
        $registry = new DashboardAudienceRegistry();

        $this->assertSame('1.0.0', DashboardAudienceRegistry::VERSION);
        $this->assertSame('enabled', $registry->find('DB02')['activation_state']);
        $this->assertSame(['ceo', 'president', 'finance_manager'], $registry->find('DB02')['role_slugs']);
    }

    #[Test]
    public function unknown_dashboard_family_has_no_audience_definition(): void
    {
        $this->assertNull((new DashboardAudienceRegistry())->find('DB99'));
    }
}
