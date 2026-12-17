<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceOnlineVotingTestService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tests\TestCase;

final class GovernanceOnlineVotingTest extends TestCase
{
    use RefreshDatabase;

    private int $tenantId;
    private int $electionId;
    private int $shareholderId;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('ARNA_ONLINE_VOTING_TEST_ENABLED=true');
        $tenant = Tenant::query()->create([
            'name_am' => 'የድምፅ ሙከራ', 'name_en' => 'Synthetic election',
            'slug' => 'online-vote-' . bin2hex(random_bytes(5)),
            'domain' => 'online-vote-' . bin2hex(random_bytes(5)) . '.example.test',
            'is_active' => true,
        ]);
        $this->tenantId = (int) $tenant->id;
        $actor = DB::table('users')->insertGetId([
            'first_name_en' => 'Synthetic', 'father_name_en' => 'Actor',
            'email' => bin2hex(random_bytes(5)) . '@example.test',
            'password' => bcrypt('not-used'), 'locale' => 'am', 'is_active' => true,
            'default_tenant_id' => $this->tenantId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->shareholderId = (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $this->tenantId, 'shareholder_number' => 'SYN-' . bin2hex(random_bytes(4)),
            'shareholder_type' => 'individual', 'first_name_en' => 'Synthetic',
            'father_name_en' => 'Holder', 'grandfather_name_en' => 'Test',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->electionId = (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $this->tenantId, 'code' => 'SYN-' . bin2hex(random_bytes(4)),
            'election_scope' => 'board', 'election_type' => 'board',
            'governance_model' => 'share_company', 'electorate_basis' => 'shareholders_on_record_date',
            'vote_weight_basis' => 'eligible_shares', 'ballot_secrecy' => 'secret',
            'status' => 'authorized', 'rule_set_version' => 'synthetic-v1',
            'rule_set_digest' => str_repeat('a', 64), 'timezone' => 'Africa/Addis_Ababa',
            'scheduled_start_at' => now('UTC')->subMinute()->format('Y-m-d H:i:s'), 'version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('governance_election_entitlement_claims')->insert([
            'tenant_id' => $this->tenantId, 'election_id' => $this->electionId,
            'shareholder_id' => $this->shareholderId, 'channel' => 'personal',
            'status' => 'reserved', 'reserved_by' => $actor, 'reserved_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_synthetic_credential_cast_receipt_and_single_use_lifecycle(): void
    {
        $service = app(GovernanceOnlineVotingTestService::class);
        $issued = $service->issueCredential($this->tenantId, $this->electionId, $this->shareholderId);
        self::assertNotSame(hash('sha256', $issued['credential']), $issued['credential']);
        $cast = $service->cast($this->tenantId, $this->electionId, $issued['credential'], str_repeat('i', 24), [11, 14]);
        self::assertTrue($service->verifyReceipt($this->tenantId, $this->electionId, $cast['receipt'])['valid']);
        $credential = DB::table('governance_online_vote_credentials')->first();
        $issuedEvent = DB::table('governance_online_vote_events')->where('event_type', 'credential.issued')->first();
        self::assertNotSame($credential->credential_hash, $issuedEvent->evidence_digest);
        self::assertNotNull($credential->expires_at);
        $ballot = DB::table('governance_online_ballots')->first();
        self::assertSame('consumed', $credential->status);
        self::assertSame('consumed', DB::table('governance_election_entitlement_claims')->value('status'));
        self::assertNotSame(json_encode([11, 14]), $ballot->encrypted_selections);
        self::assertFalse(property_exists($ballot, 'shareholder_id'));
        self::assertSame(1, DB::table('governance_online_vote_events')->where('event_type', 'ballot.cast')->count());
        $this->expectException(ConflictHttpException::class);
        $service->cast($this->tenantId, $this->electionId, $issued['credential'], str_repeat('j', 24), [11]);
    }

    public function test_credential_cannot_be_reissued_for_same_electorate_member(): void
    {
        $service = app(GovernanceOnlineVotingTestService::class);
        $service->issueCredential($this->tenantId, $this->electionId, $this->shareholderId);
        $this->expectException(ConflictHttpException::class);
        $service->issueCredential($this->tenantId, $this->electionId, $this->shareholderId);
    }


    public function test_election_and_credential_are_tenant_scoped(): void
    {
        $service = app(GovernanceOnlineVotingTestService::class);
        $issued = $service->issueCredential($this->tenantId, $this->electionId, $this->shareholderId);
        $otherTenant = Tenant::query()->create([
            'name_am' => 'ሌላ ሙከራ', 'name_en' => 'Other synthetic tenant',
            'slug' => 'other-online-' . bin2hex(random_bytes(5)),
            'domain' => 'other-online-' . bin2hex(random_bytes(5)) . '.example.test',
            'is_active' => true,
        ]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $service->cast((int) $otherTenant->id, $this->electionId, $issued['credential'], str_repeat('k', 24), [11]);
    }


    public function test_expired_test_credential_cannot_be_cast(): void
    {
        $service = app(GovernanceOnlineVotingTestService::class);
        $issued = $service->issueCredential($this->tenantId, $this->electionId, $this->shareholderId);
        DB::table('governance_online_vote_credentials')->where('credential_hash', hash('sha256', $issued['credential']))
            ->update(['expires_at' => now()->subSecond()]);
        $this->expectException(ConflictHttpException::class);
        $service->cast($this->tenantId, $this->electionId, $issued['credential'], str_repeat('x', 24), [11]);
    }

    public function test_failed_ballot_event_write_rolls_back_ballot_and_entitlement_consumption(): void
    {
        $service = app(GovernanceOnlineVotingTestService::class);
        $issued = $service->issueCredential($this->tenantId, $this->electionId, $this->shareholderId);

        // Inject a deterministic failure at the final audit-event write. The
        // cast transaction must roll back the ballot and both state changes.
        DB::connection()->beforeExecuting(function (string $query, array $bindings): void {
            if (str_contains(str_replace(['`', '"'], '', strtolower($query)), 'insert into governance_online_vote_events')) {
                throw new \RuntimeException('Synthetic audit-event write failure.');
            }
        });

        try {
            $service->cast(
                $this->tenantId,
                $this->electionId,
                $issued['credential'],
                str_repeat('r', 24),
                [11, 14]
            );
            self::fail('The injected audit-event failure should abort the cast transaction.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Synthetic audit-event write failure.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('governance_online_ballots')->count());
        self::assertSame('issued', DB::table('governance_online_vote_credentials')->value('status'));
        self::assertSame('reserved', DB::table('governance_election_entitlement_claims')->value('status'));
        self::assertSame(0, DB::table('governance_online_vote_events')->where('event_type', 'ballot.cast')->count());
    }

    public function test_online_voting_fails_closed_when_test_switch_is_off(): void
    {
        putenv('ARNA_ONLINE_VOTING_TEST_ENABLED=false');
        $this->expectException(ServiceUnavailableHttpException::class);
        app(GovernanceOnlineVotingTestService::class)->issueCredential(
            $this->tenantId, $this->electionId, $this->shareholderId
        );
    }

    public function test_credentials_are_rejected_before_the_scheduled_start(): void
    {
        DB::table('governance_elections')->where('id', $this->electionId)
            ->update(['scheduled_start_at' => now('UTC')->addMinute()->format('Y-m-d H:i:s')]);
        $this->expectException(ConflictHttpException::class);
        app(GovernanceOnlineVotingTestService::class)->issueCredential(
            $this->tenantId, $this->electionId, $this->shareholderId
        );
    }

    public function test_cast_is_rejected_after_the_scheduled_end_even_with_a_valid_credential(): void
    {
        $service = app(GovernanceOnlineVotingTestService::class);
        $issued = $service->issueCredential($this->tenantId, $this->electionId, $this->shareholderId);
        DB::table('governance_elections')->where('id', $this->electionId)
            ->update(['scheduled_end_at' => now('UTC')->subSecond()->format('Y-m-d H:i:s')]);
        $this->expectException(ConflictHttpException::class);
        $service->cast($this->tenantId, $this->electionId, $issued['credential'], str_repeat('w', 24), [11]);
    }

    public function test_cast_is_rejected_when_election_is_closed_or_cancelled(): void
    {
        $service = app(GovernanceOnlineVotingTestService::class);
        $issued = $service->issueCredential($this->tenantId, $this->electionId, $this->shareholderId);
        DB::table('governance_elections')->where('id', $this->electionId)->update(['status' => 'closed']);
        $this->expectException(ConflictHttpException::class);
        $service->cast($this->tenantId, $this->electionId, $issued['credential'], str_repeat('z', 24), [11]);
    }


    public function test_online_voting_routes_use_distinct_action_permissions(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes());
        $expectations = [
            ['/test/elections/{election}/online-voting/credentials', 'governance.election.online_voting.issue'],
            ['/test/elections/{election}/online-voting/cast', 'governance.election.online_voting.cast'],
            ['/test/elections/{election}/online-voting/receipts/verify', 'governance.election.online_voting.receipt.verify'],
        ];

        foreach ($expectations as [$uri, $permission]) {
            $route = $routes->first(fn ($candidate) => str_ends_with($candidate->uri(), $uri));
            self::assertNotNull($route, "Expected online-voting route {$uri}.");
            self::assertContains("auth.permission:{$permission}", $route->gatherMiddleware());
            self::assertNotContains('auth.permission:governance.election.ballot.inventory.view', $route->gatherMiddleware());
            self::assertNotContains('auth.permission:governance.election.ballot.inventory.manage', $route->gatherMiddleware());
        }
    }

    public function test_cast_route_uses_a_dedicated_permission_not_inventory_view(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())->first(
            fn ($candidate) => str_ends_with($candidate->uri(), '/test/elections/{election}/online-voting/cast')
        );
        self::assertNotNull($route);
        $middleware = $route->gatherMiddleware();
        self::assertContains('auth.permission:governance.election.online_voting.cast', $middleware);
        self::assertNotContains('auth.permission:governance.election.ballot.inventory.view', $middleware);
    }
}
