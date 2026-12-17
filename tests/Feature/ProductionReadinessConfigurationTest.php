<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class ProductionReadinessConfigurationTest extends TestCase
{
    public function test_default_application_timezone_is_addis_ababa(): void
    {
        $this->assertSame('Africa/Addis_Ababa', config('app.timezone'));
    }

    public function test_all_authenticated_application_hosts_are_sanctum_stateful_but_public_site_is_not(): void
    {
        $statefulHosts = config('sanctum.stateful');

        foreach ([
            'app.maalearna.com.et',
            'portal.maalearna.com.et',
            'admin.maalearna.com.et',
            'finance.maalearna.com.et',
        ] as $host) {
            $this->assertContains($host, $statefulHosts);
        }

        $this->assertNotContains('www.maalearna.com.et', $statefulHosts);
    }

    public function test_password_reset_frontend_url_is_never_empty(): void
    {
        $this->assertNotSame('', trim((string) config('app.frontend_url')));
    }

    public function test_database_queue_waits_for_the_enclosing_transaction_to_commit(): void
    {
        $this->assertTrue(config('queue.connections.database.after_commit'));
    }

    public function test_temporary_account_recovery_is_available_in_testing_but_disabled_by_default_configuration(): void
    {
        $this->assertFalse(config('app.temporary_account_recovery_enabled'));

        // The test environment deliberately registers the routes so the
        // recovery controller and six-character policy remain covered.
        // Production route absence is asserted by the production-mode
        // route-cache verification workflow.
        $this->assertTrue(Route::has('temporary-account-recovery.show'));
        $this->assertTrue(Route::has('temporary-account-recovery.store'));
        $this->assertTrue(Route::has('temporary-account-recovery.complete'));
    }
}
