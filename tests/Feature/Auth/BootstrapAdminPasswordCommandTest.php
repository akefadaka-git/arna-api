<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Tests\TestCase;

final class BootstrapAdminPasswordCommandTest extends TestCase
{
    public function test_bootstrap_password_command_refuses_noninteractive_execution(): void
    {
        $this->artisan('arna:bootstrap-password', [
            'username' => 'superadmin',
            '--no-interaction' => true,
        ])->assertExitCode(1);
    }
}
