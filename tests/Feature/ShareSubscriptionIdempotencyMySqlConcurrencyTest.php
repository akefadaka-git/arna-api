<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareClass;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareSubscription;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareSubscriptionEvent;
use MaaleArna\Arna\Core\Domains\Shareholder\Services\SubscriptionService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Throwable;
use Tests\TestCase;

final class ShareSubscriptionIdempotencyMySqlConcurrencyTest extends TestCase
{
    #[Test]
    public function concurrent_identical_requests_return_one_subscription_and_one_creation_event(): void
    {
        $fixture = $this->fixture();
        $outcomes = $this->race(
            $fixture,
            [$fixture['shareholder_id'], $fixture['shareholder_id']],
            [1, 1],
            'same-request',
        );

        $this->assertSame([0, 0], $outcomes['exit_codes']);
        $this->assertCount(2, array_filter($outcomes['results'], static fn (string $value): bool => str_starts_with($value, 'success:')));
        $ids = array_map(static fn (string $value): string => substr($value, strlen('success:')), $outcomes['results']);
        $this->assertCount(1, array_unique($ids), 'Both callers must receive the same persisted subscription.');
        $this->assertSame(1, ShareSubscription::query()->where('tenant_id', $fixture['tenant_id'])->where('idempotency_key', $fixture['same_key'])->count());
        $this->assertSame(1, ShareSubscriptionEvent::query()->where('tenant_id', $fixture['tenant_id'])->where('event_type', 'created')->count());
        $this->cleanup($fixture);
    }

    #[Test]
    public function concurrent_different_payloads_using_one_key_return_one_success_and_one_validation_conflict(): void
    {
        $fixture = $this->fixture();
        $outcomes = $this->race(
            $fixture,
            [$fixture['shareholder_id'], $fixture['other_shareholder_id']],
            [1, 2],
            'conflicting-request',
        );

        $this->assertSame([0, 0], $outcomes['exit_codes']);
        $this->assertCount(1, array_filter($outcomes['results'], static fn (string $value): bool => str_starts_with($value, 'success:')));
        $this->assertCount(1, array_filter($outcomes['results'], static fn (string $value): bool => $value === 'conflict'));
        $this->assertSame(1, ShareSubscription::query()->where('tenant_id', $fixture['tenant_id'])->where('idempotency_key', $fixture['conflict_key'])->count());
        $subscription = ShareSubscription::query()->where('tenant_id', $fixture['tenant_id'])->where('idempotency_key', $fixture['conflict_key'])->firstOrFail();
        $this->assertSame(1, $subscription->events()->where('event_type', 'created')->count());
        $this->cleanup($fixture);
    }

    /**
     * @return array<string, int|string>
     */
    private function fixture(): array
    {
        if (DB::connection()->getDriverName() !== 'mysql'
            || !function_exists('pcntl_fork')
            || getenv('ARNA_RUN_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires the dedicated MySQL concurrency workflow and pcntl.');
        }

        $suffix = bin2hex(random_bytes(6));
        $tenant = Tenant::query()->create([
            'slug' => 'sub-idem-'.$suffix,
            'name_am' => 'የድግግሞሽ ሙከራ',
            'name_en' => 'Subscription Idempotency Test',
            'domain' => $suffix.'.subscription-idempotency.test',
            'is_active' => true,
        ]);
        $actor = User::factory()->create(['default_tenant_id' => $tenant->id]);
        $shareholder = Shareholder::query()->create([
            'tenant_id' => $tenant->id,
            'shareholder_type' => 'individual',
            'first_name_am' => 'የመጀመሪያ',
            'is_active' => true,
        ]);
        $otherShareholder = Shareholder::query()->create([
            'tenant_id' => $tenant->id,
            'shareholder_type' => 'individual',
            'first_name_am' => 'ሁለተኛ',
            'is_active' => true,
        ]);
        $shareClass = ShareClass::query()->create([
            'code' => 'IDEM-'.$suffix,
            'name_am' => 'የድግግሞሽ ክፍል',
            'name_en' => 'Idempotency Test Class',
            'par_value' => '10000.0000',
            'currency' => 'ETB',
            'is_active' => true,
            'is_treasury_eligible' => false,
        ]);

        return [
            'tenant_id' => (int) $tenant->id,
            'actor_id' => (int) $actor->id,
            'shareholder_id' => (int) $shareholder->id,
            'other_shareholder_id' => (int) $otherShareholder->id,
            'share_class_id' => (int) $shareClass->id,
            'same_key' => 'same-'.$suffix,
            'conflict_key' => 'conflict-'.$suffix,
            'suffix' => $suffix,
        ];
    }

