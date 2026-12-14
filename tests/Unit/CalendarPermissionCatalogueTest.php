<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\ApplicationRegistry;
use Database\Seeders\Data\PermissionCatalogue;
use Database\Seeders\Data\RolePermissionGrants;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CalendarPermissionCatalogueTest extends TestCase
{
    #[Test]
    public function calendar_permissions_are_canonical_and_tenant_scoped(): void
    {
        $rows = collect(PermissionCatalogue::ROWS)->keyBy('slug');
        foreach (['calendar.view', 'calendar.create', 'calendar.update', 'calendar.reserve'] as $slug) {
            $this->assertArrayHasKey($slug, $rows);
            $this->assertSame('tenant', $rows[$slug]['scope']);
            $this->assertSame('calendar', $rows[$slug]['category']);
            $this->assertFalse($rows[$slug]['is_system']);
        }
    }

    #[Test]
    public function calendar_is_registered_as_a_first_class_launcher_application(): void
    {
        $application = ApplicationRegistry::ROWS['calendar'];

        $this->assertSame('calendar', $application['slug']);
        $this->assertSame('Calendar', $application['name_en']);
        $this->assertSame('የቀን መቁጠሪያ', $application['name_am']);
        $this->assertSame('app.maalearna.com.et/calendar', $application['domain']);
        $this->assertTrue($application['is_active']);
        $this->assertTrue($application['is_frontend_ready']);
    }

    #[Test]
    public function calendar_application_access_is_separate_and_least_privilege(): void
    {
        $rows = collect(PermissionCatalogue::ROWS)->keyBy('slug');
        $this->assertArrayHasKey('app.calendar.access', $rows);
        $this->assertSame('application', $rows['app.calendar.access']['scope']);
        $this->assertSame('app_access', $rows['app.calendar.access']['category']);
        $this->assertFalse($rows['app.calendar.access']['is_system']);

        $grants = RolePermissionGrants::MAP;
        foreach (['platform_admin', 'tenant_admin', 'manager', 'shareholder', 'board', 'president', 'secretary', 'ceo'] as $role) {
            $this->assertContains('app.calendar.access', $grants[$role], $role);
        }
        foreach (['finance_manager', 'hr_manager', 'cashier'] as $role) {
            $this->assertNotContains('app.calendar.access', $grants[$role], $role);
        }
    }

    #[Test]
    public function calendar_role_grants_follow_least_privilege(): void
    {
        $grants = RolePermissionGrants::MAP;
        $this->assertContains('calendar.view', $grants['shareholder']);
        $this->assertContains('calendar.view', $grants['board']);
        $this->assertContains('calendar.create', $grants['manager']);
        $this->assertNotContains('calendar.reserve', $grants['manager']);
        $this->assertNotContains('calendar.reserve', $grants['shareholder']);
        $this->assertNotContains('calendar.reserve', $grants['board']);
        $this->assertContains('calendar.reserve', $grants['ceo']);
        $this->assertContains('scope:tenant', $grants['tenant_admin']);
    }
}
