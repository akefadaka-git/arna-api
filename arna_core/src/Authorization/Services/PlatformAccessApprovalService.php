<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\PlatformAccessAssignment;
use MaaleArna\Arna\Core\Tenancy\Events\TenantAccessAssignmentChanged;

final class PlatformAccessApprovalService
{
    private const REQUEST_PERMISSION = 'platform.access.assignments.request';
    private const OWNER_SIGN_PERMISSION = 'platform.access.assignments.owner_sign';
    private const APPROVE_PERMISSION = 'platform.access.assignments.approve';
    private const CHALLENGE_TTL_MINUTES = 10;

    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    /**
     * Create a pending application-access request and an owner-signable,
     * action-bound, short-lived challenge. The raw nonce is returned once.
     *
     * @return array{assignment_id:int,challenge_uuid:string,nonce:string,canonical_payload:string,expires_at:string}
     */
    public function request(
        User $requester,
        int $trustTenantId,
        int $ownerSignerId,
        string $ownerKeyId,
        string $subjectType,
        int $subjectId,
        ?int $tenantId,
        int $applicationId,
        string $reason,
    ): array {
        $this->requirePermission(self::REQUEST_PERMISSION, $requester);
        if (!$requester->is_active || $ownerSignerId === (int) $requester->id) {
            throw new AuthorizationException('An active requester and a separate Owner signer are required.');
        }
        $this->assertSubject($subjectType, $subjectId, $tenantId, $applicationId);
        $this->assertTrustTenantForTarget($trustTenantId, $tenantId);
        $application = DB::table('platform_applications')->where('id', $applicationId)->where('is_active', true)->first();
        if ($application === null) {
            throw ValidationException::withMessages(['application_id' => 'The target application is unavailable.']);
        }

        $owner = User::query()->whereKey($ownerSignerId)->where('is_active', true)->first();
        if ($owner === null) {
            throw ValidationException::withMessages(['owner_signer_id' => 'The designated Owner signer is not active.']);
        }
        $this->requirePermission(self::OWNER_SIGN_PERMISSION, $owner);

        $key = $this->trustedOwnerKey($trustTenantId, $ownerSignerId, $ownerKeyId);
        if ((int) $key->trusted_by_user_id === (int) $requester->id) {
            throw new AuthorizationException('The requester cannot establish the Owner signing trust for this request.');
        }

        $challengeUuid = (string) Str::uuid();
        $nonce = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expiresAt = now()->addMinutes(self::CHALLENGE_TTL_MINUTES);
        $payload = self::canonicalPayload([
            'contract' => 'ARNA-PLATFORM-ACCESS-APPROVAL-V1',
            'challenge_uuid' => $challengeUuid,
            'nonce' => $nonce,
            'requester_id' => (int) $requester->id,
            'owner_signer_id' => $ownerSignerId,
            'owner_key_id' => $ownerKeyId,
            'trust_tenant_id' => $trustTenantId,
            'action' => 'grant_application_access',
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'tenant_id' => $tenantId,
            'application_id' => $applicationId,
            'reason_sha256' => hash('sha256', trim($reason)),
            'expires_at' => $expiresAt->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ]);

        return DB::transaction(function () use (
            $requester, $trustTenantId, $ownerSignerId, $key, $subjectType, $subjectId,
            $tenantId, $applicationId, $reason, $challengeUuid, $nonce, $expiresAt, $payload
        ): array {
            $assignment = PlatformAccessAssignment::query()->create([
                'tenant_id' => $tenantId,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'application_id' => $applicationId,
                'granted_by' => $requester->id,
                'status' => PlatformAccessAssignment::STATUS_PENDING,
                'reason' => trim($reason),
            ]);

            DB::table('platform_access_approval_challenges')->insert([
                'challenge_uuid' => $challengeUuid,
                'assignment_id' => $assignment->id,
                'trust_tenant_id' => $trustTenantId,
                'signing_key_id' => $key->id,
                'requester_id' => $requester->id,
                'owner_signer_id' => $ownerSignerId,
                'challenge_hash' => hash('sha256', $nonce),
                'payload_sha256' => hash('sha256', $payload),
                'canonical_payload_encrypted' => Crypt::encryptString($payload),
                'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
                'status' => 'issued',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit($tenantId, (int) $requester->id, 'platform.access.requested', $subjectType, $subjectId,
                $applicationId, trim($reason), $challengeUuid, ['assignment_id' => $assignment->id, 'status' => 'pending']);

            return [
                'assignment_id' => (int) $assignment->id,
                'challenge_uuid' => $challengeUuid,
                'nonce' => $nonce,
                'canonical_payload' => $payload,
                'expires_at' => $expiresAt->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            ];
        });
    }

    /**
     * Verify and persist the Owner's detached Ed25519 signature. It cannot
     * activate the assignment; a separate approver must consume the challenge.
     */
    public function recordOwnerSignature(User $ownerSigner, string $challengeUuid, string $nonce, string $signatureBase64): void
    {
        if (!extension_loaded('sodium')) {
            throw new \LogicException('The sodium extension is required for Owner signature verification.');
        }
        $this->requirePermission(self::OWNER_SIGN_PERMISSION, $ownerSigner);
        $signature = base64_decode($signatureBase64, true);
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw ValidationException::withMessages(['signature' => 'A valid base64 Ed25519 detached signature is required.']);
        }

        DB::transaction(function () use ($ownerSigner, $challengeUuid, $nonce, $signatureBase64, $signature): void {
            $challenge = DB::table('platform_access_approval_challenges')
                ->where('challenge_uuid', $challengeUuid)->lockForUpdate()->first();
            if ($challenge === null || $challenge->status !== 'issued' || $challenge->consumed_at !== null
                || now()->greaterThanOrEqualTo($challenge->expires_at)
                || (int) $challenge->owner_signer_id !== (int) $ownerSigner->id
                || !hash_equals((string) $challenge->challenge_hash, hash('sha256', $nonce))) {
                throw new AuthorizationException('The approval challenge is invalid, expired, already used, or assigned to another signer.');
            }

            $key = $this->trustedOwnerKey(
                (int) $challenge->trust_tenant_id,
                (int) $ownerSigner->id,
                (string) DB::table('document_signing_keys')->where('id', $challenge->signing_key_id)->value('key_id')
            );
            $assignment = PlatformAccessAssignment::query()->whereKey($challenge->assignment_id)->firstOrFail();
            $this->assertTrustTenantForTarget((int) $challenge->trust_tenant_id, $assignment->tenant_id === null ? null : (int) $assignment->tenant_id);
            if ($assignment->status !== PlatformAccessAssignment::STATUS_PENDING) {
                throw new AuthorizationException('The platform access request is no longer pending.');
            }
            $payload = Crypt::decryptString((string) $challenge->canonical_payload_encrypted);
            if (!hash_equals((string) $challenge->payload_sha256, hash('sha256', $payload))) {
                throw new AuthorizationException('The approval challenge payload has changed.');
            }

            $publicKey = base64_decode((string) $key->public_key_base64, true);
            if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || !sodium_crypto_sign_verify_detached($signature, $payload, $publicKey)) {
                throw new AuthorizationException('The Owner signature does not verify against the trusted Ed25519 key.');
            }

            DB::table('platform_access_approval_challenges')->where('id', $challenge->id)->update([
                'signature_base64' => $signatureBase64,
                'owner_signed_at' => now(),
                'status' => 'owner_signed',
                'updated_at' => now(),
            ]);
            $this->audit($assignment->tenant_id, (int) $ownerSigner->id, 'platform.access.owner_signed',
                $assignment->subject_type, (int) $assignment->subject_id, (int) $assignment->application_id,
                'Owner signed action-bound one-use challenge', $challengeUuid, ['status' => 'owner_signed']);
        });
    }

