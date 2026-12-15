<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Unit;

use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceRolesSeeder;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class GovernanceRoleAccessMatrixTest extends TestCase
{
    #[Test]
    public function shareholder_governance_grants_are_limited_to_the_safe_overview_surface(): void
    {
        $matrix = (new \ReflectionClass(GovernanceRolesSeeder::class))->getConstant('ROLE_PERMISSIONS');

        self::assertSame([
            'governance.view',
            'governance.body.view',
            'governance.proxy.view_own',
            'governance.proxy.create_own',
            'governance.proxy.update_own',
            'governance.proxy.submit',
            'app.governance.access',
        ], $matrix['shareholder']);

        foreach ([
            'governance.meeting.view',
            'governance.agenda.view',
            'governance.attendance.view',
            'governance.minute.view',
            'governance.resolution.view',
            'governance.election.view',
            'governance.member.view',
            'governance.proxy.view',
            'governance.document.view',
        ] as $restrictedPermission) {
            self::assertNotContains($restrictedPermission, $matrix['shareholder']);
        }
    }
}
