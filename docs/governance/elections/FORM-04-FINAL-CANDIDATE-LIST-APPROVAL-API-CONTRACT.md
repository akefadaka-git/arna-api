# Form 04 — Final Candidate List Approval: API and governance contract

## Purpose

Persist the Election Committee's final director-candidate list decision as a tenant-scoped, versioned, immutable record with a tamper-evident audit event. This is not a vote tally, election result, ballot operation, or certification.

## Endpoints

- `GET /api/governance/elections/{election}/final-candidate-list-approval`
  - Permission: `governance.election.committee.decide`.
  - Returns `approval`, `latest_version`, and the current server-derived `eligible_candidates` and `excluded_candidates` register snapshots.
- `POST /api/governance/elections/{election}/final-candidate-list-approval`
  - Permission: `governance.election.committee.decide`.
  - Records one authenticated committee member's decision using optimistic `expected_version` concurrency.

## POST contract

Required fields:

- `expected_version`: current Form 04 version, or zero when no record exists.
- `decision`: `approved`, `returned`, or `deferred`.
- `meeting_date`, `minutes_reference`, `resolution_number`.
- `authority_reference`: must exactly match the election's currently verified authority reference.
- `nomination_closure_reference`, `eligibility_reference`, `cases_reference`.
- `candidate_ids`: distinct positive IDs; must exactly equal the complete current server-derived eligible candidate set.
- `attestations`: booleans `eligibility_verified`, `cases_resolved`, `recusals_checked`, `authority_verified`; all must be explicitly true for an `approved` decision.
- `rationale`: reasoned decision text.

## Server-side invariants and controls

1. The source of truth is the existing candidate register and recorded Form 03 eligibility decisions. Form 04 never creates or changes a candidate's eligibility.
2. Inclusion requires both the candidate's current status and latest versioned decision to be `eligible`. The submitted candidate IDs must match the full set exactly; the client cannot omit an eligible candidate or add another candidate.
3. The immutable candidate snapshot stores included and excluded candidate IDs, canonical person identifiers/names, application reference where present, candidate aggregate versions, latest eligibility decision IDs/outcomes/rationales, and decision timestamps. A SHA-256 digest binds the snapshot to the election/rule-set and closed-window versions.
4. The election must remain authorized with verified authority evidence. The nomination window and both objection and appeal windows must be closed and match the election's current rule-set version, digest, and authority reference.
5. Any unresolved objection or appeal blocks final-list recording. Candidate rows, case rows, windows, election and tenant are locked in the transaction so concurrent eligibility, case, or committee-security changes cannot race the snapshot.
6. The actor must have tenant-scoped committee decision permission and an active voting committee appointment tied to the election's verified authority evidence. Canonical Person-to-user identity and active tenant access are revalidated.
7. Existing committee security checks reject candidate self-participation, active recusal, declared conflicts, and inactive or mismatched committee authority. Form 04 additionally rejects a nominator or case filer from approving the affected final list.
8. The decision row and the event appended to the existing per-election hash-chained committee security log commit in one transaction. The service verifies the existing event chain before appending.
9. Every record version is append-only. An `approved` record is immutable and cannot be superseded through this endpoint. `returned` and `deferred` records may be followed by a new version using the current `expected_version`.
10. The persisted actor is the authenticated account supplied by the request. The endpoint does not fabricate other committee members' signatures and does not assume a legal quorum. Any legally required quorum or additional signatories must be verified under the governing instrument.
11. No candidate status or Form 03 decision is mutated by Form 04. No production migration, seeding, election activation, ballot issuance, or public candidate publication is implied.

## Persisted record

Table: `governance_election_final_candidate_list_approvals`

The record stores the tenant/election/version, decision, meeting and source references, candidate IDs, included/excluded register snapshot, snapshot digest, attestations, rationale, authenticated actor, and UTC record timestamp. Approved records cannot be overwritten or deleted in production.

Audit event type: `final_candidate_list.decision.recorded`, appended to `governance_election_committee_security_events` using the existing per-election hash chain.

## Verification

The API feature test covers authenticated persistence, server-side nominator exclusion, read-back, event-chain integrity, and immutability. The exact-SHA PHPUnit, governance authorization, API, MySQL migration and App/API pair workflows are required before PRs can be considered for merge.

No production deployment or migration has been run.
