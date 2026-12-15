# Election API–App Integration Contract

**Status:** A3 contract baseline; verify against current API routes and tests before each implementation slice.  
**API baseline:** `dfed6d4e7c97e1913f6b374bdec39d0f56fd8681`  
**App baseline:** `de04b2836080d8385a8d67da431b6e0d1d2b7b20`  
**Change class:** Documentation only.

## Architecture and ownership

- API `arna_core/src/Domains/Governance/` owns election aggregates, authorization, lifecycle, nominations, candidate decisions, source snapshots, proxy entitlements and physical ballot-stock custody.
- The Shareholder domain owns shareholder identities and the share/holding ledger. The election domain reads it through the canonical Shareholder source adapter; it does not clone or mutate that ledger.
- App owns presentation, user interaction, validation feedback and typed API clients. It must not derive legal eligibility, quorum, voting weight, proxy validity, ballot acceptance or result status on the client.
- API responses and server-side policy decisions are authoritative. UI labels are explanatory, never a substitute for API authorization.
- All requests must use the established tenant/session/authentication context and existing API error/request-correlation conventions.

## Integration rules

1. Treat IDs, tenant scope, lifecycle status, version numbers, permissions and decision outcomes as server-owned values.
2. Send the aggregate version/expected version on every mutation where the API uses optimistic concurrency. On conflict, refresh the resource and present a recoverable conflict state; never silently retry a stale mutation.
3. Mutations require the server's current authorization and required evidence references. Hiding a button is not authorization.
4. Render audit/event history read-only and preserve server ordering, actor, timestamp, reason and evidence references.
5. For candidate submissions, preserve idempotency keys and explicit consent/declaration capture. Show deferred/unresolved decisions distinctly from eligible/ineligible decisions.
6. Display source snapshot record date, version, digest, reconciliation status and electorate state exactly as returned. `blocked_unverified` must be shown as blocked; never relabel it as approved, final or ready.
7. Proxy UI must show election scope, representative, review state, permitted activities and entitlement result. It must not imply an approved proxy is a second independent vote.
8. Physical ballot-stock UI may manage stock/custody only. It must not imply voter issuance, marked-ballot capture, vote counting or results.
9. Do not implement production voting UI against synthetic/test-only endpoints or stale API revisions.
10. Keep API clients typed and feature-scoped; do not duplicate server policy in a shared client-side utility.

## Capability-to-screen mapping

| API capability | App screen/workflow | A3 acceptance condition |
|---|---|---|
| Election list/detail and lifecycle | Governance election list and election workspace | Server-derived state, tenant scope, permissions, version-aware actions, audit trail |
| Authority and committee appointments | Authority evidence and committee workspace | Appointment/revocation evidence and conflict/recusal states are explicit; no invented committee rules |
| Nomination windows and submissions | Candidate intake and nomination review | Consent, declarations, evidence, idempotency, correction/withdrawal and recorded human decision |
| Shareholder source snapshot | Snapshot detail and reconciliation view | Record date, manifest/digest, version and blocked/unverified state displayed faithfully |
| Proxy authorization and entitlement | Shareholder proxy portal plus authorized governance review | Identity/evidence review, scoped decision, revocation and mutually exclusive entitlement semantics |
| Physical ballot stock | Custody and inventory panel | Serial allocation, custody, return, spoilage and replacement only; no voting semantics |
| Count/certification | Not yet available | Do not expose production screens until API, legal policy, audit and security gates exist |

## API contract verification before implementation

For every feature slice, verify against the exact API SHA:
- route path, HTTP method, request schema and response schema;
- authentication, tenant scope, permission and authority requirements;
- validation/error codes, idempotency behavior and optimistic concurrency;
- pagination/filter/sort behavior;
- audit/event payloads and evidence-reference semantics;
- API integration tests and clean-install/migration compatibility.

Do not copy endpoint paths from PR #149 or #168 without re-verifying them against current API `main`. The historical App branches are materially divergent from current main and their pinned API revisions are stale.

## UI behavior and accessibility

- Distinguish `draft`, `scheduled`, `suspended`, `cancelled`, `archived`, candidate decision states and source verification states using API-provided enums; do not infer state from dates.
- Every irreversible or legally consequential action requires a clear confirmation, reason/evidence capture where required by API, and visible completion/failure feedback.
- Preserve keyboard access, semantic labels, responsive layout, loading/empty/error states and Amharic/English localization.
- Do not show public election administration routes or sensitive governance data to unauthenticated/public experiences.

## A3 delivery order

1. Refresh the election UI/API client work from PR #149 and #168 selectively onto a fresh branch based on current App main; do not merge either branch wholesale.
2. Implement read-only list/detail, authority/committee, source snapshot and proxy views first.
3. Add candidate and committee mutations after route-level authorization and request/response tests are confirmed.
4. Keep electorate approval, production voting, count and certification blocked until their API and legal/policy prerequisites are satisfied.
5. Run frontend typecheck, lint, unit/component tests, browser tests and API contract tests against exact paired API/App SHAs.

## Deployment boundary

This contract and its documentation do not authorize production deployment, migrations, seed operations, production election activation or the use of synthetic voting functionality in production.


## A3.1 current-main reconciliation

The verified API/App baselines are API `dfed6d4e7c97e1913f6b374bdec39d0f56fd8681` and App `de04b2836080d8385a8d67da431b6e0d1d2b7b20`. App candidate administration #188, self-service #189 and objections/appeals #190 are merged, as are API #302–#304. The old statements that those workflows remain unimplemented are superseded by the current route/controller/service and App implementation matrix in `A3-UI-API-CONTRACT-MATRIX.md`.

Authority evidence routes use `governance.election.manage` for recording, `governance.election.authority.review` for review, and `governance.election.authority.verify` for verification. Lifecycle transitions require route-level `governance.election.manage` plus the action-specific service permission. Permission definitions do not imply role grants.

E3.1 App integration is limited to these verified contracts. No new permission slug or production voting route is introduced.


## E3.1 paired App acceptance candidate — 2026-12-15

- App repository: `akefadaka-git/arna-app`
- App PR: [#248](https://github.com/akefadaka-git/arna-app/pull/248)
- App branch: `a3.1/election-authority-lifecycle-admin`
- App candidate head: `a015ecb6055dfe7e0a2e86a174783a58be48febf`
- App base SHA: `de04b2836080d8385a8d67da431b6e0d1d2b7b20`
- UI scope: bilingual Amharic/English authority instrument record, evidence review/verification, lifecycle state actions, private File Management permission parity (`file.upload`, `file.view`, `file.download`), and timezone-aware schedule inputs.
- Dedicated browser suite: `tests/governance-election-authority-browser.spec.mjs`; fixture: `tests/fixtures/governance-election-authority-browser.html`.
- Browser acceptance includes published document upload and evidence registration, independent review and verification, least-privilege permission gates including private-file view/download, legal action availability by election state, canonical HTTP 422 stale-version feedback, and conversion from `Africa/Addis_Ababa` local time while the browser timezone is UTC.
- Exact-SHA App branch-head workflow: `49464370164` — success, checked out `6bc2c25ce4c705aaec727b8732390fcc06831747` and asserted expected/actual SHA equality. The dedicated authority/lifecycle browser suite in that run passed `7/7` tests. The PR merge-ref verification is still running and remains a required merge gate. The browser suite uses mocked API responses; it supplements, and does not replace, API MySQL/feature integration tests.
- No App merge, production migration, deployment, role grant, election authorization, electorate approval, ballot issuance, vote capture, tally, or certification is authorized by this record.
