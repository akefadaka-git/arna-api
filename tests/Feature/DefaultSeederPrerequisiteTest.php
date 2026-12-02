<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DefaultSeederPrerequisiteTest extends TestCase
{
    use DatabaseMigrations;

    public function test_default_seeder_fails_before_any_write_when_active_legal_entity_is_missing(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This prerequisite integration test requires disposable MySQL.');
        }

        $this->assertSame(
            0,
            DB::table('legal_entities')->where('status', 'active')->count(),
            'RefreshDatabase must provide an empty legal-entity source register.',
        );

        $exitCode = Artisan::call('db:seed', ['--force' => true]);
        $output = Artisan::output();

        $this->assertNotSame(0, $exitCode, $output);
        $this->assertStringContainsString('requires at least one active legal entity', $output);

        // The prerequisite is checked before ArnaCoreSeeder starts, so the
        // failed command must not leave a partially initialized baseline.
        foreach ([
            'tenants',
            'platform_applications',
            'permissions',
            'roles',
            'users',
            'shareholders',
            'share_classes',
            'loan_products',
        ] as $table) {
            $this->assertSame(
                0,
                DB::table($table)->count(),
                "The default seeder must not write {$table} before required source records exist.",
            );
        }
    }
}
