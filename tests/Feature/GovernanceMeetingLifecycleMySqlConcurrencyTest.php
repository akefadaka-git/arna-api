<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceBody;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceMeetingLifecycleService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

final class GovernanceMeetingLifecycleMySqlConcurrencyTest extends TestCase
{
    public function test_two_independent_mysql_sessions_cannot_start_the_same_meeting_version_twice(): void
    {
        if (! function_exists('pcntl_fork') || getenv('ARNA_RUN_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires the dedicated MySQL concurrency workflow and pcntl.');
        }

        // phpunit.xml intentionally forces SQLite for the hermetic suite.
        // This test opts into a separate, disposable MySQL connection so its
        // lock race is real even under that global PHPUnit configuration.
        $mysql = config('database.connections.mysql');
        $mysql['host'] = getenv('ARNA_MYSQL_HOST') ?: '127.0.0.1';
        $mysql['port'] = getenv('ARNA_MYSQL_PORT') ?: '3306';
        $mysql['database'] = getenv('ARNA_MYSQL_DATABASE') ?: 'arna_ci';
        $mysql['username'] = getenv('ARNA_MYSQL_USERNAME') ?: 'arna_ci';
        $mysql['password'] = getenv('ARNA_MYSQL_PASSWORD') ?: 'arna_ci_password';
        config(['database.connections.governance_concurrency_mysql' => $mysql]);
        DB::setDefaultConnection('governance_concurrency_mysql');
        DB::purge('governance_concurrency_mysql');

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('The configured meeting concurrency connection is not MySQL.');
        }

        $suffix = bin2hex(random_bytes(5));
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create([
            'is_active' => true,
            'default_tenant_id' => $tenant->getKey(),
        ]);
        $body = GovernanceBody::query()->create([
            'tenant_id' => $tenant->getKey(),
            'code' => 'MEETING-CONC-'.$suffix,
            'body_type' => 'board',
            'name_am' => 'የተመሳሳይ ጊዜ ሙከራ',
            'name_en' => 'Meeting concurrency test',
            'is_active' => true,
        ]);
        $meetingId = (int) DB::table('governance_meetings')->insertGetId([
            'tenant_id' => $tenant->getKey(),
            'governance_body_id' => $body->getKey(),
            'meeting_code' => 'MEETING-CONC-'.$suffix,
            'meeting_kind' => 'board',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'status' => 'scheduled',
            'created_by' => $actor->getKey(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $release = tempnam(sys_get_temp_dir(), 'arna-meeting-release-');
        $ready = [
            tempnam(sys_get_temp_dir(), 'arna-meeting-ready-'),
            tempnam(sys_get_temp_dir(), 'arna-meeting-ready-'),
        ];
        $results = [
            tempnam(sys_get_temp_dir(), 'arna-meeting-result-'),
            tempnam(sys_get_temp_dir(), 'arna-meeting-result-'),
        ];
        @unlink($release);
        foreach (array_merge($ready, $results) as $path) {
            @unlink($path);
        }

        // Fork only after disconnecting the setup PDO. Every worker and the
        // coordinator opens its own MySQL session after the fork.
        DB::disconnect();
        $children = [];

        try {
            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new \RuntimeException('Unable to fork Governance meeting concurrency worker.');
                }
                if ($pid === 0) {
                    DB::purge();
                    $connectionId = DB::connection()->selectOne('SELECT CONNECTION_ID() AS connection_id');
                    file_put_contents($ready[$index], (string) $connectionId->connection_id);

                    $deadline = microtime(true) + 10;
                    while (! is_file($release) && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    if (! is_file($release)) {
                        file_put_contents($results[$index], 'error:release-timeout');
                        exit(2);
                    }

                    try {
                        app(GovernanceMeetingLifecycleService::class)->transition(
                            (int) $tenant->getKey(),
                            $meetingId,
                            (int) $actor->getKey(),
                            'start',
                            0,
                        );
                        file_put_contents($results[$index], 'success');
                        exit(0);
                    } catch (ConflictHttpException) {
                        file_put_contents($results[$index], 'conflict');
                        exit(0);
                    } catch (\Throwable $exception) {
                        file_put_contents($results[$index], 'error:'.get_class($exception).':'.$exception->getMessage());
                        exit(3);
                    }
                }
                $children[] = $pid;
            }

            $readyDeadline = microtime(true) + 10;
            while ((! is_file($ready[0]) || ! is_file($ready[1])) && microtime(true) < $readyDeadline) {
                usleep(10000);
            }
            $this->assertFileExists($ready[0], 'Worker 1 must establish an independent MySQL session.');
            $this->assertFileExists($ready[1], 'Worker 2 must establish an independent MySQL session.');
            $this->assertNotSame(
                trim((string) file_get_contents($ready[0])),
                trim((string) file_get_contents($ready[1])),
                'Workers must use distinct MySQL connection IDs.',
            );

            DB::connection()->selectOne('SELECT CONNECTION_ID() AS coordinator_connection_id');
            DB::beginTransaction();
            DB::table('governance_meetings')
                ->where('tenant_id', $tenant->getKey())
                ->where('id', $meetingId)
                ->lockForUpdate()
                ->first();
            file_put_contents($release, 'go');

            $waitDeadline = microtime(true) + 15;
            $waitingSessions = 0;
            do {
                $row = DB::selectOne(
                    'SELECT COUNT(DISTINCT requested.THREAD_ID) AS waiting_count
                     FROM performance_schema.data_lock_waits AS waits
                     INNER JOIN performance_schema.data_locks AS requested
                       ON requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                     WHERE requested.OBJECT_SCHEMA = DATABASE()
                       AND requested.OBJECT_NAME = ?
                       AND requested.LOCK_STATUS = ?',
                    ['governance_meetings', 'WAITING'],
                );
                $waitingSessions = (int) ($row->waiting_count ?? 0);
                if ($waitingSessions >= 2) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $waitDeadline);

            $this->assertSame(
                2,
                $waitingSessions,
                'Both independent sessions must be observed waiting on the same meeting row before releasing the lock.',
            );
            DB::commit();

            $exitCodes = [];
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $exitCodes[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 99;
            }
            DB::purge();

            $outcomes = array_map(
                static fn (string $path): string => is_file($path)
                    ? trim((string) file_get_contents($path))
                    : 'missing-result',
                $results,
            );
            $this->assertSame([0, 0], $exitCodes, 'Both MySQL workers must finish without infrastructure errors.');
            // Identical concurrent requests share the deterministic idempotency key:
            // one transition commits and the other is acknowledged as a replay.
            $this->assertCount(2, array_filter($outcomes, static fn (string $value): bool => $value === 'success'));
            $this->assertCount(0, array_filter($outcomes, static fn (string $value): bool => $value === 'conflict'));
            $this->assertDatabaseHas('governance_meetings', [
                'id' => $meetingId,
                'tenant_id' => $tenant->getKey(),
                'status' => 'in_progress',
                'version' => 1,
            ]);
            $this->assertSame(1, DB::table('governance_meeting_activity')
                ->where('tenant_id', $tenant->getKey())
                ->where('meeting_id', $meetingId)
                ->where('action', 'meeting.start')
                ->count());
            $this->assertSame(1, DB::table('governance_record_events')
                ->where('tenant_id', $tenant->getKey())
                ->where('record_type', 'meeting')
                ->where('record_id', $meetingId)
                ->where('event_type', 'meeting.lifecycle.start')
                ->count());
        } finally {
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status, WNOHANG);
            }
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::purge();
            @unlink($release);
            foreach (array_merge($ready, $results) as $path) {
                @unlink($path);
            }
        }
    }
}
