<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionCandidateService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionAuthorityService;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionLifecycleService;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\People\Models\PersonTenantAccess;
use MaaleArna\Arna\Core\Files\Models\File;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Tests\TestCase;

final class GovernanceElectionNominationConcurrencyTest extends TestCase
{
    public function test_two_independent_mysql_workers_submit_the_same_nomination_at_once(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql' || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('This regression requires MySQL and the pcntl extension.');
        }

        // This test runs in its own CI step and needs committed setup rows visible
        // to child processes. Avoid transactional test traits and avoid rollback:
        // the repository has unrelated MySQL migration rollback constraints.
        $this->artisan('migrate:fresh', ['--force' => true]);
        Storage::fake('local');

        $tenant = Tenant::query()->create([
            'name_am' => 'የተመሳሳይ ጊዜ ምርጫ ሙከራ',
            'name_en' => 'Concurrent Election Test',
            'slug' => 'election-concurrent-' . uniqid(),
            'domain' => 'election-concurrent-' . uniqid() . '.example.test',
            'is_active' => true,
        ]);
        app(TenantContextService::class)->setTenantById((int) $tenant->id);

        $manager = $this->makeUser($tenant, 'manager');
        $this->grant($manager, 'governance.election.manage');
        $this->grant($manager, 'governance.election.authorize');
        $this->grant($manager, 'governance.election.authority.review');
        $this->grant($manager, 'governance.election.authority.verify');
        $this->grant($manager, 'file.view');
        $this->grant($manager, 'file.download');
        Auth::login($manager);

        $election = app(GovernanceElectionLifecycleService::class)->create((int) $tenant->id, $manager, [
            'code' => 'CONCURRENT-' . $tenant->id,
            'election_scope' => 'board',
            'election_type' => 'board',
            'title_en' => 'Concurrent Nomination Election',
        ]);
        $authorityBytes = "%PDF-1.4\nConcurrent election authority evidence\n";
        $authorityFile = $this->makePublishedAuthorityFile($tenant, $manager, $authorityBytes);
        $ruleBytes = "%PDF-1.4\nConcurrent election nomination rules\n";
        $digest = hash('sha256', $ruleBytes);
        $ruleFile = $this->makePublishedAuthorityFile($tenant, $manager, $ruleBytes);
        $authorityEvidenceId = $this->verifyAuthorityEvidence(
            $tenant, $manager, (int) $election->id, $authorityFile, 'GA-RESOLUTION-CONCURRENT'
        );
        app(GovernanceElectionLifecycleService::class)->transition(
            (int) $tenant->id,
            (int) $election->id,
            $manager,
            'authorize',
            1,
            'Authority and nomination rules verified',
            [$this->makeEvidenceReference($tenant, $manager)],
            [
                'authority_reference' => 'GA-RESOLUTION-CONCURRENT',
                'authority_document_id' => (int) $authorityFile->id,
                'authority_evidence_id' => $authorityEvidenceId,
                'authority_evidence_digest' => hash('sha256', $authorityBytes),
                'authority_version' => '1.0',
                'rule_set_version' => 'NOM-CONCURRENT-1.0',
                'rule_set_digest' => hash('sha256', $ruleBytes),
                'rule_set_document_id' => (int) $ruleFile->id,
            ],
        );

