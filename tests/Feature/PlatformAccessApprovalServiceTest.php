<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\PlatformAccessAssignment;
use MaaleArna\Arna\Core\Authorization\Services\PlatformAccessApprovalService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PlatformAccessApprovalServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $requester;
    private User $owner;
    private User $approver;
    private User $recipient;
    private int $trustTenantId;
    private int $applicationId;
    private string $keyId = 'platform-owner-approval-test-key';
    private string $secretKey;

    protected function setUp(): void
    {
        parent::setUp();
        $tenant = \MaaleArna\Arna\Core\Tenancy\Models\Tenant::factory()->create(['is_active' => true]);
        $this->trustTenantId = (int) $tenant->id;
        $this->requester = User::factory()->create(['is_active' => true]);
        $this->owner = User::factory()->create(['is_active' => true]);
        $this->approver = User::factory()->create(['is_active' => true]);
        $this->recipient = User::factory()->create(['is_active' => true]);

        $this->grantPlatformPermission($this->requester, 'platform.access.assignments.request');
        $this->grantPlatformPermission($this->owner, 'platform.access.assignments.owner_sign');
        $this->grantPlatformPermission($this->approver, 'platform.access.assignments.approve');

        $pair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($pair);
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        DB::table('document_signing_keys')->insert([
            'tenant_id' => $this->trustTenantId,
            'key_id' => $this->keyId,
            'signer_user_id' => $this->owner->id,
            'algorithm' => 'Ed25519',
            'public_key_base64' => base64_encode($publicKey),
            'trusted_by_user_id' => $this->owner->id,
            'trust_reference' => 'Owner-controlled test trust fixture',
            'trusted_at' => now()->subMinute(),
            'valid_until' => null,
        ]);

        $this->applicationId = (int) DB::table('platform_applications')->insertGetId([
            'slug' => 'admin-approval-test-'.bin2hex(random_bytes(4)),
            'name_en' => 'Admin Approval Test',
            'domain' => 'admin-approval-'.bin2hex(random_bytes(4)).'.test',
            'is_active' => true,
            'is_frontend_ready' => false,
            'display_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    #[Test]
    public function tenant_scoped_assignment_rejects_owner_trust_from_another_tenant(): void
    {
        $targetTenant = \\MaaleArna\\Arna\\Core\\Tenancy\\Models\\Tenant::factory()->create(['is_active' => true]);
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $targetTenant->id,
            'user_id' => $this->recipient->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            app(PlatformAccessApprovalService::class)->request(
                $this->requester,
                $this->trustTenantId,
                (int) $this->owner->id,
                $this->keyId,
                PlatformAccessAssignment::SUBJECT_USER,
                (int) $this->recipient->id,
                (int) $targetTenant->id,
                $this->applicationId,
                'Attempt cross-tenant Owner trust',
            );
            self::fail('A tenant-scoped grant must not use Owner trust from another tenant.');
        } catch (\\Illuminate\\Auth\\Access\\AuthorizationException $exception) {
            self::assertStringContainsString('target tenant', $exception->getMessage());
            $this->assertDatabaseMissing('platform_access_assignments', [
                'tenant_id' => $targetTenant->id,
                'subject_type' => PlatformAccessAssignment::SUBJECT_USER,
                'subject_id' => $this->recipient->id,
                'application_id' => $this->applicationId,
            ]);
        }
    }

    #[Test]
    public function platform_access_requires_owner_signature_then_a_distinct_second_approver(): void
    {
        $service = app(PlatformAccessApprovalService::class);
        $challenge = $service->request(
            $this->requester, $this->trustTenantId, (int) $this->owner->id, $this->keyId,
            PlatformAccessAssignment::SUBJECT_USER, (int) $this->recipient->id, null,
            $this->applicationId, 'Grant Admin Console application access'
        );

        $assignment = PlatformAccessAssignment::query()->findOrFail($challenge['assignment_id']);
        self::assertSame(PlatformAccessAssignment::STATUS_PENDING, $assignment->status);
        self::assertFalse($assignment->isEffective());
        $authorization = app(\MaaleArna\Arna\Core\Authorization\Services\AuthorizationService::class);
        $applicationSlug = (string) DB::table('platform_applications')->where('id', $this->applicationId)->value('slug');
        self::assertFalse($authorization->canAccessApplication($applicationSlug, $this->recipient));

        $signature = sodium_crypto_sign_detached($challenge['canonical_payload'], $this->secretKey);
        $service->recordOwnerSignature(
            $this->owner, $challenge['challenge_uuid'], $challenge['nonce'], base64_encode($signature)
        );

        $signed = DB::table('platform_access_approval_challenges')
            ->where('challenge_uuid', $challenge['challenge_uuid'])->first();
        self::assertSame('owner_signed', $signed->status);
        self::assertNull($signed->consumed_at);
        self::assertFalse($assignment->fresh()->isEffective());

        $approved = $service->approve($this->approver, $challenge['challenge_uuid']);
        self::assertSame(PlatformAccessAssignment::STATUS_ACTIVE, $approved->status);
        self::assertSame($this->approver->id, (int) $approved->approved_by);
        self::assertSame($challenge['challenge_uuid'], $approved->approval_reference);
        self::assertNotNull($approved->owner_signature_verified_at);
        self::assertTrue($approved->isEffective());
        $authorization->clearUserCache($this->recipient);
        self::assertTrue($authorization->canAccessApplication($applicationSlug, $this->recipient));
        $this->assertDatabaseHas('platform_access_approval_challenges', [
            'challenge_uuid' => $challenge['challenge_uuid'],
            'status' => 'consumed',
            'approved_by' => $this->approver->id,
        ]);
        $this->assertDatabaseHas('access_assignment_events', [
            'action' => 'platform.access.approved',
            'approval_reference' => $challenge['challenge_uuid'],
        ]);

        try {
            $service->approve($this->approver, $challenge['challenge_uuid']);
            $this->fail('A consumed challenge must never be replayed.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            self::assertSame('consumed', DB::table('platform_access_approval_challenges')
                ->where('challenge_uuid', $challenge['challenge_uuid'])->value('status'));
        }
    }

    #[Test]
    public function altered_owner_challenge_signature_is_rejected_and_request_stays_pending(): void
    {
        $service = app(PlatformAccessApprovalService::class);
        $challenge = $service->request(
            $this->requester, $this->trustTenantId, (int) $this->owner->id, $this->keyId,
            PlatformAccessAssignment::SUBJECT_USER, (int) $this->approver->id, null,
            $this->applicationId, 'Grant Admin Console application access'
        );
        $badSignature = base64_encode(random_bytes(SODIUM_CRYPTO_SIGN_BYTES));

        try {
            $service->recordOwnerSignature(
                $this->owner, $challenge['challenge_uuid'], $challenge['nonce'], $badSignature
            );
            $this->fail('An invalid Owner signature must be rejected.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertDatabaseHas('platform_access_approval_challenges', [
                'challenge_uuid' => $challenge['challenge_uuid'], 'status' => 'issued',
                'signature_base64' => null,
            ]);
            $this->assertDatabaseHas('platform_access_assignments', [
                'id' => $challenge['assignment_id'], 'status' => 'pending',
            ]);
        }
    }

    #[Test]
    public function approved_application_access_inherits_through_a_tenant_scoped_user_role_assignment(): void
    {
        DB::table('tenant_memberships')->insert([
            'tenant_id' => $this->trustTenantId, 'user_id' => $this->recipient->id,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $role = Role::query()->create([
            'name_en' => 'Tenant Application Role',
            'slug' => 'tenant-application-role-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant', 'tenant_id' => $this->trustTenantId, 'is_active' => true,
        ]);
        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $this->trustTenantId,
            'user_id' => $this->recipient->id,
            'role_id' => $role->id,
            'assigned_by' => $this->requester->id,
            'status' => 'active',
            'reason' => 'Tenant application access role',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(PlatformAccessApprovalService::class);
        $challenge = $service->request(
            $this->requester, $this->trustTenantId, (int) $this->owner->id, $this->keyId,
            PlatformAccessAssignment::SUBJECT_ROLE, (int) $role->id, $this->trustTenantId,
            $this->applicationId, 'Grant application access to tenant role'
        );
        $signature = sodium_crypto_sign_detached($challenge['canonical_payload'], $this->secretKey);
        $service->recordOwnerSignature(
            $this->owner, $challenge['challenge_uuid'], $challenge['nonce'], base64_encode($signature)
        );
        $service->approve($this->approver, $challenge['challenge_uuid']);

        $authorization = app(\MaaleArna\Arna\Core\Authorization\Services\AuthorizationService::class);
        $authorization->clearUserCache($this->recipient);
        $applicationSlug = (string) DB::table('platform_applications')->where('id', $this->applicationId)->value('slug');
        self::assertTrue($authorization->canAccessApplication($applicationSlug, $this->recipient, $this->trustTenantId));
    }


    #[Test]
    public function approval_rejects_assignment_changes_after_the_owner_signed_the_challenge(): void
    {
        $service = app(PlatformAccessApprovalService::class);
        $challenge = $service->request(
            $this->requester, $this->trustTenantId, (int) $this->owner->id, $this->keyId,
            PlatformAccessAssignment::SUBJECT_USER, (int) $this->recipient->id, null,
            $this->applicationId, 'Grant Admin Console application access'
        );
        $signature = sodium_crypto_sign_detached($challenge['canonical_payload'], $this->secretKey);
        $service->recordOwnerSignature(
            $this->owner, $challenge['challenge_uuid'], $challenge['nonce'], base64_encode($signature)
        );

        DB::table('platform_access_assignments')->where('id', $challenge['assignment_id'])
            ->update(['reason' => 'Changed after Owner signature']);

        try {
            $service->approve($this->approver, $challenge['challenge_uuid']);
            self::fail('Approval must reject a pending assignment that differs from the signed payload.');
        } catch (\Illuminate\Auth\Access\AuthorizationException $exception) {
            self::assertStringContainsString('no longer matches', $exception->getMessage());
            $this->assertDatabaseHas('platform_access_assignments', [
                'id' => $challenge['assignment_id'], 'status' => 'pending',
                'reason' => 'Changed after Owner signature',
            ]);
            $this->assertDatabaseHas('platform_access_approval_challenges', [
                'challenge_uuid' => $challenge['challenge_uuid'], 'status' => 'owner_signed',
                'consumed_at' => null,
            ]);
        }
    }

    #[Test]
    public function tenant_scoped_user_group_and_role_access_requires_current_tenant_membership(): void
    {
        $authorization = app(\MaaleArna\Arna\Core\Authorization\Services\AuthorizationService::class);
        $applicationSlug = (string) DB::table('platform_applications')->where('id', $this->applicationId)->value('slug');
        $this->activateRecipientMembership();

        $userChallenge = app(PlatformAccessApprovalService::class)->request(
            $this->requester, $this->trustTenantId, (int) $this->owner->id, $this->keyId,
            PlatformAccessAssignment::SUBJECT_USER, (int) $this->recipient->id, $this->trustTenantId,
            $this->applicationId, 'Tenant member direct application access'
        );
        $this->signAndApprove($userChallenge);
        self::assertTrue($authorization->canAccessApplication($applicationSlug, $this->recipient, $this->trustTenantId));
        $this->revokeRecipientMembership();
        self::assertFalse($authorization->canAccessApplication($applicationSlug, $this->recipient, $this->trustTenantId));
        DB::table('platform_access_assignments')->where('id', $userChallenge['assignment_id'])
            ->update(['status' => 'revoked', 'revoked_at' => now()]);

        $this->activateRecipientMembership();
        $group = \MaaleArna\Arna\Core\Tenancy\Models\TenantGroup::query()->create([
            'tenant_id' => $this->trustTenantId, 'name' => 'Approval Group',
            'slug' => 'approval-group-'.bin2hex(random_bytes(4)), 'is_active' => true,
            'created_by' => $this->requester->id,
        ]);
        DB::table('tenant_group_memberships')->insert([
            'tenant_id' => $this->trustTenantId, 'group_id' => $group->id,
            'user_id' => $this->recipient->id, 'added_by' => $this->requester->id,
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $groupChallenge = app(PlatformAccessApprovalService::class)->request(
            $this->requester, $this->trustTenantId, (int) $this->owner->id, $this->keyId,
            PlatformAccessAssignment::SUBJECT_GROUP, (int) $group->id, $this->trustTenantId,
            $this->applicationId, 'Tenant group application access'
        );
        $this->signAndApprove($groupChallenge);
        self::assertTrue($authorization->canAccessApplication($applicationSlug, $this->recipient, $this->trustTenantId));
        $group->delete();
        $authorization->clearUserCache($this->recipient);
        self::assertFalse($authorization->canAccessApplication($applicationSlug, $this->recipient, $this->trustTenantId));
        DB::table('platform_access_assignments')->where('id', $groupChallenge['assignment_id'])
            ->update(['status' => 'revoked', 'revoked_at' => now()]);

        $this->activateRecipientMembership();
        $role = Role::query()->create([
            'name_en' => 'Tenant Access Role', 'slug' => 'tenant-access-role-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant', 'tenant_id' => $this->trustTenantId, 'is_active' => true,
        ]);
        DB::table('tenant_user_role_assignments')->insert([
            'tenant_id' => $this->trustTenantId, 'user_id' => $this->recipient->id,
            'role_id' => $role->id, 'assigned_by' => $this->requester->id,
            'status' => 'active', 'reason' => 'Membership revocation regression',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $roleChallenge = app(PlatformAccessApprovalService::class)->request(
            $this->requester, $this->trustTenantId, (int) $this->owner->id, $this->keyId,
            PlatformAccessAssignment::SUBJECT_ROLE, (int) $role->id, $this->trustTenantId,
            $this->applicationId, 'Tenant role application access'
        );
        $this->signAndApprove($roleChallenge);
        self::assertTrue($authorization->canAccessApplication($applicationSlug, $this->recipient, $this->trustTenantId));
        $this->revokeRecipientMembership();
        self::assertFalse($authorization->canAccessApplication($applicationSlug, $this->recipient, $this->trustTenantId));
    }

    #[Test]
    public function application_scoped_role_and_tenant_policy_cannot_bleed_into_another_application(): void
    {
        $otherApplicationId = (int) DB::table('platform_applications')->insertGetId([
            'slug' => 'other-app-'.bin2hex(random_bytes(4)), 'name_en' => 'Other App',
            'domain' => 'other-app-'.bin2hex(random_bytes(4)).'.test', 'is_active' => true,
            'is_frontend_ready' => false, 'display_order' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $scopedRole = Role::query()->create([
            'name_en' => 'Other Application Role', 'slug' => 'other-app-role-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant', 'tenant_id' => $this->trustTenantId, 'is_active' => true,
        ]);
        $scopedRole->forceFill(['application_id' => $otherApplicationId])->save();

        try {
            app(PlatformAccessApprovalService::class)->request(
                $this->requester, $this->trustTenantId, (int) $this->owner->id, $this->keyId,
                PlatformAccessAssignment::SUBJECT_ROLE, (int) $scopedRole->id, $this->trustTenantId,
                $this->applicationId, 'Attempt cross-application role grant'
            );
            self::fail('A role owned by another application must not be assigned to this application.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertDatabaseMissing('platform_access_assignments', [
                'subject_type' => 'role', 'subject_id' => $scopedRole->id, 'application_id' => $this->applicationId,
            ]);
        }

        $this->activateRecipientMembership();
        $policyRole = Role::query()->create([
            'name_en' => 'Other App Policy Role', 'slug' => 'other-app-policy-role-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant', 'tenant_id' => $this->trustTenantId, 'is_active' => true,
        ]);
        $applicationSlug = (string) DB::table('platform_applications')->where('id', $this->applicationId)->value('slug');
        $applicationPermission = Permission::query()->create([
            'name_en' => 'Access '.$applicationSlug,
            'slug' => 'app.'.$applicationSlug.'.access',
            'scope' => 'tenant',
            'tenant_id' => $this->trustTenantId,
            'application_id' => $this->applicationId,
            'is_active' => true,
        ]);
        $policyRole->permissions()->attach($applicationPermission->id, ['assigned_at' => now()]);
        $challenge = app(PlatformAccessApprovalService::class)->request(
            $this->requester, $this->trustTenantId, (int) $this->owner->id, $this->keyId,
            PlatformAccessAssignment::SUBJECT_ROLE, (int) $policyRole->id, $this->trustTenantId,
            $this->applicationId, 'Try to grant access to another app'
        );
        $this->signAndApprove($challenge);
        DB::table('tenant_policy_assignments')->insert([
            'tenant_id' => $this->trustTenantId, 'assignment_type' => 'role',
            'role_id' => $policyRole->id, 'application_id' => $otherApplicationId,
            'assigned_by' => $this->requester->id, 'status' => 'active',
            'reason' => 'Other application only', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $authorization = app(\MaaleArna\Arna\Core\Authorization\Services\AuthorizationService::class);
        $authorization->clearUserCache($this->recipient);
        $applicationSlug = (string) DB::table('platform_applications')->where('id', $this->applicationId)->value('slug');
        self::assertFalse($authorization->canAccessApplication($applicationSlug, $this->recipient, $this->trustTenantId));
    }

    #[Test]
    public function requester_cannot_be_the_independent_second_approver(): void
    {
        $this->grantPlatformPermission($this->requester, 'platform.access.assignments.approve');
        $service = app(PlatformAccessApprovalService::class);
        $challenge = $service->request(
            $this->requester, $this->trustTenantId, (int) $this->owner->id, $this->keyId,
            PlatformAccessAssignment::SUBJECT_USER, (int) $this->approver->id, null,
            $this->applicationId, 'Grant Admin Console application access'
        );
        $signature = sodium_crypto_sign_detached($challenge['canonical_payload'], $this->secretKey);
        $service->recordOwnerSignature(
            $this->owner, $challenge['challenge_uuid'], $challenge['nonce'], base64_encode($signature)
        );

        try {
            $service->approve($this->requester, $challenge['challenge_uuid']);
            $this->fail('The requester must not approve their own request.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertDatabaseHas('platform_access_approval_challenges', [
                'challenge_uuid' => $challenge['challenge_uuid'], 'status' => 'owner_signed',
                'consumed_at' => null,
            ]);
        }
    }


    private function signAndApprove(array $challenge): void
    {
        $service = app(PlatformAccessApprovalService::class);
        $signature = sodium_crypto_sign_detached($challenge['canonical_payload'], $this->secretKey);
        $service->recordOwnerSignature(
            $this->owner, $challenge['challenge_uuid'], $challenge['nonce'], base64_encode($signature)
        );
        $service->approve($this->approver, $challenge['challenge_uuid']);
    }

    private function activateRecipientMembership(): void
    {
        DB::table('tenant_memberships')->updateOrInsert(
            ['tenant_id' => $this->trustTenantId, 'user_id' => $this->recipient->id],
            ['status' => 'active', 'created_at' => now(), 'updated_at' => now()]
        );
    }

    private function revokeRecipientMembership(): void
    {
        DB::table('tenant_memberships')->where('tenant_id', $this->trustTenantId)
            ->where('user_id', $this->recipient->id)->delete();
    }

    private function grantPlatformPermission(User $user, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name_en' => $slug, 'scope' => 'global', 'tenant_id' => null, 'application_id' => null, 'is_active' => true]
        );
        $role = Role::query()->create([
            'name_en' => 'Platform Approval Role', 'slug' => 'platform-approval-'.bin2hex(random_bytes(4)),
            'scope' => 'platform', 'tenant_id' => null, 'application_id' => null, 'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);
        $user->roles()->attach($role->id, ['assigned_at' => now(), 'assigned_by' => $user->id]);
    }
}
