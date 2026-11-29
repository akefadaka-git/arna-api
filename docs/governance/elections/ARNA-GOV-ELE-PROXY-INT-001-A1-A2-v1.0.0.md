# ARNA Governance — Proxy / Election Integration Contract (A1–A2)

- **Document ID:** ARNA-GOV-ELE-PROXY-INT-001
- **Version:** 1.0.0
- **Phase:** A1 contract baseline + A2 source reconciliation
- **Date:** 2026-11-29
- **Status:** Prepared for owner disposition; no ballot implementation authorization
- **Parent specification:** `ARNA-GOV-ELE-SPEC-001-BOARD-ELECTION-SYSTEM-v1.0.0`
- **Canonical implementation boundary:** Existing Governance election lifecycle and Shareholder source-snapshot infrastructure

> This contract is an architecture and acceptance baseline. It is not a legal opinion, adopted election rule, General Assembly resolution, approval to conduct an election, approval of electronic voting, or authorization for A3 ballot implementation. Existing authority and voting-policy gaps remain fail-closed.

## 1. Objective

Integrate approved shareholder proxy authority with the existing ARNA Governance election infrastructure without creating a second election aggregate, a second shareholder register, a parallel identity system, or a proxy-specific voting engine.

The integration must preserve:
- the existing `governance_elections` aggregate and versioned lifecycle transition ledger;
- the immutable election-specific Shareholder source snapshot and its reconciliation history;
- the existing `governance_proxy_authorizations` lifecycle and audit events;
- tenant-scoped RBAC, authority evidence, committee conflict/recusal controls, Files, Notifications and audit services;
- secret-ballot separation: eligibility and proxy identity must not be joined to marked choices in ordinary application records.

## 2. A1 — Functional contract

### 2.1 Canonical ownership

| Concern | System of record | Contract |
|---|---|---|
| Election identity, scope, lifecycle, schedule and version | `governance_elections` | Reuse; do not create another election table or state machine |
| Election transitions and reasons/evidence | `governance_election_lifecycle_transitions` | Reuse versioned transitions and evidence references |
| Election authority and rule-set evidence | Existing election authority-evidence service and verified authority snapshot | Reuse; reject unverified or mismatched authority |
| Shareholder identity and holdings | Shareholder domain | Read canonical source; do not copy or mutate the statutory register |
| Election-date electorate and share-weight basis | `governance_election_source_snapshots` and child holder/holding/entry manifests | Reuse immutable snapshot and reconciliation; unresolved electorate stays blocked |
| Proxy mandate and applicant evidence | `governance_proxy_authorizations`, `governance_proxy_documents`, `governance_proxy_events` | Reuse approved, effective, non-revoked authority |
| General Assembly attendance assignment | `governance_meeting_proxies` linked by `authorization_id` | Attendance only; not proof of election voting entitlement |
| Ballot issuance, casting, tally and certification | No implemented canonical subsystem found in A2 | Separate future design and explicit A3 authorization required |

### 2.2 Election-specific proxy eligibility

A future election integration may recognize a proxy only when all checks pass:
1. The election belongs to the resolved tenant and is in a lifecycle state that permits the requested election operation.
2. The election has verified authority evidence and a versioned, approved rule-set snapshot.
3. The election's immutable shareholder source snapshot is captured and reconciled to an acceptable state; a blocked/unverified electorate cannot issue or consume voting entitlement.
4. The shareholder appears in that election's frozen electorate snapshot and has an eligible, non-zero entitlement under the approved share-class and voting-cap rules.
5. The proxy authorization belongs to the same tenant and shareholder, is `approved`, and is effective at the election's legally approved record/meeting/voting time.
6. It has not been suspended, revoked, expired, superseded or consumed for that election.
7. The authorization explicitly permits the requested activity. `attend_meeting` does not imply `vote`; a voting grant must be explicit and supported by the applicable operative rule and approved election rule set.
8. Any legally required form, signature, deposit/deadline, representative identity and scope checks have verified evidence. No deadline, proxy cap or form rule is inferred by software.
9. The same shareholder entitlement cannot be exercised both personally and by proxy, or more than once across permitted channels.

A proxy valid for General Assembly attendance is not automatically an election voting proxy. An attendance assignment is not an entitlement reservation, ballot issue, vote, or count.

### 2.3 Separation of identity and ballot choice

- Eligibility, shareholder identity, proxy mandate, entitlement weight and channel-consumption state belong in a restricted eligibility/administration boundary.
- Marked ballot choice must not be stored with shareholder ID, proxy ID, user ID, meeting attendance ID, or a reversible entitlement token.
- Any future ballot must use an opaque, one-time ballot credential separated from identity and independently controlled ballot material.
- Participation receipts may prove that an entitlement was exercised but must not disclose a candidate choice.
- Physical ballot custody and counting controls are in scope for the election design; electronic secret-ballot activation remains disabled pending separate legal, Owner and security approval.

