<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationUnit;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

final class OrganizationHierarchyMySqlConcurrencyTest extends TestCase
{
    #[Test]
    public function concurrent_hierarchy_mutations_preserve_parent_type_compatibility(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql'
            || ! function_exists('pcntl_fork')
            || ! function_exists('proc_open')
            || ! function_exists('curl_init')
            || getenv('ARNA_RUN_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires the dedicated MySQL concurrency workflow, curl, and pcntl.');
        }

        $this->diagnostic('fixture_setup_started');
        $suffix = bin2hex(random_bytes(5));
        $tenant = Tenant::query()->create([
            'name_am' => 'የድርጅት ተያያዥነት ሙከራ',
            'name_en' => 'Organization Hierarchy Concurrency',
            'slug' => 'org-hierarchy-concurrency-'.$suffix,
            'domain' => $suffix.'.org-concurrency.test',
            'is_active' => true,
        ]);
        $actor = User::factory()->create([
            'is_active' => true,
            'default_tenant_id' => $tenant->getKey(),
        ]);
        DB::table('tenant_memberships')->insert([
            'user_id' => $actor->getKey(),
            'tenant_id' => $tenant->getKey(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $role = Role::query()->create([
            'name_en' => 'Organization concurrency manager '.$suffix,
            'slug' => 'org-concurrency-manager-'.$suffix,
            'scope' => 'tenant',
            'tenant_id' => $tenant->getKey(),
            'is_active' => true,
        ]);
        foreach (['organization.unit.view', 'organization.unit.manage'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name_en' => $slug,
                    'category' => 'organization',
                    'scope' => 'tenant',
                    'tenant_id' => null,
                    'is_active' => true,
                    'is_system' => true,
                ],
            );
            DB::table('role_has_permissions')->updateOrInsert([
                'role_id' => $role->getKey(),
                'permission_id' => $permission->getKey(),
            ], ['assigned_at' => now()]);
        }
        DB::table('user_has_roles')->insert([
            'user_id' => $actor->getKey(),
            'role_id' => $role->getKey(),
            'assigned_at' => now(),
            'assigned_by' => $actor->getKey(),
        ]);
        $token = $actor->createToken('organization-hierarchy-concurrency')->plainTextToken;
        $this->diagnostic('fixtures_ready', ['tenant_id' => $tenant->getKey()]);

        // A is the company root. B is a division and C is a branch under A.
        // Worker one changes B from division to branch. Worker two moves C
        // under B. Either change is valid alone, but both cannot commit:
        // a branch cannot parent another branch. The tenant-row lock in the
        // controller must serialize the two requests and force one to 409.
        $companyId = $this->insertUnit((int) $tenant->getKey(), null, 'ROOT-'.$suffix, 'company', (int) $actor->getKey());
        $divisionId = $this->insertUnit((int) $tenant->getKey(), $companyId, 'DIV-'.$suffix, 'division', (int) $actor->getKey());
        $branchId = $this->insertUnit((int) $tenant->getKey(), $companyId, 'BR-'.$suffix, 'branch', (int) $actor->getKey());

        // PHPUnit deliberately uses the null logger. The child HTTP server
        // receives its own environment below; do not mutate the parent process.
        $parentLogChannel = config('logging.default');
        $this->assertNull($parentLogChannel, 'The PHPUnit parent process must retain its null logging configuration.');

        $port = random_int(19000, 24000);
        $logPath = tempnam(sys_get_temp_dir(), 'arna-org-server-');
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $logPath, 'a'],
            2 => ['file', $logPath, 'a'],
        ];
        // This environment array is passed only to proc_open's child server.
        // The PHPUnit parent remains on its existing LOG_CHANNEL=null setting.
        $databaseConnection = (string) config('database.default');
        $databaseConfig = (array) config('database.connections.'.$databaseConnection, []);