    /**
     * Independent second-person approval consumes the signed challenge and
     * activates the assignment atomically with the audit event.
     */
    public function approve(User $approver, string $challengeUuid): PlatformAccessAssignment
    {
        $this->requirePermission(self::APPROVE_PERMISSION, $approver);
        if (!$approver->is_active) {
            throw new AuthorizationException('An active independent approver is required.');
        }

        return DB::transaction(function () use ($approver, $challengeUuid): PlatformAccessAssignment {
            $challenge = DB::table('platform_access_approval_challenges')
                ->where('challenge_uuid', $challengeUuid)->lockForUpdate()->first();
            if ($challenge === null || $challenge->status !== 'owner_signed' || $challenge->consumed_at !== null
                || now()->greaterThanOrEqualTo($challenge->expires_at)) {
                throw new AuthorizationException('The signed approval challenge is invalid, expired, or already consumed.');
            }
            if ((int) $approver->id === (int) $challenge->requester_id
                || (int) $approver->id === (int) $challenge->owner_signer_id
                || (int) $challenge->requester_id === (int) $challenge->owner_signer_id) {
                throw new AuthorizationException('Requester, Owner signer and second approver must be three distinct people.');
            }

            $ownerSigner = User::query()->whereKey($challenge->owner_signer_id)->where('is_active', true)->first();
            if ($ownerSigner === null) {
                throw new AuthorizationException('The Owner signer is no longer active.');
            }
            $this->requirePermission(self::OWNER_SIGN_PERMISSION, $ownerSigner);
            $keyId = (string) DB::table('document_signing_keys')->where('id', $challenge->signing_key_id)->value('key_id');
            $key = $this->trustedOwnerKey((int) $challenge->trust_tenant_id, (int) $ownerSigner->id, $keyId);
            $payload = Crypt::decryptString((string) $challenge->canonical_payload_encrypted);
            $signature = base64_decode((string) $challenge->signature_base64, true);
            $publicKey = base64_decode((string) $key->public_key_base64, true);
            if (!hash_equals((string) $challenge->payload_sha256, hash('sha256', $payload))
                || $signature === false || $publicKey === false
                || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || !sodium_crypto_sign_verify_detached($signature, $payload, $publicKey)) {
                throw new AuthorizationException('The Owner signature or signing-key trust is no longer valid.');
            }

            $assignment = PlatformAccessAssignment::query()->whereKey($challenge->assignment_id)->lockForUpdate()->firstOrFail();
            $this->assertTrustTenantForTarget((int) $challenge->trust_tenant_id, $assignment->tenant_id === null ? null : (int) $assignment->tenant_id);
            if ($assignment->status !== PlatformAccessAssignment::STATUS_PENDING) {
                throw new AuthorizationException('The platform access request is no longer pending.');
            }
            $payloadData = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $nonce = $payloadData['nonce'] ?? null;
            if (!is_string($nonce)
                || !hash_equals((string) $challenge->challenge_hash, hash('sha256', $nonce))
                || !hash_equals($payload, $this->payloadForChallenge($challenge, $assignment, $nonce, $keyId))) {
                throw new AuthorizationException('The signed approval payload no longer matches the pending assignment.');
            }
            if ($this->isAssignmentBeneficiary($assignment, $approver)) {
                throw new AuthorizationException('The recipient of the application access grant cannot approve that grant.');
            }

            $updated = DB::table('platform_access_approval_challenges')->where('id', $challenge->id)
                ->where('status', 'owner_signed')->whereNull('consumed_at')->update([
                    'status' => 'consumed',
                    'consumed_at' => now(),
                    'approved_by' => $approver->id,
                    'approved_at' => now(),
                    'updated_at' => now(),
                ]);
            if ($updated !== 1) {
                throw new AuthorizationException('The one-use approval challenge has already been consumed.');
            }

            $assignment->forceFill([
                'status' => PlatformAccessAssignment::STATUS_ACTIVE,
                'approved_by' => $approver->id,
                'approval_reference' => $challengeUuid,
                'owner_signature_verified_at' => $challenge->owner_signed_at,
            ])->save();

            $this->audit($assignment->tenant_id, (int) $approver->id, 'platform.access.approved',
                $assignment->subject_type, (int) $assignment->subject_id, (int) $assignment->application_id,
                'Independent second-person approval', $challengeUuid, ['status' => 'active']);
            TenantAccessAssignmentChanged::dispatch(
                $assignment->tenant_id === null ? (int) $challenge->trust_tenant_id : (int) $assignment->tenant_id,
                $assignment->subject_type,
                (int) $assignment->subject_id,
            );
            return $assignment->fresh();
        });
    }

