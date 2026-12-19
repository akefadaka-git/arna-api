<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceOnlineVotingTestService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

#[Group('isolated-mysql-concurrency')]
final class GovernanceOnlineVotingConcurrencyTest extends TestCase
{
    private int $tenantId;
    private int $electionId;
    private int $shareholderId;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('The independent-session concurrency acceptance test requires MySQL.');
        }

        putenv('ARNA_ONLINE_VOTING_TEST_ENABLED=true');

        $suffix = bin2hex(random_bytes(5));
        $tenant = Tenant::query()->create([
            'name_am' => 'የድምፅ ውድድር ሙከራ',
            'name_en' => 'Synthetic concurrent election',
            'slug' => 'online-race-' . $suffix,
            'domain' => 'online-race-' . $suffix . '.example.test',
            'is_active' => true,
        ]);
        $this->tenantId = (int) $tenant->id;

        $actorId = (int) DB::table('users')->insertGetId([
            'first_name_en' => 'Synthetic',
            'father_name_en' => 'Race Actor',
            'email' => 'race-' . $suffix . '@example.test',
            'password' => bcrypt('not-used'),
            'locale' => 'am',
            'is_active' => true,
            'default_tenant_id' => $this->tenantId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $this->tenantId,
            'shareholder_number' => 'SYN-RACE-' . $suffix,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Synthetic',
            'father_name_en' => 'Race Holder',
            'grandfather_name_en' => 'Test',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->electionId = (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $this->tenantId,
            'code' => 'SYN-RACE-' . $suffix,
            'election_scope' => 'board',
            'election_type' => 'board',
            'governance_model' => 'share_company',
            'electorate_basis' => 'shareholders_on_record_date',
            'vote_weight_basis' => 'eligible_shares',
            'ballot_secrecy' => 'secret',
            'status' => 'authorized',
            'rule_set_version' => 'synthetic-race-v1',
            'rule_set_digest' => str_repeat('b', 64),
            'timezone' => 'Africa/Addis_Ababa',
            'scheduled_start_at' => now('UTC')->subMinute(),
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('governance_election_entitlement_claims')->insert([
            'tenant_id' => $this->tenantId,
            'election_id' => $this->electionId,
            'shareholder_id' => $this->shareholderId,
            'channel' => 'personal',
            'status' => 'reserved',
            'reserved_by' => $actorId,
            'reserved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $issued = app(GovernanceOnlineVotingTestService::class)->issueCredential(
            $this->tenantId,
            $this->electionId,
            $this->shareholderId
        );
        $this->credential = $issued['credential'];
    }

    private string $credential;

    public function test_two_independent_mysql_sessions_racing_actual_cast_consume_one_entitlement_and_create_one_ballot(): void
    {
        self::assertTrue(function_exists('pcntl_fork'), 'The MySQL race test requires the pcntl extension.');
        self::assertTrue(function_exists('stream_socket_pair'), 'The MySQL race test requires Unix socket-pair support.');

        $baseConnection = (string) config('database.default');
        $connectionConfig = config('database.connections.' . $baseConnection);
        self::assertIsArray($connectionConfig, 'The configured MySQL connection must be available.');

        $workers = [];
        for ($index = 0; $index < 2; $index++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertIsArray($pair, 'Could not create the worker synchronization socket.');

            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid, 'Could not fork an independent MySQL worker.');

            if ($pid === 0) {
                fclose($pair[0]);
                $workerSocket = $pair[1];

                $connectionId = null;
                try {
                    fwrite($workerSocket, "READY\n");
                    fflush($workerSocket);
                    if (trim((string) fgets($workerSocket)) !== 'GO') {
                        throw new \RuntimeException('Race barrier was not released.');
                    }

                    $alias = 'online_vote_race_' . $index;
                    config(['database.connections.' . $alias => $connectionConfig]);
                    DB::setDefaultConnection($alias);
                    DB::purge($alias);

                    $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
                    $result = app(GovernanceOnlineVotingTestService::class)->cast(
                        $this->tenantId,
                        $this->electionId,
                        $this->credential,
                        'race-idempotency-' . $index . '-' . str_repeat('x', 20),
                        [11, 14]
                    );

                    $payload = [
                        'status' => 'accepted',
                        'connection_id' => $connectionId,
                        'ballot_id' => (int) $result['ballot_id'],
                    ];
                } catch (ConflictHttpException $exception) {
                    $payload = [
                        'status' => 'rejected',
                        'connection_id' => $connectionId,
                        'reason' => $exception->getMessage(),
                    ];
                } catch (\Throwable $exception) {
                    $payload = [
                        'status' => 'error',
                        'connection_id' => $connectionId,
                        'class' => get_class($exception),
                        'reason' => $exception->getMessage(),
                    ];
                }

                fwrite($workerSocket, json_encode($payload, JSON_THROW_ON_ERROR) . "\n");
                fflush($workerSocket);
                fclose($workerSocket);
                exit(0);
            }

            fclose($pair[1]);
            $workers[] = ['pid' => $pid, 'socket' => $pair[0]];
        }

        // Both workers must be ready before either is allowed to enter cast().
        foreach ($workers as $worker) {
            self::assertSame("READY", trim((string) fgets($worker['socket'])));
        }
        foreach ($workers as $worker) {
            fwrite($worker['socket'], "GO\n");
            fflush($worker['socket']);
        }

        $outcomes = [];
        foreach ($workers as $worker) {
            $line = trim((string) fgets($worker['socket']));
            fclose($worker['socket']);
            self::assertNotSame('', $line, 'A race worker exited without returning its outcome.');
            $outcomes[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            pcntl_waitpid($worker['pid'], $status);
            self::assertTrue(pcntl_wifexited($status), 'A race worker did not exit normally.');
            self::assertSame(0, pcntl_wexitstatus($status), 'A race worker exited unsuccessfully.');
        }

        $statuses = array_column($outcomes, 'status');
        sort($statuses);
        self::assertSame(['accepted', 'rejected'], $statuses, 'Exactly one service cast must win the race.');

        $connectionIds = array_values(array_filter(array_column($outcomes, 'connection_id')));
        self::assertCount(2, $connectionIds, 'Both successful database handshakes must report a MySQL session ID.');
        self::assertCount(2, array_unique($connectionIds), 'The two workers must use distinct MySQL sessions.');

        $verifyAlias = 'online_vote_race_verify';
        config(['database.connections.' . $verifyAlias => $connectionConfig]);
        DB::purge($verifyAlias);
        $verify = DB::connection($verifyAlias);

        self::assertSame(1, $verify->table('governance_online_ballots')
            ->where('tenant_id', $this->tenantId)->where('election_id', $this->electionId)->count());
        self::assertSame(1, $verify->table('governance_online_vote_credentials')
            ->where('tenant_id', $this->tenantId)->where('election_id', $this->electionId)
            ->where('shareholder_id', $this->shareholderId)->where('status', 'consumed')->count());
        self::assertSame(1, $verify->table('governance_election_entitlement_claims')
            ->where('tenant_id', $this->tenantId)->where('election_id', $this->electionId)
            ->where('shareholder_id', $this->shareholderId)->where('status', 'consumed')->count());
        self::assertSame(0, $verify->table('governance_election_entitlement_claims')
            ->where('tenant_id', $this->tenantId)->where('election_id', $this->electionId)
            ->where('shareholder_id', $this->shareholderId)->where('status', 'reserved')->count());
        self::assertSame(1, $verify->table('governance_online_vote_events')
            ->where('tenant_id', $this->tenantId)->where('election_id', $this->electionId)
            ->where('event_type', 'ballot.cast')->count());
    }
}
