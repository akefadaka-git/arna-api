# Election Governance A2 Reconciliation

**Status:** A2 repository reconciliation record  
**Baseline:** `main` at `dfed6d4e7c97e1913f6b374bdec39d0f56fd8681`  
**Scope:** API election lifecycle, authority and committee, candidate intake, Shareholder source snapshots, proxy entitlements, physical ballot custody, counting and certification.  
**Change class:** Documentation only. This record does not change runtime behavior, schema, routes, permissions, or production data.

## Executive disposition

The API already contains a substantial, reusable governance-election foundation. The canonical implementation is the current `arna_core/src/Domains/Governance/` domain and its `MaaleArna\\Arna\\Core` namespace. Historical `legacy_governance_core` / `legacy governance namespace` paths are not a valid basis for wholesale restoration.

The existing Shareholder domain remains the system of record for shareholder identity, share classes, holdings and holding entries. Election features must consume it through the existing source adapter and immutable election source snapshots. They must not create a second shareholder register or duplicate share transactions.

The technical source snapshot is deliberately **not** a legally approved voter register. Its `blocked_unverified` electorate state is a safety gate, not a defect to bypass. Proxy entitlement evaluation also fails closed while electorate verification and approved proxy rules are absent.

Production voting, counting, result approval, certification and handover are not established by the inspected current-main implementation. Synthetic voting exercises are test-only.

## Canonical feature inventory

| Capability | Reusable current-main foundation | Not established / remaining work |
|---|---|---|
| Election aggregate and lifecycle | Tenant-scoped election aggregate; optimistic version checks; authority-backed lifecycle operations; transition history; reason/evidence references; verified document references with SHA-256 | Complete statutory polling open/close and approved finalization sequence; legal transition matrix and authorized decision policy |
| Authority and committee | Authority-backed appointment/revocation; separate committee-administrator grants and appointed membership; active tenant/person checks; evidence review; conflict/recusal controls; hash-chained security events | Governing-document-approved committee composition, roles, chair/secretary duties, appointment terms, quorum, decision thresholds, replacement and substitute rules |
| Candidate and nomination | Nomination windows; idempotent submission; correction/withdrawal; canonical People identity; consent/declarations/evidence; authorized human eligibility decisions; recusal/self-candidacy restrictions | Statutory eligibility policy; complete appeals/reconsideration; final candidate-list approval and ballot publication |
| Shareholder source and electorate snapshot | Canonical Shareholder adapter; explicit offset-aware record date; holding reconstruction; append-only ledger inspection; business-time handling; per-entry manifest and SHA-256 digests; immutable snapshot versions; reconciliation | Identity and ownership adjudication; transfer cut-off decisions; effective-dated representative authority; approved share-class voting rights and weights; independent register approval, objections/corrections and freeze/supersession |
| Proxy | Shareholder-initiated authorization; signed evidence; representative identity/document review; approval/rejection/suspension/revocation; election scope and permitted activities; entitlement reservation and mutually exclusive channel claims | Approved proxy policy, limits, form/deadline, revocation cut-off, substitution and dispute rules; final legal validation |
| Physical ballot stock | Blank ballot inventory and serials; allocation; issue to custodian/station; returns, spoilage, replacement and custody history | Voter-level issuance, anonymous marked-ballot intake, secure ballot box protocol, ballot reconciliation and production vote capture |
| Count and certification | No complete production count/certification workflow established in current main | Independent count batches, witnessed count sheets, candidate tally, tie/majority rules, result review/approval, objections and appeals, certification, ratification and handover |

## Historical PR disposition