        $nominator = $this->makeUser($tenant, 'nominator');
        $nominatorPerson = $this->makePerson($nominator, $tenant);
        DB::table('shareholders')->insert([
            'tenant_id' => $tenant->id,
            'shareholder_type' => 'individual',
            'user_id' => $nominator->id,
            'representative_user_id' => null,
            'person_id' => $nominatorPerson->id,
            'is_active' => true,
            'deleted_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $candidate = $this->makePerson($this->makeUser($tenant, 'candidate'), $tenant);

        $service = app(GovernanceElectionCandidateService::class);
        $service->configureNominationWindow(
            (int) $tenant->id,
            (int) $election->id,
            $manager,
            now()->subMinute()->toIso8601String(),
            now()->addDay()->toIso8601String(),
            'NOM-CONCURRENT-1.0',
            $digest,
            'GA-RESOLUTION-CONCURRENT',
        );
        $service->openNominationWindow((int) $tenant->id, (int) $election->id, $manager, 1);

        $gate = tempnam(sys_get_temp_dir(), 'arna-nom-gate-');
        $results = [
            tempnam(sys_get_temp_dir(), 'arna-nom-result-'),
            tempnam(sys_get_temp_dir(), 'arna-nom-result-'),
        ];
        $readyPaths = [
            tempnam(sys_get_temp_dir(), 'arna-nom-ready-'),
            tempnam(sys_get_temp_dir(), 'arna-nom-ready-'),
        ];
        if ($gate === false || in_array(false, $results, true) || in_array(false, $readyPaths, true)) {
            $this->fail('Unable to allocate IPC files for the concurrent nomination regression.');
        }
        unlink($gate);
        foreach ($readyPaths as $readyPath) {
            unlink($readyPath);
        }

        // Commit fixture setup and discard the inherited PDO handle before forking.
        DB::disconnect();
        $children = [];
        foreach ($results as $workerIndex => $resultPath) {
            $readyPath = $readyPaths[$workerIndex];
            $pid = pcntl_fork();
            if ($pid === -1) {
                file_put_contents($gate, 'abort');
                $this->fail('Unable to start an independent nomination worker.');
            }
            if ($pid === 0) {
                try {
                    DB::purge();
                    DB::reconnect();
                    app(TenantContextService::class)->setTenantById((int) $tenant->id);
                    $actor = User::query()->findOrFail((int) $nominator->id);
                    Auth::login($actor);
                    file_put_contents($readyPath, 'ready');

                    // A child may cache a negative stat result before the parent
                    // publishes the gate. Clear PHP's stat cache on every poll so
                    // both independent processes observe the same release signal.
                    $deadline = microtime(true) + 60;
                    $startSignal = null;
                    while (microtime(true) < $deadline) {
                        clearstatcache(true, $gate);
                        if (is_file($gate)) {
                            $startSignal = file_get_contents($gate);
                            break;
                        }
                        usleep(1000);
                    }
                    if ($startSignal !== 'go') {
                        throw new \RuntimeException('Concurrent worker did not receive the shared start signal.');
                    }

                    $receipt = app(GovernanceElectionCandidateService::class)->submitNomination(
                        (int) $tenant->id,
                        (int) $election->id,
                        $actor,
                        (int) $candidate->id,
                        'parallel-nomination-worker-' . $workerIndex,
                        'Same nomination payload submitted by independent workers.',
                    );
                    file_put_contents($resultPath, json_encode([
                        'outcome' => 'accepted',
                        'receipt_id' => (int) $receipt->id,
                    ], JSON_THROW_ON_ERROR));
                    exit(0);
                } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
                    file_put_contents($resultPath, json_encode([
                        'outcome' => 'conflict',
                        'error' => $exception->getMessage(),
                    ], JSON_THROW_ON_ERROR));
                    exit(0);
                } catch (\Throwable $exception) {
                    file_put_contents($resultPath, json_encode([
                        'ok' => false,
                        'error' => get_class($exception) . ': ' . $exception->getMessage(),
                    ], JSON_THROW_ON_ERROR));
                    exit(1);
                }
            }
            $children[] = $pid;
        }

        // Do not release the race until both independent workers have connected,
        // authenticated, and confirmed they are waiting at the barrier.
        $readyDeadline = microtime(true) + 60;
        $bothReady = false;
        while (!$bothReady && microtime(true) < $readyDeadline) {
            clearstatcache(true, $readyPaths[0]);
            clearstatcache(true, $readyPaths[1]);
            $bothReady = is_file($readyPaths[0]) && is_file($readyPaths[1]);
            if (!$bothReady) {
                usleep(1000);
            }
        }
        file_put_contents($gate, $bothReady ? 'go' : 'abort');
        $workerStatuses = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $workerStatuses[] = [
                'exited' => pcntl_wifexited($status),
                'exit_code' => pcntl_wifexited($status) ? pcntl_wexitstatus($status) : null,
            ];
        }