    /**
     * @param array<string, int|string> $fixture
     * @param array{0:int,1:int} $shareholderIds
     * @param array{0:int,1:int} $quantities
     * @return array{exit_codes:array<int,int>,results:array<int,string>}
     */
    private function race(array $fixture, array $shareholderIds, array $quantities, string $keyType): array
    {
        $key = $keyType === 'same-request' ? (string) $fixture['same_key'] : (string) $fixture['conflict_key'];
        $release = tempnam(sys_get_temp_dir(), 'arna-sub-idem-release-');
        $ready = [
            tempnam(sys_get_temp_dir(), 'arna-sub-idem-ready-'),
            tempnam(sys_get_temp_dir(), 'arna-sub-idem-ready-'),
        ];
        $results = [
            tempnam(sys_get_temp_dir(), 'arna-sub-idem-result-'),
            tempnam(sys_get_temp_dir(), 'arna-sub-idem-result-'),
        ];
        $insertReady = [
            tempnam(sys_get_temp_dir(), 'arna-sub-idem-insert-ready-'),
            tempnam(sys_get_temp_dir(), 'arna-sub-idem-insert-ready-'),
        ];
        @unlink($release);
        foreach (array_merge($ready, $results, $insertReady) as $path) {
            @unlink($path);
        }

        DB::disconnect();
        $children = [];

        try {
            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new RuntimeException('Unable to fork subscription idempotency worker.');
                }
                if ($pid === 0) {
                    try {
                        DB::purge();
                        $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;
                        file_put_contents($ready[$index], (string) $connectionId);
                        $deadline = microtime(true) + 20;
                        while (!is_file($release) && microtime(true) < $deadline) {
                            usleep(10000);
                        }
                        if (!is_file($release)) {
                            throw new RuntimeException('Timed out waiting for subscription worker release.');
                        }

                        $actor = User::query()->findOrFail((int) $fixture['actor_id']);
                        if ($keyType === 'conflicting-request') {
                            ShareSubscription::creating(function () use ($index, $insertReady): void {
                                file_put_contents($insertReady[$index], 'ready');
                                $insertDeadline = microtime(true) + 20;
                                while (
                                    (!is_file($insertReady[0]) || !is_file($insertReady[1]))
                                    && microtime(true) < $insertDeadline
                                ) {
                                    usleep(10000);
                                }
                                if (!is_file($insertReady[0]) || !is_file($insertReady[1])) {
                                    throw new RuntimeException('Timed out synchronizing competing idempotency inserts.');
                                }
                            });
                        }
                        $subscription = app(SubscriptionService::class)->createDraft(
                            (int) $fixture['tenant_id'],
                            $actor,
                            $shareholderIds[$index],
                            (int) $fixture['share_class_id'],
                            $quantities[$index],
                            $key,
                        );
                        file_put_contents($results[$index], 'success:'.$subscription->getKey());
                        exit(0);
                    } catch (ValidationException) {
                        file_put_contents($results[$index], 'conflict');
                        exit(0);
                    } catch (Throwable $exception) {
                        file_put_contents($results[$index], 'error:'.$exception::class.':'.$exception->getMessage());
                        exit(1);
                    }
                }
                $children[] = $pid;
            }

            $deadline = microtime(true) + 20;
            while ((!is_file($ready[0]) || !is_file($ready[1])) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($ready[0], 'First MySQL worker did not become ready.');
            $this->assertFileExists($ready[1], 'Second MySQL worker did not become ready.');
            $connectionIds = [
                trim((string) file_get_contents($ready[0])),
                trim((string) file_get_contents($ready[1])),
            ];
            $this->assertNotSame($connectionIds[0], $connectionIds[1], 'Workers must use distinct MySQL server connections.');
            file_put_contents($release, 'go');

            $exitCodes = [];
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
                $exitCodes[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 99;
            }
            $workerResults = array_map(
                static fn (string $path): string => is_file($path) ? trim((string) file_get_contents($path)) : 'missing-result',
                $results,
            );

            $this->assertSame([0, 0], $exitCodes, 'Workers must finish without infrastructure errors: '.json_encode($workerResults));
            return ['exit_codes' => $exitCodes, 'results' => $workerResults];
        } finally {
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status, WNOHANG);
            }
            DB::purge();
            @unlink($release);
            foreach (array_merge($ready, $results, $insertReady) as $path) {
                @unlink($path);
            }
        }
    }

    /**
     * @param array<string, int|string> $fixture
     */
    private function cleanup(array $fixture): void
    {
        DB::purge();
        $subscriptionIds = ShareSubscription::query()
            ->where('tenant_id', $fixture['tenant_id'])
            ->pluck('id');
        ShareSubscriptionEvent::query()->whereIn('share_subscription_id', $subscriptionIds)->delete();
        ShareSubscription::query()->whereIn('id', $subscriptionIds)->delete();
        Shareholder::query()->where('tenant_id', $fixture['tenant_id'])->delete();
        ShareClass::query()->whereKey((int) $fixture['share_class_id'])->delete();
        User::query()->whereKey((int) $fixture['actor_id'])->delete();
        Tenant::query()->whereKey((int) $fixture['tenant_id'])->delete();
    }
}
