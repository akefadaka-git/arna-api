<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Identity\ProductionIdentityImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ProductionIdentityImporterTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_inserts_an_individual_person_and_shareholder_without_provisioning_an_account_and_is_idempotent(): void
    {
        [$tenant, $actor, $existingUser] = $this->identityImportActors();
        $usersBefore = User::query()->count();
        $membershipsBefore = DB::table('tenant_memberships')->count();
        $rolesBefore = DB::table('user_has_roles')->count();

        $record = $this->individualRecord($tenant, $existingUser, 'REG-IND-001', 'SH-9001');
        $importer = app(ProductionIdentityImporter::class);

        $first = $importer->import([$record], $actor);

        $this->assertTrue($first['valid']);
        $this->assertTrue($first['complete']);
        $this->assertSame(1, $first['counts']['inserted']);
        $this->assertSame(0, $first['counts']['rejected']);

        $person = Person::query()->where('first_name_en', 'Hana Import')->firstOrFail();
        $shareholder = Shareholder::query()->where('shareholder_number', 'SH-9001')->firstOrFail();

        $this->assertSame((int) $existingUser->getKey(), (int) $person->user_id);
        $this->assertSame((int) $person->getKey(), (int) $shareholder->person_id);
        $this->assertSame((int) $existingUser->getKey(), (int) $shareholder->user_id);
        $this->assertDatabaseHas('shareholder_number_reservations', [
            'tenant_id' => $tenant->getKey(),
            'number_sequence' => 9001,
            'shareholder_number' => 'SH-9001',
            'shareholder_id' => $shareholder->getKey(),
        ]);
        $this->assertDatabaseHas('shareholder_number_sequences', [
            'tenant_id' => $tenant->getKey(),
            'next_number' => 9002,
        ]);
        $this->assertDatabaseHas('production_identity_import_records', [
            'tenant_id' => $tenant->getKey(),
            'source_record_key' => 'REG-IND-001',
            'person_id' => $person->getKey(),
            'shareholder_id' => $shareholder->getKey(),
            'disposition' => 'insert',
        ]);

        $second = $importer->import([$record], $actor);
        $this->assertTrue($second['complete']);
        $this->assertSame(1, $second['counts']['already_applied']);
        $this->assertSame(1, Person::query()->count());
        $this->assertSame(1, Shareholder::query()->count());
        $this->assertSame($usersBefore, User::query()->count());
        $this->assertSame($membershipsBefore, DB::table('tenant_memberships')->count());
        $this->assertSame($rolesBefore, DB::table('user_has_roles')->count());
    }

    #[Test]
    public function it_fails_closed_when_existing_shareholder_numbers_are_not_reconciled(): void
    {
        [$tenant, $actor, $existingUser] = $this->identityImportActors();
        $legacyShareholderId = DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->getKey(),
            'shareholder_number' => null,
            'shareholder_type' => 'individual',
            'first_name_en' => 'Legacy Unnumbered',
            'user_id' => null,
            'representative_user_id' => null,
            'person_id' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $record = $this->individualRecord($tenant, $existingUser, 'REG-LEGACY-001', 'SH-9399');
        $result = app(ProductionIdentityImporter::class)->import([$record], $actor);

        $this->assertFalse($result['complete']);
        $this->assertSame(1, $result['counts']['rejected']);
        $this->assertDatabaseCount('people', 0);
        $this->assertDatabaseCount('shareholders', 1);
        $this->assertDatabaseHas('shareholders', [
            'id' => $legacyShareholderId,
            'shareholder_number' => null,
            'first_name_en' => 'Legacy Unnumbered',
        ]);
        $this->assertDatabaseCount('production_identity_import_records', 0);
    }

    #[Test]
    public function it_never_moves_the_permanent_shareholder_sequence_behind_existing_reservations(): void
    {
        [$tenant, $actor, $existingUser] = $this->identityImportActors();
        DB::table('shareholder_number_sequences')->insert([
            'tenant_id' => $tenant->getKey(),
            'next_number' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('shareholder_number_reservations')->insert([
            'tenant_id' => $tenant->getKey(),
            'number_sequence' => 9500,
            'shareholder_number' => 'SH-9500',
            'shareholder_id' => null,
            'reserved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $record = $this->individualRecord($tenant, $existingUser, 'REG-SEQ-001', 'SH-9400');
        $result = app(ProductionIdentityImporter::class)->import([$record], $actor);

        $this->assertTrue($result['complete']);
        $this->assertDatabaseHas('shareholder_number_sequences', [
            'tenant_id' => $tenant->getKey(),
            'next_number' => 9501,
        ]);
        $this->assertDatabaseHas('shareholder_number_reservations', [
            'tenant_id' => $tenant->getKey(),
            'number_sequence' => 9500,
            'shareholder_number' => 'SH-9500',
            'shareholder_id' => null,
        ]);
    }

    #[Test]
    public function it_rejects_changed_source_content_without_updating_the_previously_imported_record(): void
    {
        [$tenant, $actor, $existingUser] = $this->identityImportActors();
        $record = $this->individualRecord($tenant, $existingUser, 'REG-IND-002', 'SH-9002');
        $importer = app(ProductionIdentityImporter::class);
        $this->assertTrue($importer->import([$record], $actor)['complete']);

        $changed = $record;
        $changed['first_name_en'] = 'Different Name';
        $result = $importer->import([$changed], $actor);

        $this->assertFalse($result['complete']);
        $this->assertSame(1, $result['counts']['rejected']);
        $this->assertSame('Hana Import', Person::query()->value('first_name_en'));
        $this->assertDatabaseCount('shareholders', 1);
        $this->assertDatabaseCount('production_identity_import_records', 1);
    }

    #[Test]
    public function it_inserts_a_legal_entity_with_an_existing_representative_and_never_creates_a_person(): void
    {
        [$tenant, $actor, $representative] = $this->identityImportActors();
        $usersBefore = User::query()->count();

        $record = [
            'source_reference' => 'statutory-register/revision-2026-01',
            'source_record_key' => 'REG-ENTITY-001',
            'record_type' => 'company',
            'tenant_id' => (int) $tenant->getKey(),
            'shareholder_number' => 'SH-9010',
            'entity_name_am' => 'የሙከራ ማኅበር',
            'entity_name_en' => 'Example Legal Entity',
            'representative_user_id' => (int) $representative->getKey(),
            'disposition' => 'insert',
            'reason' => 'Imported from authoritative register',
            'evidence_reference' => 'board-resolution/2026-01',
        ];

        $result = app(ProductionIdentityImporter::class)->import([$record], $actor);

        $this->assertTrue($result['complete']);
        $this->assertSame(1, $result['counts']['inserted']);
        $this->assertDatabaseHas('shareholders', [
            'tenant_id' => $tenant->getKey(),
            'shareholder_number' => 'SH-9010',
            'shareholder_type' => 'company',
            'user_id' => null,
            'representative_user_id' => $representative->getKey(),
            'person_id' => null,
        ]);
        $this->assertDatabaseCount('people', 0);
        $this->assertSame($usersBefore, User::query()->count());
    }

    #[Test]
    public function it_links_only_an_existing_individual_shareholder_and_person_with_the_same_account(): void
    {
        [$tenant, $actor, $existingUser] = $this->identityImportActors();
        $person = Person::query()->create([
            'first_name_en' => 'Existing Person',
        ]);
        // user_id is intentionally guarded on Person; set the canonical
        // account association explicitly for this reconciliation fixture.
        $person->user_id = $existingUser->getKey();
        $person->save();
        DB::table('person_tenant_accesses')->insert([
            'person_id' => $person->getKey(),
            'tenant_id' => $tenant->getKey(),
            'created_by' => $actor->getKey(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $shareholderId = DB::table('shareholders')->insertGetId([
            'tenant_id' => $tenant->getKey(),
            'shareholder_number' => 'SH-9011',
            'shareholder_type' => 'individual',
            'first_name_en' => 'Existing Shareholder',
            'user_id' => $existingUser->getKey(),
            'representative_user_id' => null,
            'person_id' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $record = [
            'source_reference' => 'identity-reconciliation/revision-1',
            'source_record_key' => 'LINK-001',
            'record_type' => 'individual',
            'tenant_id' => (int) $tenant->getKey(),
            'shareholder_number' => 'SH-9011',
            'first_name_en' => 'Existing Person',
            'existing_person_id' => (int) $person->getKey(),
            'existing_shareholder_id' => (int) $shareholderId,
            'disposition' => 'link',
            'reason' => 'Reconciled using authoritative identity evidence',
            'evidence_reference' => 'identity-document/record-1',
        ];

        $result = app(ProductionIdentityImporter::class)->import([$record], $actor);

        $this->assertTrue($result['complete']);
        $this->assertSame(1, $result['counts']['linked']);
        $this->assertDatabaseHas('shareholders', [
            'id' => $shareholderId,
            'person_id' => $person->getKey(),
        ]);
        $this->assertDatabaseHas('production_identity_import_records', [
            'source_record_key' => 'LINK-001',
            'person_id' => $person->getKey(),
            'shareholder_id' => $shareholderId,
            'disposition' => 'link',
        ]);
    }

    #[Test]
    public function mandatory_audit_failure_rolls_back_person_shareholder_and_import_record(): void
    {
        [$tenant, $actor, $existingUser] = $this->identityImportActors();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The audit-failure trigger test runs on disposable SQLite; MySQL importer behavior is covered separately.');
        }
        DB::unprepared("CREATE TRIGGER fail_security_event_insert BEFORE INSERT ON security_events BEGIN SELECT RAISE(ABORT, 'forced audit failure'); END");

        $record = $this->individualRecord($tenant, $existingUser, 'REG-ROLLBACK-001', 'SH-9020');
        try {
            $result = app(ProductionIdentityImporter::class)->import([$record], $actor);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS fail_security_event_insert');
        }

        $this->assertFalse($result['complete']);
        $this->assertSame(1, $result['counts']['rejected']);
        $this->assertDatabaseCount('people', 0);
        $this->assertDatabaseCount('shareholders', 0);
        $this->assertDatabaseCount('production_identity_import_records', 0);
        $this->assertDatabaseCount('shareholder_number_reservations', 0);
    }

    #[Test]
    public function it_rejects_an_existing_account_without_target_tenant_membership(): void
    {
        [$tenant, $actor] = $this->identityImportActors();
        $foreignUser = User::factory()->create(['is_active' => true]);
        $usersBefore = User::query()->count();

        $record = $this->individualRecord($tenant, $foreignUser, 'REG-CROSS-TENANT-001', 'SH-9030');
        $result = app(ProductionIdentityImporter::class)->import([$record], $actor);

        $this->assertFalse($result['complete']);
        $this->assertSame(1, $result['counts']['rejected']);
        $this->assertDatabaseCount('people', 0);
        $this->assertDatabaseCount('shareholders', 0);
        $this->assertDatabaseCount('production_identity_import_records', 0);
        $this->assertSame($usersBefore, User::query()->count());
    }

    #[Test]
    public function it_requires_shareholder_create_permission_before_inserting_register_rows(): void
    {
        [$tenant, $actor, $existingUser] = $this->identityImportActors();
        $role = Role::query()->where('slug', 'production-identity-manager-'.$tenant->getKey())->firstOrFail();
        $permissionId = Permission::query()->where('slug', 'shareholder.create')->value('id');
        DB::table('role_has_permissions')
            ->where('role_id', $role->getKey())
            ->where('permission_id', $permissionId)
            ->delete();

        $record = $this->individualRecord($tenant, $existingUser, 'REG-DENIED-001', 'SH-9032');
        $result = app(ProductionIdentityImporter::class)->import([$record], $actor);

        $this->assertFalse($result['complete']);
        $this->assertSame(1, $result['counts']['rejected']);
        $this->assertDatabaseCount('people', 0);
        $this->assertDatabaseCount('shareholders', 0);
        $this->assertDatabaseCount('production_identity_import_records', 0);
    }

    #[Test]
    public function skip_disposition_records_provenance_without_creating_identity_or_shareholder_rows(): void
    {
        [$tenant, $actor] = $this->identityImportActors();
        $record = [
            'source_reference' => 'statutory-register/revision-2026-01',
            'source_record_key' => 'REG-SKIP-001',
            'record_type' => 'individual',
            'tenant_id' => (int) $tenant->getKey(),
            'shareholder_number' => 'SH-9031',
            'first_name_en' => 'Deferred Record',
            'disposition' => 'skip',
            'reason' => 'Source evidence is incomplete; defer pending reconciliation',
            'evidence_reference' => 'register-review/item-31',
        ];

        $result = app(ProductionIdentityImporter::class)->import([$record], $actor);

        $this->assertTrue($result['complete']);
        $this->assertSame(1, $result['counts']['skipped']);
        $this->assertDatabaseHas('production_identity_import_records', [
            'tenant_id' => $tenant->getKey(),
            'source_record_key' => 'REG-SKIP-001',
            'disposition' => 'skip',
            'person_id' => null,
            'shareholder_id' => null,
        ]);
        $this->assertDatabaseCount('people', 0);
        $this->assertDatabaseCount('shareholders', 0);
        $this->assertDatabaseCount('shareholder_number_reservations', 0);
    }

    private function identityImportActors(): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true, 'default_tenant_id' => $tenant->getKey()]);
        $existingUser = User::factory()->create(['is_active' => true, 'default_tenant_id' => $tenant->getKey()]);

        foreach ([$actor, $existingUser] as $user) {
            $user->tenants()->attach($tenant->getKey(), [
                'joined_at' => now(),
                'status' => 'active',
            ]);
        }

        $managePermission = Permission::query()->create([
            'name_en' => 'Manage People Profiles',
            'slug' => 'people.manage',
            'category' => 'user',
            'scope' => 'tenant',
            'tenant_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Production Identity Import Manager',
            'slug' => 'production-identity-manager-'.$tenant->getKey(),
            'scope' => 'tenant',
            'tenant_id' => $tenant->getKey(),
            'is_active' => true,
        ]);
        $role->permissions()->attach($managePermission->getKey(), ['assigned_at' => now()]);
        $createShareholderPermission = Permission::query()->create([
            'name_en' => 'Create Shareholder',
            'slug' => 'shareholder.create',
            'category' => 'shareholder',
            'scope' => 'tenant',
            'tenant_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);
        $role->permissions()->attach($createShareholderPermission->getKey(), ['assigned_at' => now()]);
        $actor->roles()->attach($role->getKey(), ['assigned_at' => now()]);

        $accountLinkPermission = Permission::query()->create([
            'name_en' => 'Manage Global Person Account Links',
            'slug' => 'people.account-link.manage',
            'category' => 'user',
            'scope' => 'global',
            'tenant_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);
        $actor->permissions()->attach($accountLinkPermission->getKey(), ['assigned_at' => now()]);

        return [$tenant, $actor, $existingUser];
    }

    private function individualRecord(Tenant $tenant, User $existingUser, string $sourceKey, string $number): array
    {
        return [
            'source_reference' => 'statutory-register/revision-2026-01',
            'source_record_key' => $sourceKey,
            'record_type' => 'individual',
            'tenant_id' => (int) $tenant->getKey(),
            'shareholder_number' => $number,
            'first_name_am' => 'ሀና',
            'first_name_en' => 'Hana Import',
            'existing_user_id' => (int) $existingUser->getKey(),
            'disposition' => 'insert',
            'reason' => 'Imported from authoritative shareholder register',
            'evidence_reference' => 'board-resolution/2026-01',
        ];
    }
}
