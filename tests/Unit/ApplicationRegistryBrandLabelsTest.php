<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\ApplicationRegistry;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ApplicationRegistryBrandLabelsTest extends TestCase
{
    #[Test]
    public function launcher_catalogue_uses_canonical_platform_display_names(): void
    {
        $this->assertSame('ወርክስፔስ', ApplicationRegistry::ROWS['app']['name_am']);
        $this->assertSame('Workspace', ApplicationRegistry::ROWS['app']['name_en']);

        $this->assertSame('ባለአክሲዮን ፖርታል', ApplicationRegistry::ROWS['portal']['name_am']);
        $this->assertSame('Shareholder Portal', ApplicationRegistry::ROWS['portal']['name_en']);

        $this->assertSame('አድሚኒስትሬሽን', ApplicationRegistry::ROWS['admin']['name_am']);
        $this->assertSame('Administration', ApplicationRegistry::ROWS['admin']['name_en']);
    }
}
