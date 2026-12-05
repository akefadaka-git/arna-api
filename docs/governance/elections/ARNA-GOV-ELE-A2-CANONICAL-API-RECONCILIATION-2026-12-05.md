# ARNA Election A2 Reconciliation — Canonical API Inventory

Date: 2026-12-05
Phase: A2 read-only reconciliation recorded on isolated A3 branch
Canonical API source inspected: main at 98d534a0b7d6acfbab565742e6bf66f8bc61030d
A3 branch base: verified proxy repair SHA 673ee425922e90c79c26a6f22a05b76e577ddcdd
Scope: identify existing canonical services, migrations, routes, tests and unmerged historical work before any ballot/tally implementation.

## 1. Executive determination

The current API already contains substantial election foundations. Do not create a second election aggregate, duplicate lifecycle, parallel shareholder register, parallel candidate model, or second proxy entitlement ledger.

Canonical ownership is:
- Election aggregate, schedule, authority binding and versioned lifecycle: GovernanceElection and GovernanceElectionLifecycleService.
- Authority instrument evidence/review/verification: GovernanceElectionAuthorityService and File Management.
- Committee appointment, conflict, recusal and security events: current committee appointment/security services and existing committee-security ledger.
- Candidate nomination, consent, declarations, evidence and eligibility decisions: GovernanceElectionCandidateService.
- Technical source reconstruction, immutable snapshots and independent reconciliation: GovernanceElectionShareholderSourceService and GovernanceElectionSourceSnapshotService.
- Single-channel personal/proxy/physical entitlement reservation: GovernanceElectionProxyEntitlementService and governance_election_entitlement_claims.

No ballot credential issuance, anonymous ballot submission, tally, independent recount, certification or result-publication HTTP workflow was found in the current canonical Governance routes inspected at this SHA.

## 2. Historical PR lineage and disposition

### API PR #176 — canonical lifecycle integration
- Status: merged.
- Merge commit: 3fca049c2fb3549d81d4ff57bc4b77776fb86db1.
- Historical head: a7cbc757a1d04c4ae6b9bf114dedf97e2b918fe5.
- Its integration notes establish the lifecycle aggregate and transition ledger as canonical.
- It selectively adapted compatible authority and committee functionality and deliberately did not import duplicate election tables or the older planned/nominating state machine.
- Current source files use the arna_core Governance namespace and are present at the inspected main SHA.

### API PR #161 — earlier authority/committee foundation
- Status: open, unmerged.
- Head: 6401dbe62057e898a0af2daad7f446046f2799f4.
- PR #176 records that compatible functionality was adapted. Do not merge or port the branch wholesale; use current main services and migrations as the integration authority.

### API PR #151 — older election-core integration proposal
- Status: open, unmerged.
- Current PR head: 0a7e0dea279cf1f719db094ceec5df111a1104c0.
- It proposed older election/register/voter/nomination/ballot/tally migrations and services.
- Its own scope explicitly deferred objection/appeal adjudication, independent tally, certification and GA ratification, and states that electronic voting remains disabled.
- Its branch uses historical mases_core paths and an earlier model/state contract. It is not the canonical implementation and must not be merged or transplanted wholesale.
- Any reusable algorithms or tests must be separately reconciled against current main and reviewed for tenant scoping, ledger correctness, permission model, and secret-ballot privacy.

## 3. Current canonical API inventory

### Election lifecycle and authority
- Migration: 2026_11_18_100000_create_governance_elections_foundation.php.
- Canonical tables: governance_elections and governance_election_lifecycle_transitions.
- Model/service/controller: GovernanceElection, GovernanceElectionLifecycleService, GovernanceElectionController.
- Lifecycle actions include authorization, scheduling, suspension/resumption, cancellation and archival with expected aggregate version, reason and evidence.
- Authority evidence is bound to published File Management documents; stored bytes and SHA-256 digest are rechecked. Recorder, reviewer and verifier separation is enforced.
- Committee appointments require an authorized election and canonical verified authority evidence. Appointment/revocation events are transactional with the committee-security ledger.
- Existing committee-security foundation includes administrators, conflicts/recusals and hash-chained security events. Reuse it.

