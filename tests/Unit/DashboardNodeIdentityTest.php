<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardNodeIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DashboardNodeIdentityTest extends TestCase
{
    public function test_non_domain_node_accepts_stable_identity_without_catalogue_metadata(): void
    {
        $node = new DashboardNodeIdentity('global:main', 'global');

        self::assertSame('global:main', $node->id);
        self::assertNull($node->domainCatalogueId);
    }

    public function test_domain_node_requires_explicit_versioned_catalogue_identity(): void
    {
        $node = new DashboardNodeIdentity(
            'domain:finance',
            'domain',
            'app:finance',
            'arna-business-domains',
            '1.0.0',
            'finance',
        );

        self::assertSame('arna-business-domains', $node->domainCatalogueId);
        self::assertSame('1.0.0', $node->domainCatalogueVersion);
        self::assertSame('finance', $node->ownerDomainKey);
    }

    public function test_node_id_prefix_must_match_node_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DashboardNodeIdentity('global:main', 'platform');
    }

    public function test_domain_node_id_must_equal_the_stable_owner_domain_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DashboardNodeIdentity('domain:arna-business-domains:1.0.0:finance', 'domain', 'app:finance', 'arna-business-domains', '1.0.0', 'finance');
    }

    public function test_domain_node_rejects_missing_catalogue_metadata(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DashboardNodeIdentity('domain:finance', 'domain');
    }

    public function test_non_domain_node_rejects_domain_catalogue_metadata(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DashboardNodeIdentity('app:finance', 'application', null, 'arna-business-domains', '1.0.0', 'finance');
    }

    #[DataProvider('invalidIdentities')]
    public function test_invalid_node_identity_is_rejected(string $id, string $type): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DashboardNodeIdentity($id, $type);
    }

    public static function invalidIdentities(): array
    {
        return [
            'untyped id' => ['finance', 'domain'],
            'unknown type' => ['custom:finance', 'custom'],
            'unstable id' => ['domain:', 'domain'],
        ];
    }
}
