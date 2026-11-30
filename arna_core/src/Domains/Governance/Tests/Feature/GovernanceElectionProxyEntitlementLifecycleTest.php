<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Governance\Services\GovernanceElectionProxyEntitlementService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class GovernanceElectionProxyEntitlementLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_proxy_scope_and_entitlement_ledger_schema_and_routes_are_registered(): void
    {
        self::assertTrue(Schema::hasColumn('governance_proxy_authorizations', 'appointment_scope_type'));
        self::assertTrue(Schema::hasColumn('governance_proxy_authorizations', 'appointment_scope_id'));
        self::assertTrue(Schema::hasTable('governance_election_entitlement_claims'));
        self::assertTrue(Schema::hasTable('governance_election_entitlement_claim_events'));

        $routes = [
            'api.governance.elections.proxy-entitlements.index',
            'api.governance.elections.proxy-eligibility.show',
            'api.governance.elections.proxy-entitlements.reserve',
            'api.governance.elections.entitlement-claims.reserve',
        ];
        foreach ($routes as $name) {
            self::assertNotNull(Route::getRoutes()->getByName($name), "Missing election entitlement route {$name}");
        }
    }

    public function test_revocation_invalidates_only_unused_proxy_claims_and_preserves_event_history(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $tenant = Tenant::query()->create([
            'name_am' => 'ሙከራ',
            'name_en' => 'Proxy Entitlement Lifecycle Test',
            'slug' => 'proxy-entitlement-'.$suffix,
            'domain' => $suffix.'.proxy-entitlement.test',
            'is_active' => true,
        ]);
        $actor = $this->makeActor($tenant, 'actor-'.$suffix);
        $reservedElection = $this->makeElection($tenant, 'RES-'.$suffix);
        $consumedElection = $this->makeElection($tenant, 'CON-'.$suffix);
        $reservedShareholder = $this->makeShareholder($tenant, 'RES-SH-'.$suffix);
        $consumedShareholder = $this->makeShareholder($tenant, 'CON-SH-'.$suffix);
        $authorizationId = $this->makeAuthorization($tenant, $reservedShareholder, $actor, $reservedElection, 'RES-AUTH-'.$suffix);
        $consumedAuthorizationId = $this->makeAuthorization($tenant, $consumedShareholder, $actor, $consumedElection, 'CON-AUTH-'.$suffix);

        $reservedClaimId = $this->makeClaim($tenant, $reservedElection, $reservedShareholder, $authorizationId, $actor, 'reserved');
        $consumedClaimId = $this->makeClaim($tenant, $consumedElection, $consumedShareholder, $consumedAuthorizationId, $actor, 'consumed');

        $revoked = app(GovernanceElectionProxyEntitlementService::class)
            ->revokeUnusedProxyEntitlements((int) $tenant->id, $authorizationId, (int) $actor->id, 'Written appointment revoked by shareholder.');

        self::assertSame(1, $revoked);
        self::assertDatabaseHas('governance_election_entitlement_claims', [
            'id' => $reservedClaimId,
            'status' => 'revoked',
            'revoked_by' => $actor->id,
            'revocation_reason' => 'Written appointment revoked by shareholder.',
        ]);
        self::assertDatabaseHas('governance_election_entitlement_claims', [
            'id' => $consumedClaimId,
            'status' => 'consumed',
            'revoked_at' => null,
        ]);
        self::assertDatabaseHas('governance_election_entitlement_claim_events', [
            'claim_id' => $reservedClaimId,
            'event_type' => 'revoked',
            'from_status' => 'reserved',
            'to_status' => 'revoked',
            'reason' => 'Written appointment revoked by shareholder.',
        ]);
        self::assertSame(0, DB::table('governance_election_entitlement_claims')
            ->where('tenant_id', $tenant->id)
            ->where('proxy_authorization_id', $authorizationId)
            ->where('status', 'reserved')->count());
    }

    private function makeActor(Tenant $tenant, string $suffix): User
    {
        return User::query()->create([
            'first_name_en' => 'Proxy',
            'father_name_en' => 'Test',
            'email' => $suffix.'@example.test',
            'password' => bcrypt('not-used-in-test'),
            'locale' => 'am',
            'is_active' => true,
            'default_tenant_id' => $tenant->id,
        ]);
    }

    private function makeElection(Tenant $tenant, string $code): int
    {
        return (int) DB::table('governance_elections')->insertGetId([
            'tenant_id' => $tenant->id,
            'code' => $code,
            'election_scope' => 'board',
            'election_type' => 'board',
            'status' => 'authorized',
            'timezone' => 'Africa/Addis_Ababa',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeShareholder(Tenant $tenant, string $number): int
    {
        return (int) DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_number' => $number,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Proxy Holder',
            'father_name_en' => 'Test',
            'grandfather_name_en' => 'Lifecycle',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeAuthorization(Tenant $tenant, int $shareholderId, User $actor, int $electionId, string $reference): int
    {
        return (int) DB::table('governance_proxy_authorizations')->insertGetId([
            'tenant_id' => $tenant->id,
            'shareholder_id' => $shareholderId,
            'reference_code' => $reference,
            'authority_scope' => 'limited',
            'appointment_scope_type' => 'election',
            'appointment_scope_id' => $electionId,
            'permitted_activities' => json_encode(['vote'], JSON_THROW_ON_ERROR),
            'effective_from' => '2026-01-01',
            'status' => 'approved',
            'identity_verification_status' => 'verified',
            'document_verification_status' => 'verified',
            'submitted_by' => $actor->id,
            'created_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeClaim(Tenant $tenant, int $electionId, int $shareholderId, int $authorizationId, User $actor, string $status): int
    {
        return (int) DB::table('governance_election_entitlement_claims')->insertGetId([
            'tenant_id' => $tenant->id,
            'election_id' => $electionId,
            'shareholder_id' => $shareholderId,
            'channel' => 'proxy',
            'proxy_authorization_id' => $authorizationId,
            'status' => $status,
            'reserved_by' => $actor->id,
            'reserved_at' => now(),
            'consumed_by' => $status === 'consumed' ? $actor->id : null,
            'consumed_at' => $status === 'consumed' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