    private function isAssignmentBeneficiary(PlatformAccessAssignment $assignment, User $user): bool
    {
        return match ($assignment->subject_type) {
            PlatformAccessAssignment::SUBJECT_USER => (int) $assignment->subject_id === (int) $user->id,
            PlatformAccessAssignment::SUBJECT_ROLE => DB::table('user_has_roles')
                ->where('user_id', $user->id)->where('role_id', $assignment->subject_id)->exists()
                || ($assignment->tenant_id !== null && DB::table('tenant_user_role_assignments')
                    ->where('tenant_id', $assignment->tenant_id)->where('user_id', $user->id)
                    ->where('role_id', $assignment->subject_id)->where('status', 'active')->whereNull('revoked_at')
                    ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                    ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->exists())
                || ($assignment->tenant_id !== null && DB::table('tenant_policy_assignments')
                    ->where('tenant_id', $assignment->tenant_id)->where('assignment_type', 'role')
                    ->where('role_id', $assignment->subject_id)->where('status', 'active')->whereNull('revoked_at')->exists())
                || ($assignment->tenant_id !== null && DB::table('tenant_group_role_assignments as tgra')
                    ->join('tenant_group_memberships as tgm', function ($join): void {
                        $join->on('tgm.tenant_id', '=', 'tgra.tenant_id')->on('tgm.group_id', '=', 'tgra.group_id');
                    })
                    ->join('tenant_groups as tg', function ($join): void {
                        $join->on('tg.tenant_id', '=', 'tgra.tenant_id')->on('tg.id', '=', 'tgra.group_id');
                    })
                    ->where('tgra.tenant_id', $assignment->tenant_id)->where('tgra.role_id', $assignment->subject_id)
                    ->where('tgm.user_id', $user->id)->where('tgm.status', 'active')
                    ->where('tg.is_active', true)->whereNull('tg.deleted_at')
                    ->where('tgra.status', 'active')->whereNull('tgra.revoked_at')
                    ->where(fn ($q) => $q->whereNull('tgra.starts_at')->orWhere('tgra.starts_at', '<=', now()))
                    ->where(fn ($q) => $q->whereNull('tgra.ends_at')->orWhere('tgra.ends_at', '>', now()))->exists()),
            PlatformAccessAssignment::SUBJECT_GROUP => DB::table('tenant_group_memberships')
                ->join('tenant_groups as tg', function ($join): void {
                    $join->on('tg.id', '=', 'tenant_group_memberships.group_id')
                        ->on('tg.tenant_id', '=', 'tenant_group_memberships.tenant_id');
                })
                ->where('tenant_group_memberships.tenant_id', $assignment->tenant_id)
                ->where('tenant_group_memberships.group_id', $assignment->subject_id)
                ->where('tenant_group_memberships.user_id', $user->id)
                ->where('tenant_group_memberships.status', 'active')
                ->where('tg.is_active', true)->whereNull('tg.deleted_at')->exists(),
            PlatformAccessAssignment::SUBJECT_TENANT => DB::table('tenant_memberships')
                ->where('tenant_id', $assignment->tenant_id)->where('user_id', $user->id)
                ->where('status', 'active')->exists(),
            default => true,
        };
    }

