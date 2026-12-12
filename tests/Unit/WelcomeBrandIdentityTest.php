<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class WelcomeBrandIdentityTest extends TestCase
{
    #[Test]
    public function api_welcome_view_uses_the_canonical_application_identity(): void
    {
        $html = view('welcome')->render();

        $this->assertStringContainsString('Maale Arna Smart System', $html);
        $this->assertStringContainsString('ማሌ ዓርና ስማርት ሲስተም', $html);
        $this->assertStringContainsString('ዓርና መነሻ', $html);
    }
}