        $environment = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'true',
            // PHPUnit's forced env values are not reliably present in getenv()
            // for a spawned PHP server. Pass the resolved parent connection
            // explicitly so HTTP workers use the same disposable MySQL schema.
            'DB_CONNECTION' => $databaseConnection,
            'DB_HOST' => (string) ($databaseConfig['host'] ?? ''),
            'DB_PORT' => (string) ($databaseConfig['port'] ?? ''),
            'DB_DATABASE' => (string) ($databaseConfig['database'] ?? ''),
            'DB_USERNAME' => (string) ($databaseConfig['username'] ?? ''),
            'DB_PASSWORD' => (string) ($databaseConfig['password'] ?? ''),
            'DB_SOCKET' => (string) ($databaseConfig['unix_socket'] ?? ''),
            'DB_URL' => (string) ($databaseConfig['url'] ?? ''),
            'PHP_CLI_SERVER_WORKERS' => '4',
            'LOG_CHANNEL' => 'stderr',
            'LOG_LEVEL' => 'debug',
        ]);
        // Start PHP's HTTP server directly so the child-only environment is
        // inherited by the actual request workers, not merely Artisan's
        // ServeCommand wrapper process.
        // Laravel's Env repository reads $_ENV/$_SERVER; make the proc_open
        // environment visible to those superglobals in the CLI server and all
        // forked HTTP workers. Without E in variables_order, DB_CONNECTION
        // falls back to the application's sqlite default despite being passed
        // in proc_open's environment array.
        $driverProbePath = tempnam(sys_get_temp_dir(), 'arna-org-driver-probe-');
        $driverLogPath = tempnam(sys_get_temp_dir(), 'arna-org-driver-log-');
        $driverProbe = "<?php\n"
            ."file_put_contents(".var_export($driverLogPath, true).", json_encode(['probe_loaded' => true, 'pid' => getmypid()], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);\n"
            ."register_shutdown_function(static function (): void {\n"
             ."    \$driver = null;\n"
             ."    \$error = null;\n"
            ."    try {\n"
             ."        \$driver = \\Illuminate\\Support\\Facades\\DB::connection()->getDriverName();\n"
             ."    } catch (\\Throwable \$exception) {\n"
             ."        \$error = \$exception::class;\n"
            ."    }\n"
             ."    \$record = [\n"
             ."        'request_id' => \$_SERVER['HTTP_X_REQUEST_ID'] ?? null,\n"
             ."        'method' => \$_SERVER['REQUEST_METHOD'] ?? null,\n"
             ."        'uri' => \$_SERVER['REQUEST_URI'] ?? null,\n"
             ."        'driver' => \$driver,\n"
             ."        'error' => \$error,\n"
            ."    ];\n"
             ."    file_put_contents(".var_export($driverLogPath, true).", json_encode(\$record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);\n"
            ."});\n";
        file_put_contents($driverProbePath, $driverProbe);
        // Use an explicit router wrapper rather than auto_prepend_file: the
        // PHP CLI server's multi-worker mode did not execute the prepend probe
        // in the request workers on the exact-SHA MySQL run.
        $routerPath = tempnam(sys_get_temp_dir(), 'arna-org-router-');
        $routerScript = "<?php\n"
            ."require ".var_export($driverProbePath, true).";\n"
            ."require ".var_export(public_path('index.php'), true).";\n";
        file_put_contents($routerPath, $routerScript);

        $this->diagnostic('http_server_starting', ['port' => $port]);
        $server = proc_open(
            [PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', '127.0.0.1:'.$port, '-t', public_path(), $routerPath],
            $descriptors,
            $pipes,
            base_path(),
            $environment,
        );
        if (! is_resource($server)) {
            @unlink($logPath);
            @unlink($driverProbePath);
            @unlink($driverLogPath);
            @unlink($routerPath);
            throw new RuntimeException('Could not start the local HTTP server for Organization concurrency requests.');
        }

        $release = tempnam(sys_get_temp_dir(), 'arna-org-release-');
        $resultPaths = [
            tempnam(sys_get_temp_dir(), 'arna-org-result-'),
            tempnam(sys_get_temp_dir(), 'arna-org-result-'),
        ];
        @unlink($release);
        foreach ($resultPaths as $resultPath) {
            @unlink($resultPath);
        }

        try {
            $this->diagnostic('http_server_wait_started');
            $this->waitForHttpServer($port, $logPath);
            $this->diagnostic('http_server_ready');
            DB::disconnect();
            $this->diagnostic('parent_db_disconnected');
            $children = [];

            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new RuntimeException('Unable to fork Organization hierarchy concurrency worker.');
                }

                if ($pid === 0) {
                    $this->diagnostic('worker_started', ['worker' => $index]);
                    DB::purge();
                    $deadline = microtime(true) + 10;
                    while (! file_exists($release) && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    if (! file_exists($release)) {
                        file_put_contents($resultPaths[$index], 'error:release-timeout');
                        exit(2);
                    }

                    $requestId = 'org-hierarchy-'.$suffix.'-'.$index;
                    $targetId = $index === 0 ? $divisionId : $branchId;
                    $payload = $index === 0
                        ? ['unit_type' => 'branch', 'reason' => 'Concurrent type change regression']
                        : ['parent_id' => $divisionId, 'reason' => 'Concurrent reparent regression'];
                    try {
                        $this->diagnostic('worker_request_started', ['worker' => $index, 'request_id' => $requestId]);
                        $result = $this->sendUpdate($port, $token, (int) $tenant->getKey(), $targetId, $payload, $requestId);
                        file_put_contents($resultPaths[$index], json_encode($result, JSON_THROW_ON_ERROR));
                        $this->diagnostic('worker_request_completed', ['worker' => $index, 'status' => $result['status']]);
                        exit(0);
                    } catch (\Throwable $exception) {
                        file_put_contents($resultPaths[$index], json_encode([
                            'status' => 0,
                            'body' => '',
                            'curl_error' => '',
                            'request_id' => $requestId,
                            'worker_error' => $exception::class.': '.$exception->getMessage(),
                        ], JSON_THROW_ON_ERROR));
                        exit(3);
                    }
                }

                $children[] = $pid;
            }

            // Both independent OS processes are released together. Each HTTP
            // request reaches a separate PHP built-in-server worker and uses a
            // fresh database connection, so this exercises the real controller.
            $this->diagnostic('workers_released', ['pids' => $children]);
            file_put_contents($release, 'go');
            $exitCodes = [];
            foreach ($children as $pid) {
                $this->diagnostic('waiting_for_worker', ['pid' => $pid]);
                pcntl_waitpid($pid, $status);
                $exitCodes[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 99;
                $this->diagnostic('worker_reaped', ['pid' => $pid, 'exit_code' => end($exitCodes)]);
            }
            $outcomes = array_map(
                static function (string $resultPath): array|string {
                    if (! is_file($resultPath)) {
                        return 'missing-result';
                    }
                    $decoded = json_decode((string) file_get_contents($resultPath), true);
                    return is_array($decoded) ? $decoded : trim((string) file_get_contents($resultPath));
                },
                $resultPaths,
            );
            $statuses = array_map(
                static fn (array|string $outcome): string => is_array($outcome)
                    ? (string) ($outcome['status'] ?? 'missing-status')
                    : $outcome,
                $outcomes,
            );
            $serverLog = (string) @file_get_contents($logPath);
            $rawDriverLog = (string) @file_get_contents($driverLogPath);
            $driverRecords = array_values(array_filter(
                array_map(
                    static function (string $line): array {
                        $record = json_decode($line, true);
                        return is_array($record) ? $record : [];
                    },
                    file($driverLogPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
                ),
                static fn (array $record): bool => in_array(
                    $record['request_id'] ?? null,
                    array_column(array_filter($outcomes, 'is_array'), 'request_id'),
                    true,
                ),
            ));
            $this->diagnostic('worker_results_collected', ['exit_codes' => $exitCodes, 'statuses' => $statuses]);
            $diagnostics = 'Parent logging channel: '.json_encode($parentLogChannel)
                .' HTTP outcomes (complete response bodies and request IDs): '.json_encode($outcomes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                .' Raw child prepend probe log: '.$rawDriverLog
                .' Child HTTP worker resolved database drivers: '.json_encode($driverRecords, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                .' Full child HTTP server stdout/stderr (including Laravel exception and SQL diagnostics): '.$serverLog;

            // Emit success-path evidence too: the prior version retained full
            // request details only inside assertion messages, so successful
            // runs discarded the runtime request IDs and response correlation.
            fwrite(STDOUT, 'ARNA_MYSQL_CONCURRENCY_EVIDENCE '.json_encode([
                'http_outcomes' => $outcomes,
                'raw_child_probe_log' => $rawDriverLog,
                'child_worker_database_drivers' => $driverRecords,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);

            $this->diagnostic('concurrency_evidence_emitted');
            foreach ($outcomes as $outcome) {
                if (is_array($outcome) && (int) ($outcome['status'] ?? 0) >= 500) {
                    $this->assertStringContainsString(
                        (string) ($outcome['request_id'] ?? ''),
                        $serverLog,
                        'A server-side failure must have correlated stderr diagnostics. '.$diagnostics,
                    );
                }
            }

            $this->assertSame($parentLogChannel, config('logging.default'), 'The child server must not alter PHPUnit parent logging configuration. '.$diagnostics);
            $this->assertSame([0, 0], $exitCodes, 'Both HTTP workers must finish without infrastructure errors: '.$diagnostics);
            $this->assertCount(2, $driverRecords, 'Both HTTP requests must report their child worker database driver. '.$diagnostics);
            foreach ($driverRecords as $driverRecord) {
                $this->assertSame('mysql', $driverRecord['driver'] ?? null, 'Each child HTTP worker must resolve the disposable MySQL connection. '.$diagnostics);
                $this->assertNull($driverRecord['error'] ?? null, 'Child HTTP worker driver probe must not fail. '.$diagnostics);
            }
            $this->assertCount(1, array_filter($statuses, static fn (string $value): bool => $value === '200'), $diagnostics);
            $this->assertCount(1, array_filter($statuses, static fn (string $value): bool => $value === '409'), 'Exactly one incompatible concurrent mutation must be rejected. '.$diagnostics);

            $this->diagnostic('post_request_state_read_started');
            $division = OrganizationUnit::query()->findOrFail($divisionId);
            $this->diagnostic('division_state_read_completed');
            $branch = OrganizationUnit::query()->findOrFail($branchId);
            $this->diagnostic('branch_state_read_completed');
            if ((int) $branch->parent_id === (int) $division->getKey()) {
                $this->assertSame('division', $division->unit_type, 'A branch cannot remain beneath a parent changed to branch.');
            } else {
                $this->assertSame('branch', $division->unit_type);
                $this->assertSame($companyId, (int) $branch->parent_id, 'Rejected reparenting must leave the branch under the company.');
            }

            $this->diagnostic('final_invariant_query_started');
            $this->assertSame(0, DB::table('organization_units as child')
                ->join('organization_units as parent', 'parent.id', '=', 'child.parent_id')
                ->where('child.tenant_id', $tenant->getKey())
                ->where('child.id', $branchId)
                ->where('parent.id', $divisionId)
                ->where('parent.unit_type', 'branch')
                ->count(), 'A branch must never remain beneath a parent concurrently changed to branch.');
            $this->diagnostic('final_invariant_query_completed');
        } finally {
            $this->diagnostic('finally_started');
            if (is_resource($server)) {
                $this->diagnostic('server_terminate_started');
                proc_terminate($server);
                $this->diagnostic('server_proc_close_started');
                proc_close($server);
                $this->diagnostic('server_proc_close_completed');
            }
            $this->diagnostic('parent_db_purge_started');
            DB::purge();
            $this->diagnostic('parent_db_purge_completed');
            // Audit events are intentionally append-only and reference the
            // tenant with RESTRICT; this disposable CI test leaves its uniquely
            // named fixture intact rather than bypassing audit immutability.
            @unlink($release);
            foreach ($resultPaths as $resultPath) {
                @unlink($resultPath);
            }
            @unlink($logPath);
            @unlink($driverProbePath);
            @unlink($driverLogPath);
            @unlink($routerPath);
            $this->diagnostic('cleanup_completed');
        }
    }

    private function diagnostic(string $phase, array $context = []): void
    {
        $path = getenv('ARNA_TEST_DIAGNOSTIC_LOG');
        if (! is_string($path) || $path === '') {
            return;
        }

        $record = [
            'timestamp_utc' => gmdate('c'),
            'pid' => getmypid(),
            'phase' => $phase,
            'context' => $context,
        ];
        file_put_contents($path, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    private function insertUnit(int $tenantId, ?int $parentId, string $code, string $type, int $actorId): int
    {
        return (int) DB::table('organization_units')->insertGetId([
            'tenant_id' => $tenantId,
            'parent_id' => $parentId,
            'code' => $code,
            'unit_type' => $type,
            'name_en' => 'Concurrency '.$type,
            'status' => 'active',
            'created_by' => $actorId,
            'updated_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param array<string, int|string> $payload
     * @return array{status:int, body:string, curl_error:string, request_id:string, response_request_id:?string, response_headers:array<string, string>}
     */
    private function sendUpdate(int $port, string $token, int $tenantId, int $unitId, array $payload, string $requestId): array
    {
        $handle = curl_init('http://127.0.0.1:'.$port.'/api/organization/units/'.$unitId);
        $responseHeaders = [];
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'Authorization: Bearer '.$token,
                'X-Tenant-ID: '.$tenantId,
                'X-Request-ID: '.$requestId,
            ],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                $length = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return $length;
            },
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        $decodedBody = json_decode((string) $body, true);
        $bodyRequestId = is_array($decodedBody)
            ? ($decodedBody['error']['request_id'] ?? $decodedBody['request_id'] ?? null)
            : null;
        $responseRequestId = $responseHeaders['x-request-id']
            ?? $responseHeaders['x-correlation-id']
            ?? (is_string($bodyRequestId) ? $bodyRequestId : null);

        // Keep the complete HTTP body, all response headers, both request-ID
        // forms, and transport errors. No response truncation is permitted:
        // the failure payload is part of the regression evidence.
        return [
            'status' => $status,
            'body' => (string) $body,
            'curl_error' => $error,
            'request_id' => $requestId,
            'response_request_id' => $responseRequestId,
            'response_headers' => $responseHeaders,
        ];
    }

    private function waitForHttpServer(int $port, string $logPath): void
    {
        $deadline = microtime(true) + 15;
        do {
            $handle = curl_init('http://127.0.0.1:'.$port.'/api/tenant-context');
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 1,
                CURLOPT_TIMEOUT => 1,
            ]);
            curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            curl_close($handle);
            if ($status !== 0) {
                return;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException('Organization HTTP test server did not become ready: '.(string) file_get_contents($logPath));
    }
}
