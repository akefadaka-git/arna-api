<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;
use Throwable;

final class GovernanceElectionEntitlementMySqlConcurrencyTest extends TestCase
{
    #[Test]
    public function independent_mysql_connections_cannot_reserve_different_channels_for_one_elector(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql'
            || ! function_exists('pcntl_fork')
            || getenv('ARNA_RUN_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires the dedicated MySQL concurrency workflow and pcntl.');
        }

        $suffix = bin2hex(random_bytes(5));
        $tenant = Tenant::query()->create([
            'name_am' => 'የውክልና ግጭት ሙከራ',
            'name_en' => 'Proxy Entitlement Concurrency',
            'slug' => 'proxy-entitlement-'.$suffix,
            'domain' => $suffix.'.proxy-entitlement.test',
            'is_active' => true,
        ]);

        $actor = User::query()->create([
            'first_name_en' => 'Entitlement',
            'father_name_en' => 'Concurrency',
            'email' => 'entitlement-'.$suffix.'@example.test',
            'password' => bcrypt('not-used-in-test'),
            'locale' => 'am',
            'is_active' => true,
            'default_tenant_id' => $tenant->id,
        ]);
        $actor->tenants()->attach($tenant->id, ['joined_at' => now()]);

        $shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_number' => 'SH-'.$suffix,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Concurrent Holder',
            'father_name_en' => 'Proxy',
            'grandfather_name_en' => 'Test',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $electionId = (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'PROXY-CONFLICT-'.$suffix,
            'title_en' => 'Proxy channel conflict concurrency test',
            'election_scope' => 'board',
            'election_type' => 'board',
            'governance_model' => 'share_company',
            'electorate_basis' => 'shareholders_on_record_date',
            'vote_weight_basis' => 'eligible_shares',
            'ballot_secrecy' => 'secret',
            'timezone' => 'Africa/Addis_Ababa',
            'status' => 'scheduled',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $outcomes = $this->raceIndependentConnections(
                function (int $index) use ($tenant, $electionId, $shareholderId, $actor): void {
                    DB::table('governance_election_entitlement_claims')->insert([
                        'tenant_id' => $tenant->id,
                        'election_id' => $electionId,
                        'shareholder_id' => $shareholderId,
                        'channel' => $index === 0 ? 'personal' : 'physical',
                        'status' => 'reserved',
                        'reserved_by' => $actor->id,
                        'reserved_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                },
            );

            self::assertCount(1, array_filter($outcomes, static fn (string $value): bool => $value === 'success'));
            self::assertCount(
                1,
                array_filter($outcomes, static fn (string $value): bool => $value === 'constraint'),
                'The unique tenant/election/shareholder key must reject the competing channel reservation.',
            );
            self::assertSame(1, DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenant->id)
                ->where('election_id', $electionId)
                ->where('shareholder_id', $shareholderId)
                ->count());
        } finally {
            DB::purge();
            DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenant->id)->where('election_id', $electionId)->delete();
            DB::table('governance_elections')->where('tenant_id', $tenant->id)->where('id', $electionId)->delete();
            DB::table('shareholders')->where('tenant_id', $tenant->id)->where('id', $shareholderId)->delete();
            DB::table('tenant_memberships')->where('user_id', $actor->id)->delete();
            DB::table('users')->where('id', $actor->id)->delete();
            DB::table('tenants')->where('id', $tenant->id)->delete();
        }
    }

    /**
     * Start two workers together; each worker purges inherited connection
     * state and opens an independent PDO connection after the fork.
     *
     * @param callable(int): mixed $operation
     * @return list<string>
     */
    private function raceIndependentConnections(callable $operation): array
    {
        $release = tempnam(sys_get_temp_dir(), 'arna-proxy-release-');
        $resultPaths = [
            tempnam(sys_get_temp_dir(), 'arna-proxy-result-'),
            tempnam(sys_get_temp_dir(), 'arna-proxy-result-'),
        ];
        @unlink($release);
        foreach ($resultPaths as $resultPath) {
            @unlink($resultPath);
        }

        DB::disconnect();
        $children = [];

        try {
            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new RuntimeException('Unable to fork proxy entitlement concurrency worker.');
                }

                if ($pid === 0) {
                    DB::purge();
                    $deadline = microtime(true) + 10;
                    while (! file_exists($release) && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    if (! file_exists($release)) {
                        file_put_contents($resultPaths[$index], 'error:release-timeout');
                        exit(2);
                    }

                    try {
                        $operation($index);
                        file_put_contents($resultPaths[$index], 'success');
                        exit(0);
                    } catch (QueryException) {
                        file_put_contents($resultPaths[$index], 'constraint');
                        exit(0);
                    } catch (Throwable $exception) {
                        file_put_contents($resultPaths[$index], 'error:'.get_class($exception).':'.$exception->getMessage());
                        exit(3);
                    }
                }

                $children[] = $pid;
            }

            file_put_contents($release, 'go');
            $exitCodes = [];
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $exitCodes[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 99;
            }

            $outcomes = array_map(
                static fn (string $resultPath): string => is_file($resultPath)
                    ? trim((string) file_get_contents($resultPath))
                    : 'missing-result',
                $resultPaths,
            );
            self::assertSame(
                [0, 0],
                $exitCodes,
                'Both MySQL workers must finish without infrastructure errors. Outcomes: '.json_encode($outcomes, JSON_UNESCAPED_SLASHES),
            );

            return $outcomes;
        } finally {
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status, WNOHANG);
            }
            DB::purge();
            @unlink($release);
            foreach ($resultPaths as $resultPath) {
                @unlink($resultPath);
            }
        }
    }
}
