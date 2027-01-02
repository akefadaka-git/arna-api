<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use MaaleArna\Arna\Core\Dashboard\V2\Catalogue\DomainNodeCatalogueGuard;
use MaaleArna\Arna\Core\Dashboard\V2\Catalogue\VersionedDomainCatalogue;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardNodeIdentity;
use MaaleArna\Arna\Core\Dashboard\V2\Validation\DashboardNodeGraphValidator;
use PHPUnit\Framework\TestCase;

final class DashboardNodeGraphValidatorTest extends TestCase
{
    public function test_valid_catalogue_neutral_hierarchy_is_accepted(): void
    {
        $validator = $this->validator();
        $validator->assertValid([
            new DashboardNodeIdentity('global:main', 'global'),
            new DashboardNodeIdentity('executive:main', 'executive', 'global:main'),
            new DashboardNodeIdentity('platform:main', 'platform', 'executive:main'),
            new DashboardNodeIdentity('app:finance', 'application', 'platform:main'),
        ]);

        self::assertTrue(true);
    }

    public function test_duplicate_node_ids_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->validator()->assertValid([
            new DashboardNodeIdentity('global:main', 'global'),
            new DashboardNodeIdentity('global:main', 'global'),
        ]);
    }

    public function test_orphan_node_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->validator()->assertValid([
            new DashboardNodeIdentity('global:main', 'global'),
            new DashboardNodeIdentity('app:finance', 'application', 'platform:missing'),
        ]);
    }

    public function test_invalid_parent_type_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->validator()->assertValid([
            new DashboardNodeIdentity('global:main', 'global'),
            new DashboardNodeIdentity('executive:main', 'executive', 'global:main'),
            new DashboardNodeIdentity('platform:main', 'platform', 'executive:main'),
            new DashboardNodeIdentity('app:finance', 'application', 'platform:main'),
            new DashboardNodeIdentity('department:finance', 'department', 'platform:main'),
        ]);
    }

    public function test_depth_over_configured_limit_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new DashboardNodeGraphValidator($this->emptyCatalogueGuard(), 5))->assertValid([
            new DashboardNodeIdentity('global:main', 'global'),
            new DashboardNodeIdentity('executive:main', 'executive', 'global:main'),
            new DashboardNodeIdentity('platform:main', 'platform', 'executive:main'),
            new DashboardNodeIdentity('app:finance', 'application', 'platform:main'),
            new DashboardNodeIdentity('department:finance', 'department', 'app:finance'),
            new DashboardNodeIdentity('functional:reports', 'functional', 'department:finance'),
        ]);
    }

    public function test_domain_node_remains_fail_closed_without_approved_catalogue_entry(): void
    {
        $catalogue = $this->createMock(VersionedDomainCatalogue::class);
        $catalogue->expects(self::once())->method('contains')->with('approved-catalogue', '1.0.0', 'finance')->willReturn(false);
        $guard = new DomainNodeCatalogueGuard($catalogue);

        $this->expectException(\UnexpectedValueException::class);
        (new DashboardNodeGraphValidator($guard))->assertValid([
            new DashboardNodeIdentity('global:main', 'global'),
            new DashboardNodeIdentity('executive:main', 'executive', 'global:main'),
            new DashboardNodeIdentity('platform:main', 'platform', 'executive:main'),
            new DashboardNodeIdentity('app:finance', 'application', 'platform:main'),
            new DashboardNodeIdentity('domain:finance', 'domain', 'app:finance', 'approved-catalogue', '1.0.0', 'finance'),
        ]);
    }

    private function validator(): DashboardNodeGraphValidator
    {
        return new DashboardNodeGraphValidator($this->emptyCatalogueGuard());
    }

    private function emptyCatalogueGuard(): DomainNodeCatalogueGuard
    {
        $catalogue = $this->createMock(VersionedDomainCatalogue::class);
        $catalogue->expects(self::never())->method('contains');

        return new DomainNodeCatalogueGuard($catalogue);
    }
}
