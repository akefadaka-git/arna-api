<?php

declare(strict_types=1);

namespace Database\Seeders;

use Database\Seeders\Data\BootstrapUsers;
use Database\Seeders\Support\UserAttacher;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use RuntimeException;

/**
 * Seeds platform bootstrap administrators, attaches tenant membership and roles, and delegates account data to BootstrapUsers.
 *
 * @package Database\Seeders
 */
final class AdminUserSeeder extends Seeder
{
    /**
     * Create both admin accounts, attach each to the tenant and to
     * its catalogue role, and return the two persisted models.
     *
     * Idempotent: each admin is upserted by email, each membership
     * and role assignment is guarded by an existence check in
     * UserAttacher. Running repeatedly produces one row per admin,
     * one membership per admin, one role assignment per admin.
     *
     * @param Tenant $tenant
     *        the tenant the admins are scoped to. Written into each
     *        admin's `default_tenant_id` and used by UserAttacher to
     *        write the tenant-membership pivot.
     *
     * @param array<string, Role> $roles
     *        the persisted role models, keyed by slug, as returned by
     *        RoleSeeder::seed(). Each admin's role is looked up in
     *        this map by the slug its catalogue row names.
     *
     * @return array{super: User, admin: User}
     *         the two persisted admin models. See the class
     *         docblock §"The return shape".
     */
    public function seed(Tenant $tenant, array $roles): array
    {
        /*
         * Upsert both admins. The order matters: the super
         * administrator is created first so that it can be passed
         * as the `assignedBy` value for the platform administrator's
         * role attachment below.
         */
        $superAdminDefinition = $this->configuredDefinition(BootstrapUsers::SUPER_ADMIN, 'super_admin');
        $platformAdminDefinition = $this->configuredDefinition(BootstrapUsers::PLATFORM_ADMIN, 'platform_admin');

        if (strcasecmp($superAdminDefinition['email'], $platformAdminDefinition['email']) === 0) {
            throw new RuntimeException('ARNA bootstrap super-administrator and platform-administrator mailboxes must be different.');
        }

        $superAdmin = $this->upsert($superAdminDefinition, $tenant);
        $admin = $this->upsert($platformAdminDefinition, $tenant);

        /*
         * Attach both admins to the tenant and to their roles. The
         * UserAttacher (Unit S-15a) supplies both operations and
         * guards each with an existence check — see that class's
         * docblock for the semantics.
         *
         * A single instance is used for all four calls. This is the
         * "cached-instance" style documented in UserAttacher's own
         * docblock; the class holds no state, but a single instance
         * is clearer than four.
         */
        $attacher = new UserAttacher();

        /*
         * Super administrator:
         *   — attached to the tenant.
         *   — attached to its role with assignedBy = null. See the
         *     class docblock §"The role attribution".
         */
        $attacher->attachUserToTenant($superAdmin, $tenant);
        $attacher->attachRole(
            $superAdmin,
            $roles[BootstrapUsers::SUPER_ADMIN['role_slug']] ?? null,
            null,
        );

        /*
         * Platform administrator:
         *   — attached to the tenant.
         *   — attached to its role with assignedBy = $superAdmin.
         */
        $attacher->attachUserToTenant($admin, $tenant);
        $attacher->attachRole(
            $admin,
            $roles[BootstrapUsers::PLATFORM_ADMIN['role_slug']] ?? null,
            $superAdmin,
        );

        return ['super' => $superAdmin, 'admin' => $admin];
    }

    /**
     * The Seeder base class's canonical entry point.
     *
     * Resolves the tenant and roles map from the database and
     * delegates to seed(). Throws a RuntimeException when either
     * prerequisite is missing — see the class docblock §"Why run()
     * throws".
     *
     * Exists so that Laravel's seeder dispatcher (`php artisan
     * db:seed --class=…`) can invoke this class without silently
     * no-op'ing through the base class's empty run().
     *
     * The orchestrator uses seed() directly — it holds the Tenant
     * model and the roles map from earlier steps.
     *
     * @throws RuntimeException when the tenant is missing, or when
     *         no roles exist.
     */
    public function run(): void
    {
        /*
         * Resolve the tenant by the slug named in the super
         * administrator's catalogue row. The two admins and the
         * tenant are created by earlier seeders in the same flow;
         * TenantSeeder writes the slug this lookup uses.
         */
        $tenant = Tenant::query()
            ->where('slug', BootstrapUsers::SUPER_ADMIN['default_tenant_slug'] ?? 'main')
            ->first();

        /*
         * The `default_tenant_slug` key does not exist on the
         * BootstrapUsers rows — the row shape carries no such field.
         * The lookup falls back to 'main', which is the slug the
         * seeded tenant uses. See Data\TenantProfile for the source.
         *
         * If a future CR adds a `default_tenant_slug` field to the
         * row, the lookup uses it; otherwise the fallback applies.
         */

        if ($tenant === null) {
            throw new RuntimeException(
                'AdminUserSeeder requires the default tenant to exist '
                . 'before it can create the bootstrap admin accounts. '
                . 'Run TenantSeeder first, or invoke the seeder through '
                . 'the ArnaCoreSeeder orchestrator, which passes the '
                . 'tenant explicitly.'
            );
        }

        /*
         * Resolve the roles map by querying every role row and
         * keying the result by slug. The resulting map matches the
         * shape RoleSeeder::seed() returns.
         */
        $roles = Role::query()
            ->get()
            ->keyBy('slug')
            ->all();

        if ($roles === []) {
            throw new RuntimeException(
                'AdminUserSeeder requires the role catalogue to exist '
                . 'before it can attach roles to the bootstrap admins. '
                . 'Run RoleSeeder first, or invoke the seeder through '
                . 'the ArnaCoreSeeder orchestrator, which passes the '
                . 'roles map explicitly.'
            );
        }

        $this->seed($tenant, $roles);
    }

