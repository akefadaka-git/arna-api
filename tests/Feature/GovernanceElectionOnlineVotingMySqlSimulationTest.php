<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Tests\TestCase;

final class GovernanceElectionOnlineVotingMySqlSimulationTest extends TestCase
{
    private string $connection = 'online_vote_mysql';
    private string $encryptionKey;

    protected function setUp(): void
    {
        parent::setUp();

        if (!filter_var(env('ONLINE_VOTE_MYSQL_TEST', false), FILTER_VALIDATE_BOOLEAN)
            || !env('ONLINE_VOTE_MYSQL_DATABASE')) {
            self::markTestSkipped('This integration suite requires disposable MySQL 8 and must never use SQLite or a production database.');
        }

        config(['database.connections.' . $this->connection => [
            'driver' => 'mysql',
            'host' => env('ONLINE_VOTE_MYSQL_HOST', '127.0.0.1'),
            'port' => env('ONLINE_VOTE_MYSQL_PORT', '3306'),
            'database' => env('ONLINE_VOTE_MYSQL_DATABASE'),
            'username' => env('ONLINE_VOTE_MYSQL_USERNAME', 'root'),
            'password' => env('ONLINE_VOTE_MYSQL_PASSWORD', ''),
            'unix_socket' => '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => 'InnoDB',
            'options' => [\PDO::ATTR_TIMEOUT => 10],
        ]]);
        DB::purge($this->connection);
        self::assertSame('mysql', DB::connection($this->connection)->getDriverName());
        self::assertStringStartsWith('8.', (string) DB::connection($this->connection)->selectOne('SELECT VERSION() AS version')->version);

        $schema = Schema::connection($this->connection);
        $schema->dropIfExists('synthetic_vote_ballots');
        $schema->dropIfExists('synthetic_vote_claims');
        $schema->dropIfExists('synthetic_vote_elections');

        $schema->create('synthetic_vote_elections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->string('status', 16)->default('open');
            $table->unique(['tenant_id', 'election_id'], 'sv_election_tenant_uq');
        });
        $schema->create('synthetic_vote_claims', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->char('voter_key_hash', 64);
            $table->char('idempotency_hash', 64);
            $table->timestamp('claimed_at')->useCurrent();
            $table->unique(['tenant_id', 'election_id', 'voter_key_hash'], 'sv_voter_once_uq');
            $table->unique(['tenant_id', 'election_id', 'idempotency_hash'], 'sv_idempotency_uq');
        });
        $schema->create('synthetic_vote_ballots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('election_id');
            $table->char('receipt', 32)->unique();
            $table->binary('nonce');
            $table->binary('auth_tag');
            $table->longText('ciphertext');
            $table->timestamp('cast_at')->useCurrent();
            $table->index(['tenant_id', 'election_id'], 'sv_ballot_election_ix');
            // Deliberately no voter, credential, claim, or idempotency foreign key.
        });

        DB::connection($this->connection)->table('synthetic_vote_elections')->insert([
            'tenant_id' => 91001, 'election_id' => 70001, 'status' => 'open',
        ]);
        $this->encryptionKey = random_bytes(32);
    }

    protected function tearDown(): void
    {
        if (config('database.connections.' . $this->connection)) {
            $schema = Schema::connection($this->connection);
            $schema->dropIfExists('synthetic_vote_ballots');
            $schema->dropIfExists('synthetic_vote_claims');
            $schema->dropIfExists('synthetic_vote_elections');
            DB::purge($this->connection);
        }
        parent::tearDown();
    }

    public function test_two_independent_mysql_sessions_racing_the_same_synthetic_voter_commit_exactly_one_encrypted_ballot(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
            self::markTestSkipped('Independent-session race test requires pcntl and Unix socket pairs.');
        }

        $children = [];
        $parents = [];
        for ($i = 0; $i < 2; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertIsArray($pair);
            $pid = pcntl_fork();
            if ($pid === -1) {
                self::fail('Unable to fork independent MySQL test session.');
            }
            if ($pid === 0) {
                fclose($pair[0]);
                try {
                    fread($pair[1], 1);
                    DB::purge($this->connection);
                    $db = DB::connection($this->connection);
                    $connectionId = (int) $db->selectOne('SELECT CONNECTION_ID() AS id')->id;
                    $db->beginTransaction();
                    $db->table('synthetic_vote_claims')->insert([
                        'tenant_id' => 91001,
                        'election_id' => 70001,
                        'voter_key_hash' => hash('sha256', 'SYNTH-VOTER-0001'),
                        'idempotency_hash' => hash('sha256', 'SYNTH-IDEMPOTENCY-0001'),
                    ]);
                    $nonce = random_bytes(12);
                    $tag = '';
                    $ciphertext = openssl_encrypt('candidate:11', 'aes-256-gcm', $this->encryptionKey, OPENSSL_RAW_DATA, $nonce, $tag);
                    if ($ciphertext === false) {
                        throw new \RuntimeException('Synthetic ballot encryption failed.');
                    }
                    $db->table('synthetic_vote_ballots')->insert([
                        'tenant_id' => 91001,
                        'election_id' => 70001,
                        'receipt' => bin2hex(random_bytes(16)),
                        'nonce' => $nonce,
                        'auth_tag' => $tag,
                        'ciphertext' => $ciphertext,
                    ]);
                    $db->commit();
                    fwrite($pair[1], 'accepted:' . $connectionId);
                } catch (\Throwable $exception) {
                    try {
                        DB::connection($this->connection)->rollBack();
                    } catch (\Throwable) {
                    }
                    $message = str_contains(strtolower($exception->getMessage()), 'duplicate')
                        || str_contains(strtolower($exception->getMessage()), 'unique')
                        ? 'duplicate:' . $connectionId
                        : 'error:' . get_class($exception) . ':' . $exception->getMessage();
                    fwrite($pair[1], $message);
                }
                fclose($pair[1]);
                exit(0);
            }
            fclose($pair[1]);
            $children[] = $pid;
            $parents[] = $pair[0];
        }

        foreach ($parents as $socket) {
            fwrite($socket, 'G');
        }
        $outcomes = [];
        foreach ($parents as $socket) {
            stream_set_timeout($socket, 30);
            $outcomes[] = stream_get_contents($socket);
            fclose($socket);
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            self::assertTrue(pcntl_wifexited($status));
            self::assertSame(0, pcntl_wexitstatus($status));
        }

        self::assertCount(1, array_filter($outcomes, static fn (string $result): bool => str_starts_with($result, 'accepted:')), implode('|', $outcomes));
        self::assertCount(1, array_filter($outcomes, static fn (string $result): bool => str_starts_with($result, 'duplicate:')), implode('|', $outcomes));
        $connectionIds = array_map(static fn (string $result): int => (int) substr($result, strpos($result, ':') + 1), array_filter($outcomes, static fn (string $result): bool => str_starts_with($result, 'accepted:') || str_starts_with($result, 'duplicate:')));
        self::assertCount(2, array_unique($connectionIds), 'Both contenders must use separate MySQL server sessions.');
        self::assertSame(1, DB::connection($this->connection)->table('synthetic_vote_claims')->count());
        self::assertSame(1, DB::connection($this->connection)->table('synthetic_vote_ballots')->count());

        $ballot = DB::connection($this->connection)->table('synthetic_vote_ballots')->first();
        self::assertFalse(str_contains($ballot->ciphertext, 'candidate:11'));
        self::assertFalse(property_exists($ballot, 'voter_key_hash'));
        self::assertFalse(property_exists($ballot, 'idempotency_hash'));

        $plain = openssl_decrypt($ballot->ciphertext, 'aes-256-gcm', $this->encryptionKey, OPENSSL_RAW_DATA, $ballot->nonce, $ballot->auth_tag);
        self::assertSame('candidate:11', $plain);

        DB::connection($this->connection)->table('synthetic_vote_elections')
            ->where('tenant_id', 91001)->where('election_id', 70001)->update(['status' => 'closed']);
        self::assertSame('closed', DB::connection($this->connection)->table('synthetic_vote_elections')->value('status'));

        // Tally only after closure, decrypting the anonymous ballot payloads.
        $tally = [11 => 0, 12 => 0];
        foreach (DB::connection($this->connection)->table('synthetic_vote_ballots')->get() as $storedBallot) {
            $candidatePayload = openssl_decrypt(
                $storedBallot->ciphertext,
                'aes-256-gcm',
                $this->encryptionKey,
                OPENSSL_RAW_DATA,
                $storedBallot->nonce,
                $storedBallot->auth_tag
            );
            self::assertIsString($candidatePayload);
            self::assertMatchesRegularExpression('/^candidate:(11|12)$/', $candidatePayload);
            $candidateId = (int) substr($candidatePayload, strlen('candidate:'));
            $tally[$candidateId]++;
        }
        self::assertSame([11 => 1, 12 => 0], $tally);
    }
}