### Candidate and nomination intake
- Migration: 2026_11_18_110000_create_election_candidate_intake.php.
- Canonical entities include nomination windows, candidates, nomination submissions, candidate evidence, candidate decisions, candidate events and declaration events.
- Service/controller: GovernanceElectionCandidateService and GovernanceElectionCandidateController.
- Current API routes cover nomination-window configure/open/close; nomination submit/correct/withdraw; candidate listing; candidate consent; declarations; evidence attachment; and eligibility decision.
- Existing safeguards include explicit-offset schedule values, rule-set version/digest binding, idempotency, active canonical Person and tenant access checks, consent, published evidence, optimistic version checks, committee decision security, and final decision immutability.
- The current candidate model and service are canonical. Do not duplicate them for ballot eligibility or create another nomination workflow.

### Shareholder source and immutable electorate evidence
- Migration: 2026_11_27_000001_create_governance_election_source_snapshots.php.
- Canonical tables include source snapshots, snapshot holders, holdings, source ledger entries and reconciliation records.
- GovernanceElectionShareholderSourceService is a read-only adapter to the canonical Shareholder domain. It reconstructs balances from the full append-only share-holding ledger at an explicit offset-aware record-date instant and validates projections and reversals.
- GovernanceElectionSourceSnapshotService captures versioned source manifests and supports a separate reconciliation action. The preparer cannot reconcile their own snapshot.
- Important boundary: the source service says its preview is technical evidence only; current identity/status fields are not historical proof. Snapshot electorate_state remains blocked_unverified. Technical capture/reconciliation is not legal approval, final register freeze, or voting eligibility.
- Missing authoritative record-date, share-class rights, vote rates/caps, restrictions and corporate approval must remain explicit blockers. Do not invent one-person-one-vote or a default share-to-vote rate.

### Proxy and single-channel entitlement
- Current service: GovernanceElectionProxyEntitlementService.
- Canonical claim ledger: governance_election_entitlement_claims and claim events.
- It evaluates verified proxy authority and reserves a single channel against an election snapshot. It explicitly does not issue ballots, credentials, voting weight or marked-choice records.
- Preserve uniqueness and concurrency protections across personal, proxy and physical channels. A reserved entitlement is not a cast ballot.

## 4. Route reconciliation

Current main Governance routes inspected include:
- Elections: list, create, show and lifecycle transitions.
- Authority evidence: list, record, review and verify.
- Committee: list/appoint/revoke members; administer/revoke committee administrators; declare conflicts; inspect security events.
- Candidate intake: nomination-window configure/open/close; nomination submit/correct/withdraw; candidate list; consent; declarations; evidence; eligibility decision.
- Source snapshots: list, capture, show and reconcile.
- Proxy/entitlement: proxy entitlement list/evaluation/reservation and single-channel entitlement claims.

No current canonical route was found for ballot credential issue, ballot cast, ballot replacement/spoil, ballot box close, tally entry, recount, result certification or publication. Treat these as missing API capabilities, not as existing routes.

## 5. Required next implementation boundaries

Before ballot/tally services:
1. Complete the source snapshot acceptance contract: identify which human authorities may accept a reconciled snapshot, what authoritative evidence is required, and how a legally approved electorate freeze is represented. Keep technical snapshot reconciliation distinct from legal acceptance.
2. Resolve voting weight from verified operative share-class instruments and historical holdings; unresolved values fail closed.
3. Define the entitlement-to-ballot hand-off so the identity/eligibility service cannot persist or observe marked choices.
4. Define anonymous ballot storage, credential issuance, one-time consumption, replay protection, and metadata/logging threat model. Do not claim cryptographic anonymity without the cryptographic protocol and key-custody implementation.
5. Define physical ballot issue/return/custody and teller evidence as a distinct identity-side ledger, reconciled to anonymous ballot totals without linking voter identity to choice.
6. Define dual-control tally, spoiled/unused/challenged accounting, independent recount, discrepancy handling, competent result approval and certification as append-only evidence.
7. Add route, policy, schema, migration, MySQL concurrency, tenant-isolation, privacy/non-join, API contract and end-to-end tests on synthetic fixtures only.

## 6. Explicit non-authorizations

This reconciliation does not authorize merge of PR #277 or #169, merge of historical PR #151/#161, production migration, live shareholder import, real election operation, online voting activation, external service spend, or deployment. The verified proxy PRs remain untouched. All election lifecycle development stays isolated and synthetic.