    /**
     * Resolve and validate the owner-configured mailbox for a bootstrap account.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private function configuredDefinition(array $definition, string $key): array
    {
        $email = trim((string) config("app.bootstrap_admin_emails.{$key}", $definition['email']));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException(
                "ARNA bootstrap {$key} email must be configured as a valid, monitored mailbox before first-install seeding."
            );
        }

        $definition['email'] = $email;

        return $definition;
    }

    /**
     * Upsert one admin user by either stable unique login identifier.
     *
     * The two-step pattern — firstOrNew + fill + direct password
     * assignment + save — matches the source method. See the class
     * docblock §"The upsert pattern" for why the seeder does not use
     * User::updateOrCreate().
     *
     * @param array<string, mixed> $definition
     *        one of the BootstrapUsers constants: SUPER_ADMIN or
     *        PLATFORM_ADMIN. Shape documented in Data\BootstrapUsers.
     *
     * @param Tenant $tenant
     *        the tenant to write into the admin's default_tenant_id
     *        column.
     *
     * @return User the persisted user model.
     */
    private function upsert(array $definition, Tenant $tenant): User
    {
        /*
         * firstOrNew() returns the existing row (keyed by email) or
         * a fresh unsaved instance. Either way, the subsequent fill
         * and save handle both the insert and the update paths with
         * the same code.
         */
        // Bootstrap identity is stable across owner-controlled mailbox rotation.
        // Match either unique identifier so a changed configured email updates
        // the existing account instead of attempting a duplicate username insert.
        $matches = User::withTrashed()
            ->where(function ($query) use ($definition): void {
                $query->where('email', $definition['email'])
                    ->orWhere('username', $definition['username']);
            })
            ->get();

        if ($matches->count() > 1) {
            throw new RuntimeException(
                "ARNA bootstrap {$definition['username']} identity conflicts: email and username resolve to different user records."
            );
        }

        /** @var User $user */
        $user = $matches->first() ?? new User();

        if ($user->trashed()) {
            throw new RuntimeException(
                "ARNA bootstrap {$definition['username']} identity is soft-deleted; reconcile it explicitly before seeding."
            );
        }

        $isNew = ! $user->exists;

        /*
         * The fill array carries the nine columns that are fillable
         * on the User model. The password is NOT in this array — it
         * is assigned directly below, since the model guards it.
         *
         * Email verification is intentionally not asserted by seeding.
         * Existing verification state is preserved; new accounts must
         * complete the application's normal verification process.
         */
        $fill = [
            'email'               => $definition['email'],
            'username'            => $definition['username'],
            'first_name_am'       => $definition['first_name_am'],
            'first_name_en'       => $definition['first_name_en'],
            'father_name_am'      => $definition['father_name_am'],
            'father_name_en'      => $definition['father_name_en'],
            'grandfather_name_am' => $definition['grandfather_name_am'],
            'grandfather_name_en' => $definition['grandfather_name_en'],
            'address'             => $definition['address'],
            'default_tenant_id'   => $tenant->id,
            'locale'              => $definition['locale'],
        ];

        $user->fill($fill);
        if ($isNew) {
            $user->is_active = $definition['is_active'];
        }

        /*
         * New production bootstrap accounts receive a unique, unshared random secret.
         * It is never displayed or returned; the account holder
         * establishes a usable password through email reset.
         * Existing account passwords are preserved on ordinary reseeds.
         */
        if ($isNew) {
            $user->password = Hash::make(Str::random(64));
        }

        /*
         * Null the three audit columns if they exist on this schema
         * branch. See the class docblock §"The three Schema::hasColumn
         * guards".
         */
        if ($isNew && Schema::hasColumn('users', 'password_changed_at')) {
            $user->password_changed_at = null;
        }
        if ($isNew && Schema::hasColumn('users', 'last_login_at')) {
            $user->last_login_at = null;
        }
        if ($isNew && Schema::hasColumn('users', 'last_login_ip')) {
            $user->last_login_ip = null;
        }

        if ($user->isDirty()) {
            $user->save();
        }

        return $user;
    }
}