- **API #151:** Do not merge wholesale. Its older election-core aggregate/migration approach duplicates or predates the current architecture. Its additional ballot, tally, certification and dispute concepts are proposals, not proof of production capability.
- **API #161:** Do not merge wholesale. Authority/committee appointment work was selectively incorporated through the canonical later implementation; the old branch is not a safe replacement for current-main domain structure.
- **API #176:** Canonical lifecycle integration. Merged 21 November 2026; merge commit `3fca049c2fb3549d81d4ff57bc4b77776fb86db1`.
- **API #177:** Candidate intake integration. Historical implementation SHA `2ed14eae55604337518b17ce62b572b275e4e8d3`; historical MySQL test run `44344856098` passed.
- **API #243:** Shareholder source adapter and immutable source snapshot integration. Historical implementation SHA `ec76d1c5e9afc0c8a976b5b8c2a68bddfeff1ec0`; historical clean-install and source-snapshot MySQL runs `46122372891` and `46122372921` passed.
- **API #254:** Proxy election entitlement integration. Historical implementation SHA `338751351f9c9098b666604d1aad5a1076a632b1`; historical MySQL integration and clean-install runs `46362471491` and `46362471372` passed.
- **API #275:** Synthetic online-voting protocol only. It is not production voting and must remain isolated from production election routes and data.

Historical run results above are lineage evidence only; they are not current-head CI evidence.

## Required safety invariants

1. No election may treat a technically reconstructed snapshot as an approved statutory electorate.
2. No proxy entitlement may bypass unresolved electorate verification or unapproved proxy policy.
3. No candidate may be silently auto-approved; eligibility is a recorded, authorized human decision.
4. Committee composition, quorum, voting weights, eligibility rules, tie-breaking and statutory deadlines must not be invented in code. They require an approved governing source and explicit policy decision.
5. Election operations must be tenant-scoped, authority-checked, version-aware, auditable and evidence-linked.
6. Ballot secrecy must be separated from voter identity and entitlement records. Never store a voter's marked choice against their shareholder identity.
7. Physical stock custody records are not ballot votes and must not be represented as vote capture.
8. Synthetic voting endpoints, fixtures and browser harnesses must not be exposed as production voting.
9. Preserve the Shareholder ledger as the sole source of shareholder and holding truth.
10. All unresolved statutory or policy decisions fail closed.

## A3 implementation sequence

1. Freeze the API–App contract and legal/policy decision register before implementation.
2. Build the App election workspace against current-main API contracts, starting with read-only election, authority, committee, snapshot and proxy views.
3. Add authorized committee and candidate workflows only after route/policy coverage is verified.
4. Add electorate adjudication and independent register approval as a separately gated work package.
5. Design production ballot issuance and anonymous ballot custody/capture only after legal rules, threat model and independent security review.
6. Implement count, objections, certification and handover as separate auditable state transitions.
7. Run exact-SHA backend and frontend suites, migration/clean-install tests and cross-app contract acceptance before any deployment decision.

## Explicitly out of scope for this A2 record

No migration, seed, production data mutation, route activation, merge of historical PR branches, production deployment or production election activation is authorized by this documentation change.

 
## A2 refresh — 15 December 2026

The earlier baseline SHA above has been refreshed to the actual API `main` head `dfed6d4e7c97e1913f6b374bdec39d0f56fd8681`. Reconcile this inventory with the companion App main `de04b2836080d8385a8d67da431b6e0d1d2b7b20`.

Candidate workflow status is now advanced beyond the historical A2 inventory: API PR #302 (nomination-window state), #303 (candidate self-service), and #304 (persisted objections/appeals) are merged. App PR #188, #189 and #190 are also merged. Therefore older matrix statements that candidate self-service or appeals are missing are stale. The current route, controller, service, permission and test contracts are recorded in `A3-UI-API-CONTRACT-MATRIX.md`.

API PR #300 and App PR #186 carry old pinned baselines and must not be used as current-main evidence. Their reconciled replacement matrices are being delivered on fresh A3.1 branches. The current API permission registry is the Governance permission seeders and route middleware at the baseline SHA, not the old matrix's assumed permission names.

E3.1 is limited to authority evidence record/review/verification and versioned election lifecycle transitions. It does not change electorate state, create approval/freeze endpoints, activate voting, or authorize production deployment.
