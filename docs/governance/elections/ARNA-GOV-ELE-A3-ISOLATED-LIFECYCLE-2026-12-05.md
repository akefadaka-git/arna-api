# ARNA Election Lifecycle — Isolated A3 Implementation Contract

- Date: 2026-12-05
- Phase: A3 implementation on an isolated branch
- Baseline: proxy repair API SHA `673ee425922e90c79c26a6f22a05b76e577ddcdd`
- Branch: `feat/a3-isolated-election-lifecycle-2026-12-05`
- Status: implementation scope authorized; synthetic acceptance only; production activation prohibited

## 1. Isolation and preservation

This work is separate from proxy repair PR #277 and App PR #169. Neither PR nor its branch may be modified, merged, closed, or retargeted by this work. The new branch is based on the exact verified proxy API SHA. No production database, Plesk deployment, live election, real shareholder register, live ballot, or external voting provider may be used.

The App work uses a separate branch based on verified App SHA `7cb058728662862563ba08e12c3eae0140561ac1`.

## 2. Canonical integration

Reuse, do not duplicate:
- `governance_elections` and `GovernanceElectionLifecycleService`;
- immutable election source snapshots and independent reconciliation;
- authority evidence, committee membership, conflict/recusal and RBAC;
- shareholder and holding records as read-only source systems;
- proxy authorizations and the single-channel entitlement ledger;
- central audit, Files, and notification services.

Do not create a second election aggregate, shareholder register, identity system, or parallel proxy engine.

## 3. Synthetic election lifecycle

Implement a test-only election fixture lifecycle that exercises:
1. draft setup and versioned ruleset binding;
2. authority evidence and independent authorization gates;
3. scheduled election window and freeze of a synthetic electorate snapshot;
4. synthetic candidate/nomination review and final candidate slate;
5. voter/representative eligibility and one-time entitlement reservation;
6. issuance of opaque, one-time ballot credentials;
7. anonymous ballot submission and duplicate/replay rejection;
8. physical-channel issue/return/custody records in a separate identity-side ledger;
9. teller dual-control tally, spoiled/unused accounting and reconciliation;
10. recount request, independent recount, result approval and certification;
11. publication of approved aggregate results and immutable audit history.

A test fixture must use clearly synthetic tenant, election, shareholder, candidate and user identifiers. Synthetic data must be impossible to confuse with production data.

## 4. Secret-ballot boundary

The identity/eligibility side may know that a synthetic entitlement was issued or consumed. The ballot side may know the anonymous ballot credential and marked choice. No ordinary application row, log, event, export, analytics record or receipt may join voter/shareholder/proxy identity to marked choice.

Use a one-way, high-entropy, one-time credential; store only a verifier/hash in the eligibility boundary. The ballot store accepts only a credential proof and ballot payload, and stores no principal, shareholder, proxy, user, entitlement, IP, session, or request-correlation identifier. Avoid request-body logging and ensure tracing cannot bridge the two domains. A receipt proves participation only, never selection.

Do not claim cryptographic anonymity merely from database table separation. Document the threat model, key custody, operational metadata leakage, timing correlation, backups, exports, and administrator collusion risks. Any cryptographic mixnet, blind-signature or threshold-key claim requires implementation and independent cryptographic review before it can be asserted.

## 5. Fail-closed activation gates

Ballot issuance/casting remains disabled unless all required checks pass:
- tenant and election identity match;
- election lifecycle is in the exact permitted state and version;
- authority and operative rule-set evidence are verified and bound;
- electorate snapshot is immutable, reconciled, and accepted;
- vote weight is derived from reconciled snapshot and approved rules;
- candidate slate is final and approved;
- proxy mandate explicitly authorizes voting and is approved, effective, unrevoked and election-scoped;
- a single channel wins the race-safe entitlement uniqueness constraint;
- actor has the operation-specific permission and no unresolved recusal/conflict;
- election window and all adopted rule constraints pass.

Unknown law, missing corporate disposition, unverified source data, or unresolved rules block activation. No legal deadline, vote cap, quorum, threshold, share-class rule, tie-break, or proxy limit may be invented.

## 6. Required security invariants

- Tenant-scoped reads and writes, including every nested identifier.
- Optimistic election version checks and row locking for state-changing operations.
- Unique/idempotent entitlement issuance and consumption across personal, proxy and physical channels.
- One-time credential issuance, replay resistance, duplicate ballot rejection and atomic state transitions.
- No partial writes on failure; transactional outbox for post-commit notifications.
- Append-only event evidence; no mutable replacement of prior tally/recount/certification records.
- Dual control and actor separation for tally, reconciliation, recount and certification.
- Explicit spoiled, unused, challenged and quarantined ballot accounting.
- No candidate choice in identity-side records; no identity in ballot-side records.
- Safe, redacted application logs and error telemetry.

## 7. Test acceptance

Required synthetic tests include:
- complete lifecycle happy path;
- blocked authority, rule-set, snapshot, reconciliation, candidate and proxy conditions;
- cross-tenant IDOR and role/permission denial;
- stale-version, race, duplicate, replay and idempotency tests;
- identity/choice non-join checks across DB, events, logs, exports and receipts;
- proxy/personal/physical channel concurrency with exactly one entitlement consumption;
- teller separation, recount, discrepancy, certification and publication gates;
- clean-install MySQL migration and seeder execution;
- API contract and browser E2E against the synthetic fixture;
- exact-SHA workflow verification for every implementation commit.

## 8. Non-goals and release boundary

This A3 work does not authorize real election operation, production ballot activation, legal adoption, live voter import, production migration, deployment, merge, or external service spending. Synthetic test success demonstrates software behavior only; it does not establish legal validity, operational security, or production readiness.

## 9. Open legal/corporate decisions

The following remain explicit blockers for any real election: operative Memorandum/Articles and amendments; qualified interpretation of election/proxy provisions; record date; share-class rights and vote weighting; quorum and thresholds; seat allocation; candidate qualification rules; proxy form/deposit/deadline/caps; physical custody requirements; dispute, recount and tie rules; electronic voting authorization; competent approvers and independent certifiers.
