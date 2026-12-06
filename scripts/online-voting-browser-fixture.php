<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\Permission;

/**
 * Creates disposable, synthetic records for the cross-repository browser E2E.
 * This is a fixture bootstrap, not an authentication or authorization bypass:
 * browser requests still pass through Sanctum, tenant membership and RBAC.
 */
if (getenv('APP_ENV') !== 'testing' || getenv('ARNA_ONLINE_VOTING_TEST_ENABLED') !== 'true') {
    fwrite(STDERR, "Browser fixture is restricted to APP_ENV=testing with the test gate enabled.\n");
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$tenantSuffix = bin2hex(random_bytes(5));
$tenant = Tenant::query()->create([
    'name_am' => 'የአሳሽ ሙከራ',
    'name_en' => 'Browser E2E Tenant',
    'slug' => 'browser-e2e-' . $tenantSuffix,
    'domain' => 'browser-e2e-' . $tenantSuffix . '.example.test',
    'is_active' => true,
]);

$user = User::query()->create([
    'first_name_en' => 'Synthetic',
    'father_name_en' => 'Browser',
    'grandfather_name_en' => 'Actor',
    'email' => 'browser-' . $tenantSuffix . '@example.test',
    'password' => Hash::make(bin2hex(random_bytes(24))),
    'locale' => 'en',
    'is_active' => true,
    'default_tenant_id' => $tenant->id,
]);

DB::table('tenant_memberships')->insert([
    'tenant_id' => $tenant->id,
    'user_id' => $user->id,
    'joined_at' => now(),
    'status' => 'active',
    'created_at' => now(),
    'updated_at' => now(),
]);

$role = Role::query()->create([
    'name_en' => 'Synthetic Election Browser Tester',
    'slug' => 'synthetic-election-browser-' . $tenantSuffix,
    'scope' => 'tenant',
    'tenant_id' => $tenant->id,
    'is_active' => true,
]);

$permissionSlugs = [
    'governance.election.view',
    'governance.election.online_voting.issue',
    'governance.election.online_voting.cast',
    'governance.election.online_voting.receipt.verify',
];
foreach ($permissionSlugs as $slug) {
    $permission = Permission::query()->firstOrCreate(
        ['slug' => $slug],
        [
            'name_en' => 'Synthetic E2E ' . $slug,
            'category' => 'governance',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
            'is_system' => false,
        ]
    );
    $role->permissions()->syncWithoutDetaching([
        $permission->id => ['assigned_at' => now()],
    ]);
}
$user->roles()->syncWithoutDetaching([
    $role->id => ['assigned_at' => now(), 'assigned_by' => $user->id],
]);

$shareholderId = (int) DB::table('shareholders')->insertGetId([
    'tenant_id' => $tenant->id,
    'shareholder_number' => 'SYN-' . $tenantSuffix,
    'shareholder_type' => 'individual',
    'first_name_en' => 'Synthetic',
    'father_name_en' => 'Browser',
    'grandfather_name_en' => 'Holder',
    'is_active' => true,
    'created_at' => now(),
    'updated_at' => now(),
]);

$electionId = (int) DB::table('governance_elections')->insertGetId([
    'tenant_id' => $tenant->id,
    'code' => 'SYN-' . $tenantSuffix,
    'title_en' => 'Synthetic Online Election',
    'election_scope' => 'board',
    'election_type' => 'board',
    'governance_model' => 'share_company',
    'electorate_basis' => 'shareholders_on_record_date',
    'vote_weight_basis' => 'eligible_shares',
    'ballot_secrecy' => 'secret',
    'status' => 'authorized',
    'rule_set_version' => 'synthetic-v1',
    'rule_set_digest' => str_repeat('a', 64),
    'timezone' => 'Africa/Addis_Ababa',
    'scheduled_start_at' => now()->subMinute(),
    'version' => 1,
    'created_at' => now(),
    'updated_at' => now(),
]);

DB::table('governance_election_entitlement_claims')->insert([
    'tenant_id' => $tenant->id,
    'election_id' => $electionId,
    'shareholder_id' => $shareholderId,
    'channel' => 'personal',
    'status' => 'reserved',
    'reserved_by' => $user->id,
    'reserved_at' => now(),
    'created_at' => now(),
    'updated_at' => now(),
]);

$token = $user->createToken('synthetic-online-voting-browser-e2e', ['*'], now()->addMinutes(30))->plainTextToken;

// The workflow captures stdout without echoing it. The token is synthetic,
// short-lived, masked by Actions, and never written to the repository.
echo json_encode([
    'api_token' => $token,
    'tenant_id' => (int) $tenant->id,
    'election_id' => $electionId,
    'shareholder_id' => $shareholderId,
], JSON_THROW_ON_ERROR);
