<?php
declare(strict_types=1);
namespace Tests\Unit;
use MaaleArna\Arna\Core\Platform\Domains\DomainCatalogue;
use PHPUnit\Framework\TestCase;
final class DomainCatalogueTest extends TestCase
{
    public function test_catalogue_contains_exactly_the_frozen_thirty_domains(): void
    {
        $d=DomainCatalogue::domains();
        self::assertCount(30,$d);
        self::assertSame(array_map(static fn(int $n):string=>sprintf('D%02d',$n),range(1,30)),array_column($d,'domain_code'));
        self::assertCount(30,array_unique(array_column($d,'slug')));
        self::assertCount(30,array_unique(array_column($d,'name_en')));
    }
    public function test_platform_capabilities_are_separate_from_business_domains(): void
    {
        $c=DomainCatalogue::platformCapabilities();
        self::assertCount(15,$c);
        self::assertArrayNotHasKey('domain_code',$c[0]);
        self::assertContains('tenancy',array_column($c,'capability_key'));
        self::assertContains('authorization',array_column($c,'capability_key'));
    }
    public function test_partial_and_planned_states_do_not_claim_complete_implementation(): void
    {
        $d=collect(DomainCatalogue::domains())->keyBy('domain_code');
        self::assertSame('planned',$d->get('D01')['implementation_state']);
        self::assertSame('partial',$d->get('D03')['implementation_state']);
        self::assertSame('partial',$d->get('D11')['implementation_state']);
        self::assertSame('planned',$d->get('D30')['implementation_state']);
    }
    public function test_catalogue_version_is_the_frozen_version(): void
    {
        self::assertSame('ARNA-ESPPM-A1-SPEC-002',DomainCatalogue::STANDARD);
        self::assertSame('1.2.0',DomainCatalogue::VERSION);
    }
}
