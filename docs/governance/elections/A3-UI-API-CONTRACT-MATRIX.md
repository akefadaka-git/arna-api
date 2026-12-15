# A3 Election UI/API Contract Matrix

**Status:** A3 backend contract companion  
**API baseline:** `main` `0a5970f58f99e10e75c1266ddfdbd5b013ad58be`  
**App baseline:** `main` `4f37747bcefd2059d2f1d079c069e5aa4b18cb89`  
**Canonical domain:** `arna_core/src/Domains/Governance/`  
**Route prefix:** `/api/governance` (provider-applied).

This document complements the App's `docs/governance/elections/A3-UI-SPEC-AND-ROUTE-API-MATRIX.md`. The API route file, controllers, services, permission registry and feature tests remain authoritative if this matrix ever differs from executable code.

## 1. Contract principles

- API owns tenant scope, authorization, policy, lifecycle state, evidence, idempotency, optimistic concurrency, audit events and persistence.
- The App must consume current-main paths and response/request DTOs only.
- Route-level permission middleware is recorded where present. Where a route lacks explicit middleware, App integration is blocked until controller/service authorization is inspected and tested; do not invent a permission slug.
- No UI is complete without a matching persisted API capability and exact-SHA tests.
- Do not duplicate the Shareholder ledger in Governance.
- Test-only voting routes must remain isolated to `APP_ENV=testing`.

## 2. Verified route-to-screen matrix

All paths below are relative to `/api/governance`.

| Screen | Method + path | Route permission / enforcement | Controller/service contract | App integration |
|---|---|---|---|---|
| Election register | GET `/elections` | `governance.election.view` | Lifecycle service list; paginator | Existing read client |
| Election create | POST `/elections` | `governance.election.manage` | Required code/scope/type; optional bilingual titles/body id/timezone | Not wired |
| Election detail | GET `/elections/{election}` | `governance.election.view` | Election + lifecycle transition metadata | Existing read client |
| Lifecycle transition | POST `/elections/{election}/transitions` | `governance.election.manage` | Action, expected_version, reason, evidence references; authority/schedule payloads conditional on action | Not wired |
| Authority evidence list/add | GET/POST `/elections/{election}/authority-evidence` | view / manage | Instrument/document reference, SHA-256, review/verification status | Read only in App |
| Authority evidence review | PATCH `/elections/{election}/authority-evidence/{evidence}/review` | `governance.election.authority.review` | Authorized reviewer decision and rationale | Not wired |
| Authority evidence verify | POST `/elections/{election}/authority-evidence/{evidence}/verify` | `governance.election.authority.verify` | Verification decision and evidence | Not wired |
| Committee members | GET/POST `/elections/{election}/committee/members` | committee.view / committee.appoint | Appointment evidence and role; requires verified election authority | Read only in App |
| Committee revoke | PATCH `/elections/{election}/committee/members/{member}/revoke` | `governance.election.committee.revoke` | Evidence/reason-backed revocation | Not wired |
| Committee admin grant/revoke | POST `/elections/{election}/committee/admins`; PATCH `/elections/{election}/committee/admins/{userId}/revoke` | `governance.election.committee.administer` | Election-scoped delegated administration | Not wired |
| Committee conflict | POST `/elections/{election}/committee/conflicts` | `governance.election.committee.conflict.declare` | Conflict declaration and recusal controls | Not wired |
| Committee security events | GET `/elections/{election}/committee/security-events` | `governance.election.committee.audit.view` | Append-only security event stream | Not wired |
| Nomination window read/configure/open/close | GET `/elections/{election}/nomination-window`; POST configure/open/close | GET: `governance.election.view`; POSTs: `governance.election.manage` | Persisted state, timestamps, rule-set version/digest, authority reference, optimistic version and closure reason | GET added in API PR #302; App integrated in App PR #188 |
| Nomination submit/correct/withdraw | POST `/elections/{election}/nominations`; PATCH/PUT `/elections/{election}/nominations/{submission}`; POST `.../{submission}/withdraw` | No route-level permission middleware; service enforces canonical active individual shareholder identity, ownership and lifecycle rules | Canonical Person, idempotency key/payload digest, statement, append-only correction/withdrawal events | Domain feature tests passed at API SHA `f03a084`; App workflow integrated in PR #188; add HTTP mutation tests before broad acceptance |
| Candidate list | GET `/elections/{election}/candidates` | `governance.election.view` | Tenant-scoped candidate aggregate with nomination, evidence and decision relations | App integrated in PR #188 |
| Candidate consent/declarations | POST `/elections/{election}/candidates/{candidate}/consent`; POST `.../declarations` | Direct mode requires authenticated account bound to canonical candidate Person; documented mode requires `governance.election.manage` and published evidence | Consent is single-write; declarations are versioned and append-only snapshots with digest/evidence | App PR #188 implements documented signed-evidence administration path; direct self-service portal and HTTP mutation coverage remain follow-ups |
| Candidate evidence | POST `/elections/{election}/candidates/{candidate}/evidence`; file upload POST `/api/files/upload` | `governance.election.manage` plus FileService `file.upload` | Only published, non-deleted tenant-owned file records can be attached; evidence type is constrained | App uploads through existing Files service then attaches returned file ID in PR #188 |
| Candidate eligibility decision | POST `/elections/{election}/candidates/{candidate}/eligibility-decision` | `governance.election.committee.decide` plus service-level conflict/recusal, nominee-exclusion and evidence checks | expected_version, eligible/ineligible/deferred_unresolved, rationale, evidence IDs, immutable decision event | App integrated in PR #188; domain and committee-security tests included in API CI |
| Source snapshot list/prepare | GET/POST `/elections/{election}/shareholder-source-snapshots` | register.view / register.prepare | Immutable record-date source snapshot | Read only in App |
| Source snapshot detail | GET `/elections/{election}/shareholder-source-snapshots/{snapshot}` | `governance.election.register.view` | Holders, holdings, entries and reconciliation detail | Read only in App |
| Source snapshot reconcile | POST `/elections/{election}/shareholder-source-snapshots/{snapshot}/reconcile` | `governance.election.register.reconcile` | Reconciliation evidence/status | Not wired |
| Proxy entitlement list/eligibility | GET `/elections/{election}/proxy-entitlements`; GET `/elections/{election}/proxy-eligibility` | `governance.election.proxy.view` | Claims and eligibility evaluation | Read only in App |
| Proxy entitlement reserve | POST `/elections/{election}/proxy-entitlements` | `governance.election.proxy.manage` | Reserve proxy representation claim | Not wired |
| Personal/physical entitlement claim | POST `/elections/{election}/entitlement-claims` | `governance.election.entitlement.manage` | Only `personal` or `physical`; proxy is not a third vote | Not wired |
| Blank stock inventory | GET `/elections/{election}/manual-ballots` | `governance.election.ballot.inventory.view` | Serial inventory and custody events | Read only in App |
| Blank stock allocate | POST `/elections/{election}/manual-ballots/allocate` | `governance.election.ballot.inventory.manage` | Allocate unique serials | Not wired |
| Blank stock custody | POST `/elections/{election}/manual-ballots/{ballot}/issue`; POST `.../return`; POST `.../spoil`; POST `.../replace` | `governance.election.ballot.custody.manage` | Append-only custody; verified authority required for issue/replacement | Not wired |
| Synthetic online voting | POST `/test/elections/{election}/online-voting/credentials`; `.../cast`; `.../receipts/verify` | Testing-only registration | Synthetic test controller only | TEST-ONLY; prohibited in production App |