        DB::reconnect();
        $workerResults = array_map(
            static fn (string $path): array => json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR),
            $results,
        );
        foreach ([$gate, ...$results, ...$readyPaths] as $path) {
            if (file_exists($path)) {
                unlink($path);
            }
        }

        $workerDiagnostics = json_encode([
            'both_workers_ready' => $bothReady,
            'worker_statuses' => $workerStatuses,
            'worker_results' => $workerResults,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertTrue($bothReady, 'Both independent workers must be waiting before the race is released. '.$workerDiagnostics);
        $this->assertSame(
            [['exited' => true, 'exit_code' => 0], ['exited' => true, 'exit_code' => 0]],
            $workerStatuses,
            'Both nomination workers must complete successfully; child exception payloads: '.$workerDiagnostics,
        );
        $outcomes = array_column($workerResults, 'outcome');
        sort($outcomes);
        $this->assertSame(['accepted', 'conflict'], $outcomes, 'Distinct idempotency keys must still collide on the shareholder/candidate uniqueness rule.');
        $this->assertSame(1, DB::table('governance_election_nomination_submissions')
            ->where('tenant_id', $tenant->id)
            ->where('election_id', $election->id)
            ->where('nominated_by_shareholder_id', function ($query) use ($tenant, $nominator): void {
                $query->select('id')->from('shareholders')->where('tenant_id', $tenant->id)->where('user_id', $nominator->id);
            })
            ->count());
        $this->assertSame(1, DB::table('governance_election_candidates')
            ->where('tenant_id', $tenant->id)
            ->where('election_id', $election->id)
            ->where('person_id', $candidate->id)
            ->count());
    }


    private function verifyAuthorityEvidence(Tenant $tenant, User $reviewer, int $electionId, File $document, string $authorityReference): int
    {
        $recorder = $this->makeUser($tenant, 'authority-recorder');
        foreach (['governance.election.manage', 'file.view', 'file.download'] as $slug) {
            $this->grant($recorder, $slug);
        }
        $service = app(GovernanceElectionAuthorityService::class);
        $evidence = $service->recordAuthorityEvidence(
            (int) $tenant->id, $electionId, 'general_assembly_resolution',
            $authorityReference, null, (int) $document->id, $recorder
        );
        $service->reviewAuthorityEvidence(
            (int) $tenant->id, $electionId, (int) $evidence->id,
            'reviewed', 'The governing instrument and published source bytes were reviewed.', $reviewer
        );
        $service->verifyAuthority(
            (int) $tenant->id, $electionId, (int) $evidence->id,
            'The verified source is authoritative for this concurrency test.', $reviewer
        );
        return (int) $evidence->id;
    }

    private function makeEvidenceReference(Tenant $tenant, User $actor, string $disk = 'local'): string
    {
        $bytes = "%PDF-1.4\nConcurrent transition evidence\n";
        $file = $this->makePublishedAuthorityFile($tenant, $actor, $bytes, $disk);
        return 'file:' . $file->id . ':' . hash('sha256', $bytes);
    }

    private function makePublishedAuthorityFile(Tenant $tenant, User $actor, string $bytes, string $disk = 'local'): File
    {
        $path = 'tenant_' . $tenant->id . '/authority-' . uniqid() . '.pdf';
        Storage::disk($disk)->put($path, $bytes);
        return File::query()->create([
            'user_id' => $actor->id,
            'tenant_id' => $tenant->id,
            'original_name' => 'authority.pdf',
            'name' => basename($path),
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size' => strlen($bytes),
            'path' => $path,
            'disk' => $disk,
            'version' => 1,
            'status' => 'published',
            'is_public' => false,
        ]);
    }

    private function makeUser(Tenant $tenant, string $suffix): User
    {
        $user = User::query()->create([
            'first_name_en' => 'Election',
            'father_name_en' => 'Concurrency',
            'email' => $suffix . '-' . uniqid() . '@example.test',
            'password' => bcrypt('not-used-in-test'),
            'locale' => 'am',
            'is_active' => true,
            'default_tenant_id' => $tenant->id,
        ]);
        $user->tenants()->attach($tenant->id, ['joined_at' => now()]);
        return $user;
    }

    private function makePerson(User $user, Tenant $tenant): Person
    {
        $person = new Person(['first_name_en' => 'Election', 'father_name_en' => 'Concurrency']);
        $person->user_id = $user->id;
        $person->status = 'active';
        $person->save();
        PersonTenantAccess::query()->create([
            'person_id' => $person->id,
            'tenant_id' => $tenant->id,
            'created_by' => $user->id,
            'status' => 'active',
        ]);
        return $person;
    }

    private function grant(User $user, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            [
                'name_am' => $slug,
                'name_en' => $slug,
                'description_am' => $slug,
                'description_en' => $slug,
                'category' => 'governance',
                'scope' => 'tenant',
                'tenant_id' => null,
                'application_id' => null,
                'is_active' => true,
                'is_system' => true,
            ],
        );
        DB::table('scoped_permission_assignments')->insertOrIgnore([
            'tenant_id' => (int) $user->default_tenant_id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'permission_id' => $permission->id,
            'scope_type' => 'tenant',
            'status' => 'active',
            'assigned_at' => now(),
            'assigned_by' => $user->id,
            'reason' => 'Election nomination concurrency scoped permission fixture',
            'valid_from' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
