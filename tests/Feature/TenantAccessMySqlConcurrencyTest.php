<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantAccessAssignmentService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;
use Throwable;

/**
 * Confirms duplicate assignment attempts serialize on the active tenant-membership and canonical user_has_roles
 * pivot rows when independent MySQL sessions race the same user/role target.
 */
final class TenantAccessMySqlConcurrencyTest extends TestCase
{
    public function test_concurrent_duplicate_user_role_grants_create_one_active_row(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql'
            || ! function_exists('pcntl_fork')
            || getenv('ARNA_RUN_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires the dedicated canonical-RBAC MySQL concurrency gate and pcntl.');
        }

        $suffix = bin2hex(random_bytes(5));
        $tenant = Tenant::factory()->create([
            'slug' => 'tenant-access-race-'.$suffix,
            'name_en' => 'Tenant Access Race '.$suffix,
            'domain' => $suffix.'.tenant-access-race.test',
            'is_active' => true,
        ]);
        $actor = User::factory()->create(['is_active' => true]);
        $member = User::factory()->create(['is_active' => true]);
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $actor->id,
            'status' => 'active',
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $member->id,
            'status' => 'active',
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $role = Role::query()->create([
            'name_en' => 'Concurrent Tenant Role',
            'slug' => 'concurrent-tenant-role-'.$suffix,
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);

        $releasePath = tempnam(sys_get_temp_dir(), 'arna-r1-release-');
        $readyPaths = [tempnam(sys_get_temp_dir(), 'arna-r1-ready-'), tempnam(sys_get_temp_dir(), 'arna-r1-ready-')];
        $resultPaths = [tempnam(sys_get_temp_dir(), 'arna-r1-result-'), tempnam(sys_get_temp_dir(), 'arna-r1-result-')];
        @unlink($releasePath);
        foreach (array_merge($readyPaths, $resultPaths) as $file) {
            @unlink($file);
        }

        $children = [];
        try {
            DB::disconnect();

            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new RuntimeException('Unable to fork tenant access concurrency worker.');
                }

                if ($pid === 0) {
                    try {
                        DB::purge();
                        $connectionId = (string) DB::selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;
                        file_put_contents($readyPaths[$index], $connectionId);

                        $deadline = microtime(true) + 30;
                        while (! is_file($releasePath) && microtime(true) < $deadline) {
                            usleep(10000);
                        }
                        if (! is_file($releasePath)) {
                            throw new RuntimeException('Timed out waiting for the canonical RBAC worker release.');
                        }

                        app(TenantContextService::class)->setTenantById((int) $tenant->id);
                        $workerActor = User::query()->findOrFail((int) $actor->id);
                        app(TenantAccessAssignmentService::class)->assignUserRole(
                            $workerActor,
                            (int) $member->id,
                            (int) $role->id,
                            'Concurrent duplicate assignment acceptance',
                        );

                        file_put_contents($resultPaths[$index], 'success');
                        exit(0);
                    } catch (HttpExceptionInterface $exception) {
                        file_put_contents($resultPaths[$index], 'rejected:'.$exception->getStatusCode());
                        exit(0);
                    } catch (Throwable $exception) {
                        file_put_contents($resultPaths[$index], 'error:'.$exception::class.':'.$exception->getMessage());
                        exit(2);
                    }
                }

                $children[] = $pid;
            }

            $deadline = microtime(true) + 30;
            while (microtime(true) < $deadline
                && (! is_file($readyPaths[0]) || ! is_file($readyPaths[1]))) {
                usleep(10000);
            }

            $this->assertFileExists($readyPaths[0]);
            $this->assertFileExists($readyPaths[1]);
            $connectionIds = [
                trim((string) file_get_contents($readyPaths[0])),
                trim((string) file_get_contents($readyPaths[1])),
            ];
            $this->assertNotSame($connectionIds[0], $connectionIds[1], 'Workers must use independent MySQL sessions.');

            file_put_contents($releasePath, 'go');
            $exitCodes = [];
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $exitCodes[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 99;
            }

            $this->assertSame([0, 0], $exitCodes, 'A worker encountered an unexpected database or infrastructure error.');
            $outcomes = [
                trim((string) file_get_contents($resultPaths[0])),
                trim((string) file_get_contents($resultPaths[1])),
            ];
            $this->assertSame(1, count(array_filter($outcomes, static fn (string $outcome): bool => $outcome === 'success')));
            $this->assertSame(1, count(array_filter($outcomes, static fn (string $outcome): bool => $outcome === 'rejected:409')));

            DB::purge();
            $this->assertSame(1, DB::table('user_role_assignments')
                ->where('tenant_id', $tenant->id)
                ->where('user_id', $member->id)
                ->where('role_id', $role->id)
                ->where('status', 'active')
                ->count());
        } finally {
            if (! is_file($releasePath)) {
                file_put_contents($releasePath, 'abort');
            }
            foreach ($children as $pid) {
                $waited = pcntl_waitpid($pid, $status, WNOHANG);
                if ($waited === 0) {
                    pcntl_waitpid($pid, $status);
                }
            }
            DB::purge();
            @unlink($releasePath);
            foreach (array_merge($readyPaths, $resultPaths) as $file) {
                @unlink($file);
            }
        }
    }
}
