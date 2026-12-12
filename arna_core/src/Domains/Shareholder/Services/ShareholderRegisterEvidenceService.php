<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Shareholder\Services;

use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Audit\Models\AuditLog;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareholderRegisterEvidence;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareholderRegisterEvidenceDecision;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use RuntimeException;

final class ShareholderRegisterEvidenceService
{
    public function __construct(
        private readonly ShareholderRegisterEvidencePolicy $policy,
        private readonly AuthorizationService $authorization,
    ) {
    }

    /** @param array<string,mixed> $input */
    public function submit(array $input, User $actor, int $tenantId): ShareholderRegisterEvidence
    {
        $this->assertTenantActor($actor, $tenantId);
        $this->authorization->requirePermission('shareholder.register_evidence.submit', $actor, $tenantId);

        $packet = $this->policy->evaluateSubmission($input, (int) $actor->id);
        if (! $packet['allowed']) {
            throw new DomainException('Shareholder register evidence is invalid: ' . implode(',', $packet['reason_codes']));
        }

        return DB::transaction(function () use ($packet, $actor, $tenantId): ShareholderRegisterEvidence {
            $evidence = ShareholderRegisterEvidence::query()->create([
                'tenant_id' => $tenantId,
                ...$packet['attributes'],
            ]);

            $this->appendDecision(
                $evidence,
                1,
                'submitted',
                null,
                ShareholderRegisterEvidencePolicy::STATUS_PENDING,
                $actor,
                'Evidence provenance submitted for independent verification.',
            );

            $this->appendAudit($evidence, 'shareholder.register_evidence.submitted', $actor, [
                'status' => $evidence->status,
                'version' => $evidence->version,
                'evidence_type' => $evidence->evidence_type,
                'source_reference' => $evidence->source_reference,
                'source_sha256' => $evidence->source_sha256,
            ]);

            return $evidence->fresh('decisions');
        });
    }

    public function decide(
        int $evidenceId,
        User $actor,
        int $tenantId,
        int $expectedVersion,
        string $decision,
        string $note,
    ): ShareholderRegisterEvidence {
        $this->assertTenantActor($actor, $tenantId);
        $this->authorization->requirePermission('shareholder.register_evidence.verify', $actor, $tenantId);

        if ($expectedVersion < 1) {
            throw new DomainException('A positive expected evidence version is required.');
        }

        return DB::transaction(function () use (
            $evidenceId,
            $actor,
            $tenantId,
            $expectedVersion,
            $decision,
            $note,
        ): ShareholderRegisterEvidence {
            $evidence = ShareholderRegisterEvidence::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($evidenceId)
                ->lockForUpdate()
                ->first();

            if ($evidence === null) {
                throw new RuntimeException('Shareholder register evidence was not found in this tenant.');
            }
            if ((int) $evidence->version !== $expectedVersion) {
                throw new DomainException('Shareholder register evidence changed; reload before retrying.');
            }

            $packet = $this->policy->evaluateDecision($evidence->toArray(), (int) $actor->id, $decision, $note);
            if (! $packet['allowed']) {
                throw new DomainException('Shareholder register evidence decision is not permitted: ' . implode(',', $packet['reason_codes']));
            }

            $fromStatus = (string) $evidence->status;
            $evidence->status = $packet['status'];
            $evidence->version = $expectedVersion + 1;
            $evidence->save();

            $this->appendDecision(
                $evidence,
                $evidence->version,
                $decision === 'verify' ? 'verified' : 'rejected',
                $fromStatus,
                $evidence->status,
                $actor,
                trim($note),
            );

            $this->appendAudit($evidence, 'shareholder.register_evidence.' . $evidence->status, $actor, [
                'status' => $evidence->status,
                'version' => $evidence->version,
                'source_reference' => $evidence->source_reference,
                'source_sha256' => $evidence->source_sha256,
                'decision' => $decision,
            ]);

            return $evidence->fresh('decisions');
        });
    }

    private function assertTenantActor(User $actor, int $tenantId): void
    {
        if ($tenantId < 1 || ! $actor->exists || ! $actor->is_active) {
            throw new AuthorizationException('An active authenticated tenant member is required.');
        }

        $tenantIsActive = DB::table('tenants')
            ->where('id', $tenantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        $hasMembership = DB::table('tenant_memberships')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $actor->id)
            ->where('status', TenantMembership::STATUS_ACTIVE)
            ->exists();

        if (! $tenantIsActive || ! $hasMembership) {
            throw new AuthorizationException('Active membership in the selected tenant is required.');
        }
    }

    private function appendDecision(
        ShareholderRegisterEvidence $evidence,
        int $sequence,
        string $decisionType,
        ?string $fromStatus,
        string $toStatus,
        User $actor,
        string $note,
    ): void {
        ShareholderRegisterEvidenceDecision::query()->create([
            'tenant_id' => $evidence->tenant_id,
            'evidence_id' => $evidence->id,
            'sequence' => $sequence,
            'decision_type' => $decisionType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_user_id' => $actor->id,
            'note' => $note,
            'source_sha256' => $evidence->source_sha256,
            'created_at' => now(),
        ]);
    }

    /** @param array<string,mixed> $summary */
    private function appendAudit(
        ShareholderRegisterEvidence $evidence,
        string $action,
        User $actor,
        array $summary,
    ): void {
        AuditLog::query()->create([
            'user_id' => $actor->id,
            'tenant_id' => $evidence->tenant_id,
            'action' => $action,
            'resource_type' => 'shareholder_register_evidence',
            'resource_id' => (string) $evidence->id,
            'new_values' => $summary,
            'metadata' => ['decision_sequence' => $evidence->version],
        ]);
    }
}