## 3. Missing production API capabilities

No production routes/controllers/services were verified for:
- polling-station management, officer check-in, station opening/closing or incident handling;
- voter identity adjudication, electorate objection/correction, independent statutory register approval/freeze;
- production ballot issuance to a voter, anonymous marked-ballot intake or receipt;
- ballot batch count, witnessed tally, discrepancy resolution or independent second count;
- election complaints, hearings, appeals and dispute resolution;
- preliminary/final result calculation, approval, certification, publication and handover;
- election-specific reporting/export and scheduled announcement delivery.

These screens must remain absent or explicitly unavailable. Do not create visual-only pages that imply these functions exist.

## 4. Security and consistency invariants

1. Tenant scope is resolved server-side; a client-supplied tenant id is not authority.
2. API permissions and service-level policy govern every operation. A frontend route guard is not a security control.
3. Versioned commands include expected version. Stale writes return a conflict and require a refresh/review.
4. Evidence references are validated against the authorized tenant and immutable file digest requirements.
5. Nomination submission idempotency keys are preserved exactly and duplicate submission behavior is tested.
6. Eligibility is an explicit human decision; `deferred_unresolved` is not eligible.
7. A technically reconstructed source snapshot is not statutory approval. `blocked_unverified` remains fail-closed.
8. Proxy representation is mutually exclusive with personal/physical claim; it is not an additional vote.
9. Blank stock custody is not voter issuance or marked-ballot storage.
10. Marked choices must never be persisted with shareholder identity.
11. Production code must not call any `/test/*online-voting*` endpoint.
12. Legal eligibility, quorum, vote weighting, deadlines, tie-breaking and certification rules require approved governing sources; unresolved rules fail closed.

## 5. API work required before UI wiring

