<?php

declare(strict_types=1);

namespace Tests\Unit;

use MaaleArna\Arna\Core\Dashboard\V2\Catalogue\DomainNodeCatalogueGuard;
use MaaleArna\Arna\Core\Dashboard\V2\Catalogue\VersionedDomainCatalogue;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardNodeIdentity;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class DomainNodeCatalogueGuardTest extends TestCase
{
    public function test_domain_node_is_accepted_only_when_catalogue_version_resolves(): void
    {
        $catalogue = $this->createMock(VersionedDomainCatalogue::class);
        $catalogue->expects(self::once())
            ->method('contains')
            ->with('arna-business-domains', '1.0.0', 'finance')
            ->willReturn(true);

        $guard = new DomainNodeCatalogueGuard($catalogue);
        $guard->assertResolvable($this->domainNode());
        self::assertTrue(true);
    }

    public function test_unknown_catalogue_version_fails_closed(): void
    {
        $catalogue = $this->createMock(VersionedDomainCatalogue::class);
        $catalogue->expects(self::once())
            ->method('contains')
            ->willReturn(false);

        $this->expectException(UnexpectedValueException::class);
        (new DomainNodeCatalogueGuard($catalogue))->assertResolvable($this->domainNode());
    }

    public function test_catalogue_lookup_exception_fails_closed_without_leaking_details(): void
    {
        $catalogue = $this->createMock(VersionedDomainCatalogue::class);
        $catalogue->expects(self::once())->method('contains')->willThrowException(new \RuntimeException('private catalogue backend detail'));

        try {
            (new DomainNodeCatalogueGuard($catalogue))->assertResolvable($this->domainNode());
            self::fail('Catalogue lookup exception was not rejected.');
        } catch (UnexpectedValueException $exception) {
            self::assertSame('Domain catalogue resolution failed closed.', $exception->getMessage());
        }
    }

    public function test_non_domain_node_does_not_query_domain_catalogue(): void
    {
        $catalogue = $this->createMock(VersionedDomainCatalogue::class);
        $catalogue->expects(self::never())->method('contains');

        (new DomainNodeCatalogueGuard($catalogue))->assertResolvable(
            new DashboardNodeIdentity('app:finance', 'application'),
        );
    }

    private function domainNode(): DashboardNodeIdentity
    {
        return new DashboardNodeIdentity(
            'domain:finance',
            'domain',
            'app:finance',
            'arna-business-domains',
            '1.0.0',
            'finance',
        );
    }
}
