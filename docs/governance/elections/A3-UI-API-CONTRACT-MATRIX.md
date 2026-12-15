# A3.1 Election API contract and permission reconciliation

**Verified API main:** `dfed6d4e7c97e1913f6b374bdec39d0f56fd8681`  
**Verified App main:** `de04b2836080d8385a8d67da431b6e0d1d2b7b20`  
**Canonical domain:** `arna_core/src/Domains/Governance/`  
**Route prefix:** `/api/governance` (provider-applied)  
**Purpose:** Supersede the stale baseline and status assertions in API PR #300 and reconcile the App PR #186 matrix with merged candidate workflows #188–#190.

## 1. Current-main source of truth

The executable API route file, controllers, services, permission seeders and feature tests at the verified API SHA are authoritative. The Shareholder domain remains the sole source of shareholder identity and holdings. Governance consumes immutable election-scoped snapshots; it does not create a second shareholder ledger.

Current App main contains the read-only election workspace (#185), candidate administration (#188), candidate self-service (#189), and candidate objection/appeal screens (#190). Therefore the older #186/#300 statements that candidate self-service and candidate appeals are missing are superseded.

## 2. Current permission registry

The current registry is defined by:
- `GovernancePermissionsSeeder.php`: `governance.election.view`, `.manage`, `.authorize`, `.schedule`, `.suspend`, `.cancel`, `.archive`; and `governance.election.register.view/prepare/reconcile`.
- `GovernanceElectionCommitteePermissionsSeeder.php`: `governance.election.authority.review`, `.authority.verify`, `.committee.view`, `.committee.appoint`, `.committee.revoke`, `.committee.administer`, `.committee.conflict.declare`, `.committee.decide`, `.committee.audit.view`, plus proxy, entitlement and ballot inventory/custody permissions.
- File Management permission registry/service: `file.upload`, `file.view`, `file.download` for published document upload and digest revalidation.

The election permission seeders register permission definitions only; they do not grant these permissions to roles or users. PermissionGate in App is UX gating only. API middleware and service authorization remain authoritative.

## 3. Verified authority and lifecycle routes

All paths are relative to `/api/governance`.

| Operation | Method + path | Route middleware | Additional API service enforcement |
|---|---|---|---|
| List elections | GET `/elections` | `governance.election.view` | Tenant-scoped query |
| Create election | POST `/elections` | `governance.election.manage` | Tenant scope and creator authorization |
| Election detail | GET `/elections/{election}` | `governance.election.view` | Tenant-scoped aggregate |
| Lifecycle transition | POST `/elections/{election}/transitions` | `governance.election.manage` | Action-specific permission: authorize/schedule/suspend/resume/cancel/archive; expected version; reason; published evidence references; FileService `file.view` + private-file `file.download`; action-specific payload and lifecycle guards |
| List authority evidence | GET `/elections/{election}/authority-evidence` | `governance.election.view` | Tenant-scoped election |
| Record authority evidence | POST `/elections/{election}/authority-evidence` | `governance.election.manage` | Published, non-deleted, tenant-owned document; FileService `file.view` + private-file `file.download`; server-computed SHA-256; election must remain draft and not yet authorized |
| Review authority evidence | PATCH `/elections/{election}/authority-evidence/{evidence}/review` | `governance.election.authority.review` | `reviewed` or `rejected`; reason >=10 chars; recorder cannot review own evidence |
| Verify authority evidence | POST `/elections/{election}/authority-evidence/{evidence}/verify` | `governance.election.authority.verify` | Only reviewed evidence; verifier distinct from recorder; FileService `file.view` + private-file `file.download`; published bytes re-read and digest revalidated |
| List committee members | GET `/elections/{election}/committee/members` | `governance.election.committee.view` | Tenant-scoped records |
| Appoint committee member | POST `/elections/{election}/committee/members` | `governance.election.committee.appoint` | Requires verified election authority and appointment evidence |
| Revoke committee member | PATCH `/elections/{election}/committee/members/{member}/revoke` | `governance.election.committee.revoke` | Evidence/reason and audit checks |



### App permission-gate parity
The App authority/lifecycle panel must require the same underlying File Management access enforced by the API service:
- Record authority instrument: `file.upload`, `file.view`, `file.download`, and `governance.election.manage`.
- Verify authority evidence: `governance.election.authority.verify`, `file.view`, and `file.download`.
- Every lifecycle transition: `governance.election.manage`, the action-specific lifecycle permission, `file.view`, and `file.download` for its published evidence references.
- Review/reject evidence: `governance.election.authority.review`; review itself does not read the published bytes again.

These App gates are UX parity only. FileService and Governance service authorization are authoritative; no permission grants are implied.

### Lifecycle command contract

Every transition requires:
- `action` in `authorize,schedule,suspend,resume,cancel,archive`;
- `expected_version` matching the current aggregate version;
- reason of at least five characters;
- one or more published evidence references in `file:{document_id}:{sha256}` form.

Action-specific permissions are checked inside `GovernanceElectionLifecycleService` in addition to the route-level `governance.election.manage` middleware:
- `authorize` → `governance.election.authorize`
- `schedule` → `governance.election.schedule`
- `suspend` and `resume` → `governance.election.suspend`
- `cancel` → `governance.election.cancel`
- `archive` → `governance.election.archive`

Authorization additionally requires the separately verified authority evidence record, matching document digest/reference, a published rule-set document, version identifiers and SHA-256 digests. Scheduling requires valid timezone-aware start/end timestamps. The API rejects stale versions and unsupported lifecycle transitions.

## 4. Candidate workflow reconciliation

| Capability | API implementation | App implementation | Status |
|---|---|---|---|
| Nomination-window persisted state | API #302 merged | Admin UI #188 merged | Integrated |
| Candidate administration, consent/declarations, evidence, eligibility decision | API #177 and current-main routes/services | App #188 merged | Integrated; decisions remain human-authorized |
| Candidate self-service | API #303 merged | App #189 merged | Integrated; identity-scoped |
| Candidate objections and appeals | API #304 merged | App #190 merged | Integrated; committee authority and evidence enforced |
| Voter register | API #349 open draft, exact head `9f999880d139f8d508937969e6f341d3d78dda00` | No voter-register admin UI | Blocked; electorate remains `blocked_unverified` |

The older API #300 matrix claims that candidate self-service and appeal work remain follow-ups. Those claims are stale as of the verified API/App main SHAs above. Nomination/consent route declarations that omit explicit route middleware still require the documented service-level identity/permission checks; frontend gating must not be treated as authorization.

## 5. Remaining production boundaries

- A technical Shareholder snapshot is not a statutory approved electorate.
- No electorate approval/freeze endpoint is exposed by the canonical current-main API.
- Proxy entitlement remains fail-closed pending verified electorate and approved proxy policy.
- Physical blank-ballot inventory/custody is not voter issuance or marked-ballot capture.
- Synthetic online-voting endpoints are registered only in `APP_ENV=testing`.
- Production vote capture, count, result approval, certification and handover are not implemented.

## 6. E3.1 acceptance contract

App E3.1 adds authority evidence record/review/verify and election lifecycle administration only. It must use the exact routes and permissions in §3, upload documents through File Management, compute the transition evidence digest client-side only as a submitted reference (API re-reads and verifies bytes), and always use the current aggregate version. The API remains the authority for tenant, document ownership, digest, independent reviewer/verifier and lifecycle rules.

Required verification: route contract tests, API feature tests for authorized/forbidden/cross-tenant/self-review/digest-tamper/stale-version paths, App contract tests, browser success/error/conflict tests, and exact paired API/App SHAs. No production migration, seed, deployment, election activation or ballot operation is authorized by this contract.