| Priority | API verification/implementation | Evidence required |
|---|---|---|
| P0 | Inspect controller/service authorization for nominations, consent and declarations, whose route declarations omit explicit middleware | Authorized/forbidden/cross-tenant feature tests and documented effective permission |
| P0 | Confirm pagination/filter DTOs, response envelopes and field-level privacy for all GET routes | API contract tests and typed App DTO fixtures |
| P1 | Expose candidate detail and event/evidence history if required by the detailed profile UI | Route/controller/service tests |
| P1 | Complete committee conflict/recusal review/clear workflow only where approved policy exists | Policy decision, permission tests, audit tests |
| P1 | Add election reporting/announcement/station contracts only after domain scope and permissions are approved | OpenAPI/contract matrix and feature tests |
| P2 | Design electorate approval and objections as separate legally gated aggregate | Legal rule source, independent review, MySQL concurrency tests |
| P2 | Design production ballot/count/results/certification only after approved legal rules and ballot-secrecy threat model | Security design, data-separation proof, independent security review and full acceptance tests |

## 6. A3 acceptance gate

A feature slice is accepted only when:
- route, controller, service, DTO, permission and tests agree;
- authenticated and cross-tenant access cases are covered;
- validation, idempotency and concurrency behavior are covered;
- API returns persisted state and immutable audit/evidence metadata;
- App uses typed current-main endpoint and exact response schema;
- UI states include success, empty, loading, error, forbidden and conflict;
- Amharic/English and responsive/accessibility behavior are tested;
- exact API and App commit SHAs have passing required GitHub Actions runs.

## 7. Scope boundary

This document is a contract baseline. It does not authorize production migrations, seeding, deployment, election activation, statutory voter-register approval, production voting, count or certification.


## Mandatory A3 functional-delivery gate — no mockups or placeholders

This is a binding implementation requirement, not an aspirational design note.

A screen or workflow MUST NOT be marked implemented, complete, integrated, or ready for acceptance merely because a route, component, static layout, seeded example, hard-coded list, disabled button, or visual demonstration exists.

For each user-visible screen and each action, the implementation PR must provide:

1. **Real data contract:** exact production API method/path, request and response DTO/schema, pagination/filter semantics, and documented error envelope. No guessed endpoints, hard-coded response data, browser-local fake persistence, or test-only API dependencies.
2. **Complete workflow behavior:** all actions advertised by the screen must execute against the API, validate input, submit the correct payload, handle authorization and validation failures, and refresh/reconcile the persisted server state after success. If the workflow is intentionally read-only, label it read-only and do not imply that it completes adjacent write workflows.
3. **Backend enforcement:** tenant isolation, server-side permission/policy checks, lifecycle guards, concurrency/version checks, idempotency where duplicate submissions are possible, audit events, and evidence requirements must be enforced by the API. Hiding a control in Vue is not authorization.
4. **Real persistence:** create/update/decision/transition operations must persist through the domain service and database transaction, with migrations only where necessary. Tests must assert persisted state and rollback/duplicate/concurrency behavior where applicable.
5. **Operational UI states:** initial/loading, empty, populated, validation errors, permission denied, stale/conflict, server/network failure, retry, and success confirmation. No inert controls or decorative actions.
6. **Security and privacy:** no secrets or sensitive ballot choices in logs; no identity-to-choice linkage in secret voting; scoped document access; safe uploads; append-only evidence/audit where required.
7. **Automated evidence:** component/route contract tests plus API feature/domain tests for success, validation, unauthorized/forbidden, tenant isolation, persistence, and negative paths. Browser end-to-end tests must exercise the actual user workflow against the real API contract or a faithful isolated test database, not a visual snapshot alone.
8. **Exact-SHA CI:** all relevant App and API jobs must pass on the exact PR head SHA. Record both repository SHAs and run IDs. A green unrelated workflow or an earlier SHA does not satisfy this gate.
9. **Honest status:** use LIVE-READ only for a working API-backed read flow; use LIVE-WRITE only when a persisted write flow passes all gates above; use PARTIAL/API-READY/BLOCKED/MISSING otherwise. Never use "complete" for a read-only slice of a larger workflow.
10. **Release gate:** no production deployment until independent review of governance authority, electorate validity, ballot secrecy, counting, certification, access control, recovery and auditability is complete. Synthetic voting remains test-only.

### Definition of done per screen

A screen is done only when a user with the correct role can enter it, load actual authorized records, complete every advertised action, see the server-persisted result, recover from expected failures, and the exact-SHA test suite proves both allowed and denied paths. If any advertised action has no verified backend endpoint, either implement and test that backend capability first or omit/disable the action with an explicit unavailable status; never simulate it.

### Current A3.1 boundary

The candidate register increment is a narrow **read-only** list screen. It is not the candidate nomination, candidate detail, consent/declarations, evidence upload, eligibility review, appeal, or candidate-management workflow. Those remain incomplete until each action is wired to verified, authorized, persisted API operations and tested end-to-end.