    private function requirePermission(string $permission, User $user): void
    {
        if (!$this->authorization->hasPermission($permission, $user, null, null)) {
            throw new AuthorizationException('The required platform-wide approval permission is not granted.');
        }
    }

    private function trustedOwnerKey(int $trustTenantId, int $ownerSignerId, string $keyId): object
    {
        $key = DB::table('document_signing_keys')
            ->where('tenant_id', $trustTenantId)->where('key_id', $keyId)
            ->where('signer_user_id', $ownerSignerId)->where('algorithm', 'Ed25519')
            ->where('trusted_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', now()))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('document_signing_key_revocations')
                ->whereColumn('document_signing_key_revocations.signing_key_id', 'document_signing_keys.id'))
            ->lockForUpdate()
            ->first();
        if ($key === null) {
            throw new AuthorizationException('The Owner signing key is not trusted, valid or active.');
        }
        $trustOwner = User::query()->whereKey($key->trusted_by_user_id)->where('is_active', true)->first();
        if ($trustOwner === null || !$this->authorization->hasPermission(self::OWNER_SIGN_PERMISSION, $trustOwner, null, null)) {
            throw new AuthorizationException('The signing key trust record is not backed by an active Owner authority.');
        }
        return $key;
    }

    /**
     * Tenant-scoped grants must be signed with a key trusted in that same tenant.
     * Platform-wide grants retain their separately governed platform signing trust.
     */
    private function assertTrustTenantForTarget(int $trustTenantId, ?int $targetTenantId): void
    {
        if ($targetTenantId !== null && $trustTenantId !== $targetTenantId) {
            throw new AuthorizationException('The Owner signing key must be trusted in the target tenant.');
        }
    }

    private function assertSubject(string $type, int $id, ?int $tenantId, int $applicationId): void
    {
        $valid = match ($type) {
            PlatformAccessAssignment::SUBJECT_USER => DB::table('users')->where('id', $id)->where('is_active', true)->exists(),
            PlatformAccessAssignment::SUBJECT_GROUP => $tenantId !== null && DB::table('tenant_groups')
                ->where('id', $id)->where('tenant_id', $tenantId)->where('is_active', true)
                ->whereNull('deleted_at')->exists(),
            PlatformAccessAssignment::SUBJECT_ROLE => DB::table('roles')->where('id', $id)->where('is_active', true)
                ->where('scope', $tenantId === null ? 'platform' : 'tenant')
                ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
                ->where(fn ($q) => $q->whereNull('application_id')->orWhere('application_id', $applicationId))->exists(),
            PlatformAccessAssignment::SUBJECT_TENANT => $tenantId !== null && $tenantId === $id
                && DB::table('tenants')->where('id', $id)->where('is_active', true)->exists(),
            default => false,
        };
        if (!$valid) {
            throw ValidationException::withMessages(['subject_id' => 'The target subject is invalid or outside the selected tenant.']);
        }
        if ($type === PlatformAccessAssignment::SUBJECT_USER && $tenantId !== null
            && !DB::table('tenant_memberships')->where('tenant_id', $tenantId)->where('user_id', $id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['subject_id' => 'A tenant-scoped user assignment requires active membership in that tenant.']);
        }
        if ($tenantId !== null && !DB::table('tenants')->where('id', $tenantId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['tenant_id' => 'The target tenant is unavailable.']);
        }
    }

    private function payloadForChallenge(object $challenge, PlatformAccessAssignment $assignment, string $nonce, string $keyId): string
    {
        return self::canonicalPayload([
            'contract' => 'ARNA-PLATFORM-ACCESS-APPROVAL-V1',
            'challenge_uuid' => $challenge->challenge_uuid,
            'nonce' => $nonce,
            'requester_id' => (int) $challenge->requester_id,
            'owner_signer_id' => (int) $challenge->owner_signer_id,
            'owner_key_id' => $keyId,
            'trust_tenant_id' => (int) $challenge->trust_tenant_id,
            'action' => 'grant_application_access',
            'subject_type' => $assignment->subject_type,
            'subject_id' => (int) $assignment->subject_id,
            'tenant_id' => $assignment->tenant_id === null ? null : (int) $assignment->tenant_id,
            'application_id' => (int) $assignment->application_id,
            'reason_sha256' => hash('sha256', trim((string) $assignment->reason)),
            'expires_at' => \Illuminate\Support\Carbon::parse($challenge->expires_at)->utc()->format('Y-m-d\TH:i:s\Z'),
        ]);
    }

    private static function canonicalPayload(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function audit(?int $tenantId, int $actorId, string $action, string $subjectType, int $subjectId,
        int $applicationId, string $reason, string $approvalReference, array $afterState): void
    {
        DB::table('access_assignment_events')->insert([
            'tenant_id' => $tenantId, 'actor_id' => $actorId, 'action' => $action,
            'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'target_type' => 'application', 'target_id' => $applicationId,
            'approval_reference' => $approvalReference, 'request_id' => request()->headers->get('X-Request-ID'),
            'reason' => $reason, 'after_state' => json_encode($afterState, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
