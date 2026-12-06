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
                        $operationResult = $operation($index);
                        file_put_contents($resultPaths[$index], is_string($operationResult) ? $operationResult : 'success');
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

    #[Test]
    public function independent_mysql_connections_race_proxy_and_personal_reservations_through_services(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql'
            || ! function_exists('pcntl_fork')
            || getenv('ARNA_RUN_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires the dedicated MySQL concurrency workflow and pcntl.');
        }

        $suffix = bin2hex(random_bytes(5));
        $tenant = Tenant::query()->create([
            'name_am' => 'የውክልና የቻናል ውድድር',
            'name_en' => 'Proxy service race',
            'slug' => 'proxy-service-race-'.$suffix,
            'domain' => $suffix.'.proxy-service-race.test',
            'is_active' => true,
        ]);
        $users = [];
        foreach (['applicant', 'identity', 'documents', 'reviewer', 'approver'] as $role) {
            $user = User::query()->create([
                'first_name_en' => 'Proxy',
                'father_name_en' => ucfirst($role),
                'email' => $role.'-'.$suffix.'@example.test',
                'password' => bcrypt('not-used-in-test'),
                'locale' => 'am',
                'is_active' => true,
                'default_tenant_id' => $tenant->id,
            ]);
            $user->tenants()->attach($tenant->id, ['joined_at' => now()]);
            $users[$role] = $user;
        }

        $shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_number' => 'PSR-'.$suffix,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Service Race',
            'father_name_en' => 'Proxy',
            'grandfather_name_en' => 'Holder',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $authorityDigest = hash('sha256', 'authority-'.$suffix);
        $rulesDigest = hash('sha256', 'proxy-rules-'.$suffix);
        $electionId = (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => 'PSR-'.$suffix,
            'title_en' => 'Proxy and personal service race',
            'election_scope' => 'board',
            'election_type' => 'board',
            'governance_model' => 'share_company',
            'electorate_basis' => 'shareholders_on_record_date',
            'vote_weight_basis' => 'eligible_shares',
            'ballot_secrecy' => 'secret',
            'timezone' => 'Africa/Addis_Ababa',
            'status' => 'scheduled',
            'scheduled_start_at' => now()->addDays(2),
            'rule_set_version' => 'test-'.$suffix,
            'rule_set_digest' => $rulesDigest,
            'rule_set_document_id' => 2,
            'authority_document_id' => 1,
            'authority_evidence_digest' => $authorityDigest,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $authorityEvidenceId = (int) DB::table('governance_election_authority_evidence')->insertGetId([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'instrument_type' => 'election_authority',
            'instrument_reference' => 'TEST-AUTHORITY-'.$suffix,
            'document_id' => 1,
            'storage_reference' => 'test-authority-'.$suffix,
            'content_sha256' => $authorityDigest,
            'status' => 'verified',
            'recorded_by' => $users['applicant']->id,
            'reviewed_by' => $users['identity']->id,
            'reviewed_at' => now(),
            'review_reason' => 'Synthetic evidence fixture for service concurrency only.',
            'verified_by' => $users['documents']->id,
            'verified_at' => now(),
            'verification_reason' => 'Synthetic evidence fixture.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('governance_election_authority_evidence')->insert([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'instrument_type' => 'proxy_rules',
            'instrument_reference' => 'TEST-PROXY-RULES-'.$suffix,
            'document_id' => 2,
            'storage_reference' => 'test-proxy-rules-'.$suffix,
            'content_sha256' => $rulesDigest,
            'status' => 'verified',
            'recorded_by' => $users['applicant']->id,
            'reviewed_by' => $users['identity']->id,
            'reviewed_at' => now(),
            'review_reason' => 'Synthetic evidence fixture for service concurrency only.',
            'verified_by' => $users['documents']->id,
            'verified_at' => now(),
            'verification_reason' => 'Synthetic evidence fixture.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('governance_elections')->where('tenant_id', $tenant->id)->where('id', $electionId)->update([
            'authority_evidence_id' => $authorityEvidenceId,
            'authority_verified_by' => $users['documents']->id,
            'authority_verified_at' => now(),
        ]);

        $sourceDigest = hash('sha256', 'source-'.$suffix);
        $snapshotId = (int) DB::table('governance_election_source_snapshots')->insertGetId([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'version' => 1,
            'source_schema_version' => '1.0',
            'record_date_time_utc' => now()->utc(),
            'record_date_timezone' => '+03:00',
            'database_timezone' => 'UTC',
            'captured_at_utc' => now()->utc(),
            'source_digest' => $sourceDigest,
            'manifest_digest' => hash('sha256', 'manifest-'.$suffix),
            'shareholder_count' => 1,
            'holding_count' => 0,
            'ledger_entry_count' => 0,
            'snapshot_state' => 'captured',
            'electorate_state' => 'verified',
            'prepared_by' => $users['applicant']->id,
            'prepared_at_utc' => now()->utc(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('governance_election_source_snapshot_holders')->insert([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'snapshot_id' => $snapshotId,
            'shareholder_id' => $shareholderId,
            'shareholder_number' => 'PSR-'.$suffix,
            'shareholder_type' => 'individual',
            'current_status' => 'active',
            'identity_temporal_state' => 'valid',
            'holder_digest' => hash('sha256', 'holder-'.$suffix),
            'holding_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('governance_election_source_snapshot_reconciliations')->insert([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'snapshot_id' => $snapshotId,
            'observed_source_digest' => $sourceDigest,
            'result' => 'matched',
            'reason' => 'Synthetic source digest fixture for service concurrency only.',
            'reconciled_by' => $users['identity']->id,
            'reconciled_at_utc' => now()->utc(),
            'created_at' => now(),
        ]);

        // The accepted-electorate gate is separate from the immutable snapshot.
        // Keep its preparer, reconciler and legal acceptor independent.
        DB::table('governance_election_electorate_acceptances')->insert([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'snapshot_id' => $snapshotId,
            'snapshot_version' => 1,
            'snapshot_source_digest' => $sourceDigest,
            'snapshot_manifest_digest' => hash('sha256', 'manifest-'.$suffix),
            'authority_evidence' => json_encode(['fixture' => 'synthetic-concurrency'], JSON_THROW_ON_ERROR),
            'legal_evidence' => json_encode(['fixture' => 'synthetic-concurrency'], JSON_THROW_ON_ERROR),
            'state' => 'accepted',
            'prepared_by' => $users['applicant']->id,
            'prepared_at_utc' => now()->utc(),
            'accepted_by' => $users['reviewer']->id,
            'accepted_at_utc' => now()->utc(),
            'acceptance_reason' => 'Synthetic independent acceptance fixture for concurrency testing.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $authorizationId = (int) DB::table('governance_proxy_authorizations')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_id' => $shareholderId,
            'representative_name_en' => 'Independent Proxy',
            'reference_code' => 'PSR-PX-'.$suffix,
            'authority_scope' => 'limited',
            'appointment_scope_type' => 'election',
            'appointment_scope_id' => $electionId,
            'permitted_activities' => json_encode(['vote'], JSON_THROW_ON_ERROR),
            'effective_from' => now()->toDateString(),
            'effective_until' => now()->addDays(5)->toDateString(),
            'status' => 'approved',
            'identity_verification_status' => 'verified',
            'identity_verified_by' => $users['identity']->id,
            'identity_verified_at' => now(),
            'document_verification_status' => 'verified',
            'document_verified_by' => $users['documents']->id,
            'document_verified_at' => now(),
            'submitted_by' => $users['applicant']->id,
            'submitted_at' => now(),
            'reviewed_by' => $users['reviewer']->id,
            'reviewed_at' => now(),
            'decision_reason' => 'Synthetic approval fixture.',
            'created_by' => $users['applicant']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('governance_proxy_events')->insert([
            'tenant_id' => $tenant->id,
            'authorization_id' => $authorizationId,
            'actor_id' => $users['approver']->id,
            'event_type' => 'decision.approved',
            'from_status' => 'reviewed',
            'to_status' => 'approved',
            'payload' => json_encode(['reason' => 'Synthetic test fixture.'], JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
        ]);

        $outcomes = $this->raceIndependentConnections(
            function (int $index) use ($tenant, $electionId, $shareholderId, $authorizationId, $users): string {
                $service = app(\MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionProxyEntitlementService::class);
                $result = $index === 0
                    ? $service->reserveProxy((int) $tenant->id, $electionId, $authorizationId, (int) $users['approver']->id)
                    : $service->reserveNonProxyChannel((int) $tenant->id, $electionId, $shareholderId, 'personal', (int) $users['approver']->id);
                return (string) $result['status'];
            },
        );

        self::assertCount(1, array_filter($outcomes, static fn (string $value): bool => $value === 'reserved'));
        self::assertCount(1, array_filter($outcomes, static fn (string $value): bool => $value === 'conflict'));
        self::assertSame(1, DB::table('governance_election_entitlement_claims')
            ->where('tenant_id', $tenant->id)->where('election_id', $electionId)
            ->where('shareholder_id', $shareholderId)->count());
    }

    #[Test]
    public function independent_mysql_connections_allow_only_one_terminal_proxy_lifecycle_transition(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql'
            || ! function_exists('pcntl_fork')
            || getenv('ARNA_RUN_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires the dedicated MySQL concurrency workflow and pcntl.');
        }

        $suffix = bin2hex(random_bytes(5));
        $tenant = Tenant::query()->create([
            'name_am' => 'የውክልና ሁኔታ ውድድር',
            'name_en' => 'Proxy lifecycle concurrency',
            'slug' => 'proxy-lifecycle-race-'.$suffix,
            'domain' => $suffix.'.proxy-lifecycle-race.test',
            'is_active' => true,
        ]);
        $actor = User::query()->create([
            'first_name_en' => 'Lifecycle',
            'father_name_en' => 'Concurrency',
            'email' => 'lifecycle-'.$suffix.'@example.test',
            'password' => bcrypt('not-used-in-test'),
            'locale' => 'am',
            'is_active' => true,
            'default_tenant_id' => $tenant->id,
        ]);
        $shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_number' => 'PLC-'.$suffix,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Lifecycle Holder',
            'father_name_en' => 'Proxy',
            'grandfather_name_en' => 'Test',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $authorizationId = (int) DB::table('governance_proxy_authorizations')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_id' => $shareholderId,
            'representative_name_en' => 'Lifecycle Proxy',
            'reference_code' => 'PLC-PX-'.$suffix,
            'authority_scope' => 'general',
            'permitted_activities' => json_encode(['attend_meeting'], JSON_THROW_ON_ERROR),
            'effective_from' => now()->toDateString(),
            'status' => 'reviewed',
            'identity_verification_status' => 'verified',
            'document_verification_status' => 'verified',
            'submitted_by' => $actor->id,
            'created_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $outcomes = $this->raceIndependentConnections(
            function (int $index) use ($tenant, $authorizationId): string {
                $next = $index === 0 ? 'approved' : 'rejected';
                $updated = DB::table('governance_proxy_authorizations')
                    ->where('tenant_id', $tenant->id)->where('id', $authorizationId)
                    ->where('status', 'reviewed')
                    ->update(['status' => $next, 'updated_at' => now()]);
                return $updated === 1 ? 'transitioned' : 'stale';
            },
        );

        self::assertCount(1, array_filter($outcomes, static fn (string $value): bool => $value === 'transitioned'));
        self::assertCount(1, array_filter($outcomes, static fn (string $value): bool => $value === 'stale'));
        self::assertContains(DB::table('governance_proxy_authorizations')
            ->where('tenant_id', $tenant->id)->where('id', $authorizationId)->value('status'), ['approved', 'rejected']);
    }

}