### 2.4 Vote weight and channels

The existing election aggregate declares `electorate_basis=shareholders_on_record_date`, `vote_weight_basis=eligible_shares`, and `ballot_secrecy=secret`. These are architecture defaults, not proof of a particular election's legal entitlement calculation. Future voting must use the reconciled election source snapshot and an approved versioned rule set. It must not assume one-person-one-vote.

Physical and proxy channels must share a single election-specific entitlement-consumption invariant. Electronic voting is out of scope and disabled by default until the separate approval gate is met.

## 3. A2 — Repository reconciliation

### 3.1 Verified existing infrastructure

| Existing source | A2 finding | Integration disposition |
|---|---|---|
| `GovernanceElection` / `governance_elections` | Tenant-scoped election aggregate; status, authority/rule evidence references and digests, timezone/schedule, version | Canonical parent |
| `GovernanceElectionLifecycleService` | Version-checked transitions; reason and durable evidence required; authority evidence checked before authorization | Reuse; do not duplicate lifecycle |
| `governance_election_lifecycle_transitions` | Ordered, versioned transition ledger | Canonical lifecycle audit |
| `GovernanceElectionSourceSnapshotController` and snapshot service/models | Election-scoped immutable shareholder, holding and source-entry manifests; source and manifest digests; reconciliation rows; database immutability triggers | Canonical election electorate input |
| Election authority/committee services | Published source-document verification, distinct evidence review/verification, committee appointments, conflicts and recusal controls | Reuse for authority and committee operations |
| Election candidate-intake routes/services | Existing nomination windows, submissions, candidate evidence and human eligibility decisions | Reuse; unrelated to proxy ballot casting |
| `governance_proxy_authorizations` | Tenant/shareholder-bound proxy mandate with scope, permitted activities, effective dates, identity/document verification, review and decision state | Canonical mandate |
| `governance_proxy_documents` / `governance_proxy_events` | Applicant evidence metadata and lifecycle event history | Reuse; preserve private evidence controls |
| `governance_meeting_proxies` | Meeting-level attendance/representation assignment with nullable `authorization_id` link | Attendance bridge only |

### 3.2 Missing implementation (not inferred from specification)

A2 repository search and route/schema reconciliation did not identify implemented canonical:
- election-specific proxy-to-election entitlement binding;
- one-time entitlement reservation/consumption shared across in-person and proxy channels;
- ballot issue/credential registry;
- secret ballot storage and cast operation;
- physical ballot box/custody and station ledger;
- teller tally, reconciliation, recount, result and certification aggregates or APIs.

The Board Election specification lists some of these as proposed logical entities. That list is not evidence that tables, routes or services exist. No parallel table or API is added by this A1/A2 document.

### 3.3 Existing proxy branch boundary

The Proxy A3 branch implements the shareholder mandate lifecycle, applicant evidence, identity/document verification, independent review/decision, expiry, audit/notifications, General Assembly meeting assignment and attendance authorization. It does not implement election ballot issue or vote casting. The current `governance_meeting_proxies` assignment is not silently promoted into an election voting entitlement.

## 4. Proposed integration boundary for a separately authorized A3

The future A3 design should extend existing Governance services and aggregates, not create another election subsystem. Before implementation it must settle:
- the authoritative election-to-meeting relationship and whether a proxy mandate is bound to an election, a meeting, or both;
- the source and legal meaning of record date, effective time, proxy filing/deposit deadline, allowed proxy form, caps, and scope;
- the election-specific binding and atomic entitlement-consumption records, uniqueness constraints and idempotency key;
- channel precedence and conflict resolution when the shareholder appears in person after proxy registration;
- physical ballot issue, ballot secrecy, custody, teller dual control, recount and reconciliation evidence;
- access roles, conflict/recusal restrictions, retention, legal hold, incident response and independent security review.

Candidate service operations (semantic contract only; names and routes are not frozen):
1. Resolve election + tenant + current lifecycle version.
2. Read the accepted immutable source snapshot and resolve shareholder entitlement and weight.
3. Validate proxy mandate and permitted activity against the election's approved rule set.
4. Atomically reserve/consume the single entitlement for the selected channel, with race-safe duplicate prevention.
5. Issue a ballot credential without persisting a credential-to-choice link.
6. Record ballot custody/counting/reconciliation through separately authorized controls.

The server must fail closed on stale election versions, blocked electorate snapshots, tenant mismatch, unresolved authority, expired or non-approved mandates, missing `vote` scope, duplicate channel use, or unresolved legal rules.

