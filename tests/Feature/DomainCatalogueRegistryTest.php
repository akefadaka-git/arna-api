<?php
declare(strict_types=1);
namespace Tests\Feature;
use Database\Seeders\DomainCatalogueSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Platform\Domains\Models\BusinessDomain;
use MaaleArna\Arna\Core\Platform\Domains\Models\PlatformCapability;
use Tests\TestCase;
final class DomainCatalogueRegistryTest extends TestCase
{
    use RefreshDatabase;
    public function test_seed_registers_thirty_domains_and_separate_platform_capabilities(): void
    {
        $this->seed(DomainCatalogueSeeder::class);
        self::assertSame(30,BusinessDomain::query()->count());
        self::assertSame(15,PlatformCapability::query()->count());
        self::assertSame(30,BusinessDomain::query()->distinct()->count('domain_code'));
        self::assertSame(15,PlatformCapability::query()->distinct()->count('capability_key'));
    }
    public function test_seed_is_repeatable_without_duplicate_registry_rows(): void
    {
        $this->seed(DomainCatalogueSeeder::class); $this->seed(DomainCatalogueSeeder::class);
        self::assertSame(30,BusinessDomain::query()->count());
        self::assertSame(15,PlatformCapability::query()->count());
    }
    public function test_registry_does_not_claim_all_domains_are_implemented(): void
    {
        $this->seed(DomainCatalogueSeeder::class);
        self::assertSame(20,BusinessDomain::query()->where('implementation_state','planned')->count());
        self::assertSame(10,BusinessDomain::query()->where('implementation_state','partial')->count());
        self::assertSame(0,BusinessDomain::query()->where('implementation_state','implemented')->count());
    }
}
