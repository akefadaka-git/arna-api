<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class GovernanceElectionProxyEntitlementService
{
    /**
     * Evaluate only the administrative eligibility boundary. This method
     * never issues a ballot, credential, voting weight or ballot-choice record.
     */
    public function evaluateProxyEligibility(int $tenantId, int $electionId, int $authorizationId): array
    {
        $election = DB::table('governance_elections')
            ->where('tenant_id', $tenantId)->where('id', $electionId)->first();
        if (!$election) {
            throw new NotFoundHttpException('Election was not found in this tenant.');
        }

        $authorization = DB::table('governance_proxy_authorizations')
            ->where('tenant_id', $tenantId)->where('id', $authorizationId)
            ->whereNull('deleted_at')->first();
        if (!$authorization) {
            throw new NotFoundHttpException('Proxy authorization was not found in this tenant.');
        }

        $reasons = [];
        if (!in_array($election->status, ['authorized', 'scheduled'], true)
            || empty($election->authority_evidence_id)
            || empty($election->authority_verified_by)
            || empty($election->authority_verified_at)
            || empty($election->rule_set_version)
            || empty($election->rule_set_digest)) {
            $reasons[] = 'Election authority and versioned election rules are not verified and active.';
        }

        $electionAuthorityEvidenceVerified = DB::table('governance_election_authority_evidence')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->where('id', $election->authority_evidence_id ?? 0)
            ->where('document_id', $election->authority_document_id ?? 0)
            ->where('content_sha256', $election->authority_evidence_digest ?? '')
            ->where('status', 'verified')
            ->where('verified_by', $election->authority_verified_by ?? 0)
            ->whereNotNull('reviewed_by')->whereNotNull('reviewed_at')
            ->whereNotNull('review_reason')
            ->whereColumn('recorded_by', '!=', 'reviewed_by')
            ->whereColumn('recorded_by', '!=', 'verified_by')
            ->whereNotNull('verified_at')->exists();
        if (!$electionAuthorityEvidenceVerified) {
            $reasons[] = 'The election authority evidence record is not independently verified.';
        }

        $proxyRulesVerified = DB::table('governance_election_authority_evidence')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->where('instrument_type', 'proxy_rules')
            ->where('status', 'verified')
            ->where('document_id', $election->rule_set_document_id ?? 0)
            ->where('content_sha256', $election->rule_set_digest ?? '')
            ->whereNotNull('reviewed_by')->whereNotNull('reviewed_at')
            ->whereNotNull('review_reason')
            ->whereColumn('recorded_by', '!=', 'reviewed_by')
            ->whereColumn('recorded_by', '!=', 'verified_by')
            ->whereNotNull('verified_by')->whereNotNull('verified_at')
            ->exists();
        if (!$proxyRulesVerified) {
            $reasons[] = 'Operative proxy rules have not been independently verified for this election.';
        }

        $snapshot = DB::table('governance_election_source_snapshots')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->orderByDesc('version')->first();
        if (!$snapshot) {
            $reasons[] = 'An election source snapshot is not available.';
        } else {
            // Technical source reconciliation is not legal electorate approval.
            // Current snapshots intentionally remain blocked_unverified.
            if ($snapshot->electorate_state !== 'verified') {
                $reasons[] = 'The election electorate is blocked pending authoritative register and voting-rights verification.';
            }
            $reconciliation = DB::table('governance_election_source_snapshot_reconciliations')
                ->where('tenant_id', $tenantId)->where('snapshot_id', $snapshot->id)
                ->orderByDesc('id')->first();
            if (!$reconciliation
                || $reconciliation->result !== 'matched'
                || !hash_equals((string) $snapshot->source_digest, (string) $reconciliation->observed_source_digest)
                || (int) $snapshot->prepared_by === (int) ($reconciliation->reconciled_by ?? 0)) {
                $reasons[] = 'The latest source snapshot has not passed independent digest reconciliation.';
            }
            $holderExists = DB::table('governance_election_source_snapshot_holders')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('snapshot_id', $snapshot->id)
                ->where('shareholder_id', $authorization->shareholder_id)->exists();
            if (!$holderExists) {
                $reasons[] = 'The principal is not present in the election source snapshot.';
            }
        }

        if ($authorization->status !== 'approved') {
            $reasons[] = 'The written proxy appointment is not independently approved.';
        }
        if (($authorization->appointment_scope_type ?? null) !== 'election'
            || (int) ($authorization->appointment_scope_id ?? 0) !== $electionId) {
            $reasons[] = 'The written appointment does not identify this specific election.';
        }
        $approvalEvent = DB::table('governance_proxy_events')
            ->where('tenant_id', $tenantId)->where('authorization_id', $authorizationId)
            ->where('event_type', 'decision.approved')->orderByDesc('id')->first();
        $approvalActor = (int) ($approvalEvent->actor_id ?? 0);
        $independentActors = array_filter([
            (int) ($authorization->submitted_by ?? 0),
            (int) ($authorization->identity_verified_by ?? 0),
            (int) ($authorization->document_verified_by ?? 0),
            (int) ($authorization->reviewed_by ?? 0),
        ]);
        if (!$approvalEvent || $approvalActor < 1 || in_array($approvalActor, $independentActors, true)) {
            $reasons[] = 'The recorded approval actor is missing or is not independent of the submitter, verifiers and reviewer.';
        }
        if ($authorization->identity_verification_status !== 'verified'
            || $authorization->document_verification_status !== 'verified') {
            $reasons[] = 'Proxy identity and signed appointment evidence must both be verified.';
        }
        $activities = is_array($authorization->permitted_activities)
            ? $authorization->permitted_activities
            : json_decode((string) $authorization->permitted_activities, true);
        if (!is_array($activities) || !in_array('vote', $activities, true)) {
            $reasons[] = 'The written appointment does not explicitly authorize voting.';
        }
        if (empty($election->scheduled_start_at)) {
            $reasons[] = 'The election voting date is not scheduled, so appointment effectiveness cannot be evaluated.';
        } else {
            $electionDate = substr((string) $election->scheduled_start_at, 0, 10);
            if ((string) $authorization->effective_from > $electionDate
                || ($authorization->effective_until !== null && (string) $authorization->effective_until < $electionDate)) {
                $reasons[] = 'The written appointment is not effective on the scheduled election date.';
            }
        }

        $existingClaim = DB::table('governance_election_entitlement_claims')
            ->where('tenant_id', $tenantId)->where('election_id', $electionId)
            ->where('shareholder_id', $authorization->shareholder_id)
            ->where('status', '!=', 'revoked')->first();
        $hasChannelConflict = $existingClaim !== null;
        if ($hasChannelConflict) {
            $reasons[] = 'This shareholder already has an active entitlement claim on another voting channel or proxy assignment.';
        }

        return [
            'eligible' => $reasons === [],
            'status' => $hasChannelConflict ? 'conflict' : ($reasons === [] ? 'eligible' : 'blocked'),
            'conflict' => $hasChannelConflict,
            'existing_claim' => $existingClaim ? [
                'claim_id' => (int) $existingClaim->id,
                'channel' => (string) $existingClaim->channel,
                'status' => (string) $existingClaim->status,
            ] : null,
            'tenant_id' => $tenantId,
            'election_id' => $electionId,
            'shareholder_id' => (int) $authorization->shareholder_id,
            'proxy_authorization_id' => $authorizationId,
            'source_snapshot_id' => $snapshot->id ?? null,
            'reasons' => array_values(array_unique($reasons)),
            'ballot_activation' => $reasons === [] ? 'disabled_ballot_subsystem_not_implemented' : 'disabled_pending_legal_evidence',
        ];
    }

    /**
     * Reserve the single election/shareholder entitlement for the proxy
     * channel. The unique key is shared by personal, proxy and physical
     * channels so concurrent claims cannot be double-assigned.
     */
    public function reserveProxy(int $tenantId, int $electionId, int $authorizationId, int $actorId): array
    {
        return DB::transaction(function () use ($tenantId, $electionId, $authorizationId, $actorId): array {
            // Lock order is authorization -> election -> claim. Revocation uses
            // the same order so reserve/revoke cannot deadlock through inverse locks.
            $authorization = DB::table('governance_proxy_authorizations')
                ->where('tenant_id', $tenantId)->where('id', $authorizationId)
                ->whereNull('deleted_at')->lockForUpdate()->first();
            if (!$authorization) {
                throw new NotFoundHttpException('Proxy authorization was not found in this tenant.');
            }
            $election = DB::table('governance_elections')
                ->where('tenant_id', $tenantId)->where('id', $electionId)
                ->lockForUpdate()->first();
            if (!$election) {
                throw new NotFoundHttpException('Election was not found in this tenant.');
            }

            $evaluation = $this->evaluateProxyEligibility($tenantId, $electionId, $authorizationId);
            if (!$evaluation['eligible']) {
                return $evaluation;
            }

            $existing = DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('shareholder_id', $authorization->shareholder_id)
                ->lockForUpdate()->first();

            $values = [
                'channel' => 'proxy',
                'proxy_authorization_id' => $authorizationId,
                'source_snapshot_id' => $evaluation['source_snapshot_id'],
                'status' => 'reserved',
                'reserved_by' => $actorId,
                'reserved_at' => now(),
                'consumed_by' => null,
                'consumed_at' => null,
                'revoked_by' => null,
                'revoked_at' => null,
                'revocation_reason' => null,
                'updated_at' => now(),
            ];

            if ($existing && $existing->status !== 'revoked') {
                throw new ConflictHttpException('The shareholder already has a reserved or consumed entitlement for this election.');
            }

            if ($existing) {
                DB::table('governance_election_entitlement_claims')
                    ->where('tenant_id', $tenantId)->where('id', $existing->id)->update($values);
                $claimId = (int) $existing->id;
                $this->recordClaimEvent($tenantId, $electionId, $claimId, $actorId, 'reactivated', 'revoked', 'reserved', null);
            } else {
                try {
                    $claimId = (int) DB::table('governance_election_entitlement_claims')->insertGetId(array_merge($values, [
                        'tenant_id' => $tenantId,
                        'election_id' => $electionId,
                        'shareholder_id' => (int) $authorization->shareholder_id,
                        'created_at' => now(),
                    ]));
                } catch (QueryException $exception) {
                    throw new ConflictHttpException('A concurrent personal, proxy or physical entitlement claim already exists.');
                }
            }

            $this->recordClaimEvent(
                $tenantId,
                $electionId,
                $claimId,
                $actorId,
                'reserved',
                $existing && $existing->status === 'revoked' ? 'revoked' : null,
                'reserved',
                null,
            );
            DB::table('governance_proxy_events')->insert([
                'tenant_id' => $tenantId,
                'authorization_id' => $authorizationId,
                'actor_id' => $actorId,
                'event_type' => 'election.entitlement.reserved',
                'from_status' => $existing && $existing->status === 'revoked' ? 'revoked' : null,
                'to_status' => 'reserved',
                'payload' => json_encode(['election_id' => $electionId, 'claim_id' => $claimId], JSON_THROW_ON_ERROR),
                'occurred_at' => now(),
            ]);

            return [
                'eligible' => true,
                'status' => 'reserved',
                'claim_id' => $claimId,
                'election_id' => $electionId,
                'shareholder_id' => (int) $authorization->shareholder_id,
                'channel' => 'proxy',
                'ballot_activation' => 'disabled_ballot_subsystem_not_implemented',
            ];
        }, 3);
    }

    /**
     * Reserve the same one-per-shareholder election claim for an in-person
     * or physical channel. Ballot issuance remains a separate subsystem.
     */
    public function reserveNonProxyChannel(
        int $tenantId,
        int $electionId,
        int $shareholderId,
        string $channel,
        int $actorId
    ): array {
        if (!in_array($channel, ['personal', 'physical'], true)) {
            throw new \InvalidArgumentException('Only personal or physical non-proxy channels are accepted.');
        }

        return DB::transaction(function () use ($tenantId, $electionId, $shareholderId, $channel, $actorId): array {
            $election = DB::table('governance_elections')
                ->where('tenant_id', $tenantId)->where('id', $electionId)
                ->lockForUpdate()->first();
            if (!$election) {
                throw new NotFoundHttpException('Election was not found in this tenant.');
            }

            $reasons = [];
            $authorityVerified = DB::table('governance_election_authority_evidence')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('id', $election->authority_evidence_id ?? 0)
                ->where('document_id', $election->authority_document_id ?? 0)
                ->where('content_sha256', $election->authority_evidence_digest ?? '')
                ->where('status', 'verified')
                ->where('verified_by', $election->authority_verified_by ?? 0)
                ->whereNotNull('reviewed_by')->whereNotNull('reviewed_at')
                ->whereNotNull('review_reason')
                ->whereColumn('recorded_by', '!=', 'reviewed_by')
                ->whereColumn('recorded_by', '!=', 'verified_by')
                ->whereNotNull('verified_at')->exists();
            if (!in_array($election->status, ['authorized', 'scheduled'], true)
                || !$authorityVerified
                || empty($election->authority_verified_at)
                || empty($election->rule_set_version)
                || empty($election->rule_set_digest)
                || empty($election->scheduled_start_at)) {
                $reasons[] = 'Election authority, versioned rules and scheduled voting date are not verified and active.';
            }
            $snapshot = DB::table('governance_election_source_snapshots')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->orderByDesc('version')->first();
            if (!$snapshot || $snapshot->electorate_state !== 'verified') {
                $reasons[] = 'The electorate is not verified; no voting channel may reserve an entitlement.';
            } else {
                $reconciliation = DB::table('governance_election_source_snapshot_reconciliations')
                    ->where('tenant_id', $tenantId)->where('snapshot_id', $snapshot->id)
                    ->orderByDesc('id')->first();
                if (!$reconciliation || $reconciliation->result !== 'matched'
                    || !hash_equals((string) $snapshot->source_digest, (string) $reconciliation->observed_source_digest)
                    || (int) $snapshot->prepared_by === (int) ($reconciliation->reconciled_by ?? 0)) {
                    $reasons[] = 'The latest source snapshot has not passed independent reconciliation.';
                }
                if (!DB::table('governance_election_source_snapshot_holders')
                    ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                    ->where('snapshot_id', $snapshot->id)->where('shareholder_id', $shareholderId)->exists()) {
                    $reasons[] = 'The shareholder is not present in the verified election source snapshot.';
                }
            }

            $existing = DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenantId)->where('election_id', $electionId)
                ->where('shareholder_id', $shareholderId)->lockForUpdate()->first();
            $hasChannelConflict = $existing !== null && $existing->status !== 'revoked';
            if ($hasChannelConflict) {
                $reasons[] = 'The shareholder already has an active entitlement claim on another channel.';
            }
            if ($reasons !== []) {
                return [
                    'eligible' => false,
                    'status' => $hasChannelConflict ? 'conflict' : 'blocked',
                    'conflict' => $hasChannelConflict,
                    'existing_claim' => $hasChannelConflict ? [
                        'claim_id' => (int) $existing->id,
                        'channel' => (string) $existing->channel,
                        'status' => (string) $existing->status,
                    ] : null,
                    'election_id' => $electionId,
                    'shareholder_id' => $shareholderId,
                    'channel' => $channel,
                    'reasons' => array_values(array_unique($reasons)),
                    'ballot_activation' => 'disabled_pending_legal_evidence',
                ];
            }

            $claimValues = [
                'channel' => $channel,
                'proxy_authorization_id' => null,
                'source_snapshot_id' => $snapshot->id,
                'status' => 'reserved',
                'reserved_by' => $actorId,
                'reserved_at' => now(),
                'consumed_at' => null,
                'revoked_by' => null,
                'revoked_at' => null,
                'revocation_reason' => null,
                'updated_at' => now(),
            ];
            if ($existing) {
                DB::table('governance_election_entitlement_claims')
                    ->where('tenant_id', $tenantId)->where('id', $existing->id)->update($claimValues);
                $claimId = (int) $existing->id;
                $this->recordClaimEvent($tenantId, $electionId, $claimId, $actorId, 'reactivated', 'revoked', 'reserved', null);
            } else {
                try {
                    $claimId = (int) DB::table('governance_election_entitlement_claims')->insertGetId(array_merge($claimValues, [
                        'tenant_id' => $tenantId,
                        'election_id' => $electionId,
                        'shareholder_id' => $shareholderId,
                        'created_at' => now(),
                    ]));
                } catch (QueryException $exception) {
                    throw new ConflictHttpException('A concurrent personal, proxy or physical entitlement claim already exists.');
                }
            }

            $this->recordClaimEvent(
                $tenantId,
                $electionId,
                $claimId,
                $actorId,
                'reserved',
                $existing && $existing->status === 'revoked' ? 'revoked' : null,
                'reserved',
                null,
            );

            return [
                'eligible' => true,
                'status' => 'reserved',
                'claim_id' => $claimId,
                'election_id' => $electionId,
                'shareholder_id' => $shareholderId,
                'channel' => $channel,
                'ballot_activation' => 'disabled_ballot_subsystem_not_implemented',
            ];
        }, 3);
    }

    /**
     * Mark a reservation consumed from the identity-side ledger. The caller
     * must perform any ballot issuance separately and must never attach choice.
     */
    public function consumeClaim(int $tenantId, int $claimId, int $actorId): object
    {
        return DB::transaction(function () use ($tenantId, $claimId, $actorId): object {
            $preview = DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenantId)->where('id', $claimId)->first();
            if (!$preview) {
                throw new NotFoundHttpException('Election entitlement claim was not found in this tenant.');
            }

            // Proxy claim consumption follows authorization -> election -> claim
            // lock ordering, matching reservation and revocation.
            if ($preview->channel === 'proxy' && $preview->proxy_authorization_id !== null) {
                $authorization = DB::table('governance_proxy_authorizations')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $preview->proxy_authorization_id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()->first();
                if (!$authorization || $authorization->status !== 'approved'
                    || (int) $authorization->shareholder_id !== (int) $preview->shareholder_id
                    || ($authorization->appointment_scope_type ?? null) !== 'election'
                    || (int) ($authorization->appointment_scope_id ?? 0) !== (int) $preview->election_id
                    || ($authorization->identity_verification_status ?? null) !== 'verified'
                    || ($authorization->document_verification_status ?? null) !== 'verified') {
                    throw new ConflictHttpException('The proxy appointment is not independently verified, approved and active for this shareholder election.');
                }
                $activities = is_array($authorization->permitted_activities)
                    ? $authorization->permitted_activities
                    : json_decode((string) $authorization->permitted_activities, true);
                if (!is_array($activities) || !in_array('vote', $activities, true)) {
                    throw new ConflictHttpException('The proxy appointment does not explicitly authorize voting.');
                }
                $electionDate = DB::table('governance_elections')
                    ->where('tenant_id', $tenantId)->where('id', $preview->election_id)
                    ->lockForUpdate()->value('scheduled_start_at');
                if (!$electionDate
                    || (string) $authorization->effective_from > substr((string) $electionDate, 0, 10)
                    || ($authorization->effective_until !== null
                        && (string) $authorization->effective_until < substr((string) $electionDate, 0, 10))) {
                    throw new ConflictHttpException('The proxy appointment is not effective on the election date.');
                }
            } else {
                $electionExists = DB::table('governance_elections')
                    ->where('tenant_id', $tenantId)->where('id', $preview->election_id)
                    ->lockForUpdate()->exists();
                if (!$electionExists) {
                    throw new NotFoundHttpException('Election was not found in this tenant.');
                }
            }

            $claim = DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenantId)->where('id', $claimId)
                ->lockForUpdate()->first();
            if (!$claim || $claim->status !== 'reserved') {
                throw new ConflictHttpException('Only an unused reserved entitlement can be consumed.');
            }
            if ((string) $claim->channel !== (string) $preview->channel
                || (int) ($claim->proxy_authorization_id ?? 0) !== (int) ($preview->proxy_authorization_id ?? 0)) {
                // A revoked claim may be reactivated on a different channel.
                // Do not consume a row whose channel changed after the initial
                // read; reload so the correct authority lock can be acquired.
                throw new ConflictHttpException('The entitlement channel changed concurrently; reload before consuming it.');
            }

            $updated = DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenantId)->where('id', $claimId)
                ->where('status', 'reserved')->update([
                    'status' => 'consumed',
                    'consumed_by' => $actorId,
                    'consumed_at' => now(),
                    'updated_at' => now(),
                ]);
            if ($updated !== 1) {
                throw new ConflictHttpException('The entitlement changed concurrently and can no longer be consumed.');
            }
            $this->recordClaimEvent($tenantId, (int) $claim->election_id, $claimId, $actorId, 'consumed', 'reserved', 'consumed', null);

            if ($claim->channel === 'proxy' && $claim->proxy_authorization_id !== null) {
                DB::table('governance_proxy_events')->insert([
                    'tenant_id' => $tenantId,
                    'authorization_id' => $claim->proxy_authorization_id,
                    'actor_id' => $actorId,
                    'event_type' => 'election.entitlement.consumed',
                    'from_status' => 'reserved',
                    'to_status' => 'consumed',
                    'payload' => json_encode(['election_id' => (int) $claim->election_id, 'claim_id' => $claimId], JSON_THROW_ON_ERROR),
                    'occurred_at' => now(),
                ]);
            }

            return DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenantId)->where('id', $claimId)->first();
        }, 3);
    }


    /**
     * Append-only entitlement evidence. The claim row is the current state;
     * this event stream preserves each reservation, consumption and revocation.
     */
    private function recordClaimEvent(
        int $tenantId,
        int $electionId,
        int $claimId,
        int $actorId,
        string $eventType,
        ?string $fromStatus,
        ?string $toStatus,
        ?string $reason,
    ): void {
        DB::table('governance_election_entitlement_claim_events')->insert([
            'tenant_id' => $tenantId,
            'election_id' => $electionId,
            'claim_id' => $claimId,
            'actor_id' => $actorId,
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'reason' => $reason,
            'occurred_at' => now(),
        ]);
    }

    /** Revoke only an unused reservation; consumed records remain immutable evidence. */
    public function revokeUnusedProxyEntitlements(int $tenantId, int $authorizationId, int $actorId, string $reason): int
    {
        // Match reserveProxy lock ordering: authorization is already locked
        // by the caller, then lock affected elections in ascending order, then claims.
        $electionIds = DB::table('governance_election_entitlement_claims')
            ->where('tenant_id', $tenantId)
            ->where('proxy_authorization_id', $authorizationId)
            ->where('channel', 'proxy')->where('status', 'reserved')
            ->orderBy('election_id')->pluck('election_id')->unique()->values();
        if ($electionIds->isNotEmpty()) {
            DB::table('governance_elections')->where('tenant_id', $tenantId)
                ->whereIn('id', $electionIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
        $claims = DB::table('governance_election_entitlement_claims')
            ->where('tenant_id', $tenantId)
            ->where('proxy_authorization_id', $authorizationId)
            ->where('channel', 'proxy')->where('status', 'reserved')
            ->orderBy('election_id')->orderBy('id')
            ->lockForUpdate()->get(['id', 'election_id']);

        foreach ($claims as $claim) {
            DB::table('governance_election_entitlement_claims')
                ->where('tenant_id', $tenantId)->where('id', $claim->id)
                ->where('status', 'reserved')->update([
                    'status' => 'revoked',
                    'revoked_by' => $actorId,
                    'revoked_at' => now(),
                    'revocation_reason' => $reason,
                    'updated_at' => now(),
                ]);
            $this->recordClaimEvent($tenantId, (int) $claim->election_id, (int) $claim->id, $actorId, 'revoked', 'reserved', 'revoked', $reason);
            DB::table('governance_proxy_events')->insert([
                'tenant_id' => $tenantId,
                'authorization_id' => $authorizationId,
                'actor_id' => $actorId,
                'event_type' => 'election.entitlement.revoked',
                'from_status' => 'reserved',
                'to_status' => 'revoked',
                'payload' => json_encode(['election_id' => (int) $claim->election_id, 'claim_id' => (int) $claim->id, 'reason' => $reason], JSON_THROW_ON_ERROR),
                'occurred_at' => now(),
            ]);
        }

        return $claims->count();
    }
}