## 5. Acceptance matrix

### 5.1 Proxy mandate A4 acceptance

| Area | Required test/evidence |
|---|---|
| Tenant and ownership | Applicant can manage only their own shareholder mandate in the active tenant; cross-tenant reads, writes and file attachment fail closed |
| Evidence | Only applicant-owned, tenant-owned private PDF/JPEG/PNG files attach; required signed instrument and representative identity evidence precede submission |
| Identity/document verification | Separate permissions; submitter cannot verify; identity and document verifiers are distinct; per-document result is reflected in aggregate document state |
| Review and decision | Reviewer differs from submitter and both verifiers; review completion requires both verification stages; approver differs from all prior actors |
| Correction | Correction-requested application can be edited and resubmitted; verification and review state reset; submitted/approved records are not applicant-editable |
| Lifecycle | Approve/reject, suspend/revoke, expiry and event history are state-valid, tenant-scoped and concurrency-safe |
| Meeting | Only scheduled General Assembly meetings; effective dates and `attend_meeting` scope enforced; duplicate assignment creates no extra record or event |
| Attendance | Suspended/revoked/expired or ineffective authority cannot authorize attendance; attendance does not imply voting permission |
| Permissions | No implicit grants; each operation checks its dedicated permission and role/tenant context |

### 5.2 Election integration A4 acceptance (future A3 scope)

- Election and snapshot tenant/election identifiers must match; snapshot must be immutable and reconciled.
- Entitlement weight must reconcile to source snapshot and approved rules.
- Proxy authorization must explicitly include voting scope and be valid for the election-specific period.
- Concurrent personal/proxy channel attempts must produce exactly one entitlement consumption.
- No database row, log, export or receipt may expose a voter-to-choice relationship.
- Duplicate, stale, replayed or cross-tenant operations must fail without partial writes.
- Recount, reconciliation and certification must preserve original evidence and require the competent authority.

## 6. Unresolved decisions and blockers

1. Certified operative Memorandum/Articles and amendments, plus qualified Ethiopian legal interpretation of proxy/voting provisions.
2. Current authoritative shareholder register and complete share/transfer evidence; the source snapshot may be technically immutable while electorate correctness remains blocked.
3. Election-specific record date, share-class rights, vote caps, quorum, threshold, seat allocation, tie and recount rules.
4. Proxy form, signing/verification requirements, deposit deadline, scope and proxy count limits.
5. Whether the General Assembly meeting is the election meeting and how the existing meeting aggregate is authoritatively bound to an election.
6. Whether and when any electronic voting channel is legally and institutionally authorized.

No defaults are invented for these decisions. They block election-specific voting acceptance until resolved by competent evidence and authority.

## 7. Phase disposition

- **A1:** Contract baseline prepared from the existing Board Election specification and current proxy lifecycle scope.
- **A2:** Repository source mapping completed for the election aggregate, lifecycle, authority/committee, source snapshot, candidate intake and proxy mandate; ballot/entitlement implementation gap recorded.
- **A3:** Not authorized by this document. Requires a separate approved scope and resolution of the blockers that affect the proposed behavior.
- **A4:** Proxy lifecycle acceptance continues on the existing API/App implementation branches. Election voting acceptance cannot pass until the future voting-domain A3 exists.
- **A5:** Not authorized. No merge, production migration or deployment is implied.

## 8. Evidence references

- Board Election baseline: `docs/governance/elections/ARNA-GOV-ELE-SPEC-001-BOARD-ELECTION-SYSTEM-v1.0.0.md`.
- Election authority/committee integration: `docs/governance/election-authority-committee-integration.md`.
- Election lifecycle aggregate: `GovernanceElection.php`, `GovernanceElectionLifecycleService.php`, and `2026_11_18_100000_create_governance_elections_foundation.php`.
- Immutable source snapshot: `2026_11_27_000001_create_governance_election_source_snapshots.php` and `GovernanceElectionSourceSnapshot.php`.
- Proxy implementation: `GovernanceProxyAuthorizationController.php`, `2026_11_29_120000_create_governance_proxy_authorization_lifecycle.php`, and `GovernanceMeetingAttendanceTest.php`.
- Exact-SHA MySQL clean-install evidence: run [46279313135](https://github.com/akefadaka-git/arna-api/actions/runs/46279313135), checkout SHA `5fe204fe2b3fa2cad67a9a9a8f419af9137098f9`, artifact [15318295310](https://github.com/akefadaka-git/arna-api/actions/runs/46279313135/artifacts/15318295310). This evidence predates the acceptance-test correction commit and must not be represented as verification of a later SHA.
