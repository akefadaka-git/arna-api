# ARNA User–Role–Permission–Platform Access Matrix

**Contract status:** canonical cross-repository authorization baseline; implementation and exact-SHA verification are required before release. This document is identical in `arna-api` and `arna-app`. The API is authoritative for every authorization decision; the App matrix and guards are a presentation and navigation mirror, never a substitute for server enforcement.

## 1. Authorization model

Access is evaluated in three independent layers. A grant at one layer never implies a grant at another.

1. **Platform/application entry:** may the user enter Workspace, Portal, Finance, Governance, Calendar, Administration, HR or ARNA AI?
2. **Page/feature/action:** may the user open a particular page and perform a named operation?
3. **Data scope:** which tenant, organization, owner, recipient, publication audience, status and records may the operation access?

The effective decision is the intersection of authenticated identity, active tenant membership, active role assignment, platform-entry grant (where applicable), feature/action permission, and server-enforced data scope. Missing, stale, ambiguous or failed authorization context is denied. Explicit deny and scope restrictions take precedence over broader role grants. Frontend route guards, launcher visibility and disabled controls are usability controls only.

## 2. Registered application/platform catalogue

| Slug | Platform | Canonical entry | Registry readiness |
|---|---|---|---|
| `app` | Workspace | `app.maalearna.com.et` | Implemented |
| `launcher` | Application Launcher | `app.maalearna.com.et/launcher` | Implemented with authenticated journey |
| `portal` | Shareholder Portal | `portal.maalearna.com.et` | Implemented |
| `calendar` | Calendar | `app.maalearna.com.et/calendar` | Workspace-integrated; feature gated |
| `governance` | Governance | `app.maalearna.com.et/governance` | Workspace-integrated; feature gated |
| `finance` | Finance | `finance.maalearna.com.et` | Registry entry exists; production-ready UI/API pairing must be verified |
| `admin` | Administration | `admin.maalearna.com.et` | Registry entry exists; each module remains independently gated |
| `hr` | Human Resources | `hr.maalearna.com.et` | Not release-ready until paired route/API exists |
| `arna` | ARNA AI Assistant | `arna.maalearna.com.et` | Not release-ready until paired route/API exists |

A readiness flag controls whether a platform is advertised as an available launcher destination. It is not an authorization grant, deployment assertion, or substitute for route/API verification. Do not advertise unavailable platforms as ready. Public corporate pages remain unauthenticated and must not expose authenticated platform links or private application data.

## 3. Application-entry matrix

**X** = application-entry grant; **—** = no application-entry grant. Page/action and data-scope checks remain mandatory for every X.

| Existing role | Workspace | Launcher | Portal | Calendar | Governance | Finance | Administration | HR | ARNA AI |
|---|:---:|:---:|:---:|:---:|:---:|:---:|:---:|:---:|:---:|
| `super_admin` | X | X | X | X | X | X | X | X | X |
| `platform_admin` | X | X | — | X | X | — | X | — | — |
| `tenant_admin` | X | X | X | X | X | X | X | X | X |
| `manager` | X | X | X | X | X | X | — | X | — |
| `finance_manager` (CFO role) | X | X | — | — | — | X | — | — | — |
| `hr_manager` | X | X | — | — | — | — | — | X | — |
| `shareholder` | X | X | X | X | X | — | — | — | — |
| `board` | X | X | X | X | X | X | — | — | — |
| `president` | X | X | X | X | X | X | X | X | X |
| `secretary` | X | X | X | X | X | — | — | — | — |
| `cashier` | X | X | — | — | — | X | — | — | — |
| `ceo` | X | X | X | X | X | X | X | X | X |
| `coo` | X | X | — | — | — | — | — | — | — |
| `auditor` | X | X | — | — | — | — | — | — | — |
| `committee` | X | X | — | — | — | — | — | — | — |

There is no generic `employee` or separate `cfo` role in the current role catalogue. Employee permissions are represented by explicit job roles (for example `manager`, `hr_manager`, and `secretary`); the existing CFO-equivalent role slug is `finance_manager`. Do not create aliases or silently map unknown role names to privileged roles.

**Unmapped-role default:** COO, Auditor and Committee receive Workspace and Launcher only until an Owner-approved application-entry row is adopted. No additional application entry is implied by the role name or by an unrelated feature permission. Committee Governance access, if approved, must be conditional on an active committee assignment, a valid mandate and explicit committee-specific permissions. Auditor access to audit records requires separately scoped audit permissions; it does not imply Administration or Finance application entry.

**Board restriction is mandatory:** Board receives Workspace, Launcher, Shareholder Portal, Calendar, Governance and Board-specific Finance application entry only. Board must not receive Administration, HR or ARNA AI application-entry grants. Finance entry does not grant ledger, account, report, payment or unrestricted financial-data permissions.

## 4. Role-specific page, action and data boundaries

| Role | Required boundary |
|---|---|
| Shareholder | Own shareholder identity, shareholding, certificates, wallet and loan records only; recipient-scoped announcements/notifications; safe Governance overview/body structure; own proxy appointment create/view/update/submit only. No other shareholder's data, general member directory, meeting attendance, proxy administration, committee/election administration, Finance app, Administration, HR or ARNA AI. |
| Board | Board-specific Governance read/oversight and explicitly assigned actions; Board-specific Finance entry and only separately granted finance permissions. No Administration/HR/AI entry. No generic tenant-wide file listing, viewing or downloading. Board deliberations and privileged records remain individually scoped. |
| President | President/Board authority and operational permissions only where separately granted; cross-platform entry does not grant unrestricted Finance data or bypass approval/delegation rules. |
| CEO | CEO operational and governance permissions with explicit approval/delegation limits; Finance data permissions remain independent from Finance entry. |
| CFO / `finance_manager` | Finance operational feature set, subject to segregation of duties, approval limits, tenant scope and audit requirements; no implied Administration, HR or AI entry. |
| Cashier | Finance entry and narrowly scoped settlement execution only when a dedicated settlement API/UI enforces the same scope. No general ledger/report access, Governance meeting-detail access, mapping approval, payable approval or broad Finance administration. |
| COO | Workspace and Launcher by default only; additional operational platforms and actions require explicit assignment and data scope. |
| Auditor | Workspace and Launcher by default only; audit evidence is read-only and separately scoped. Administration entry is not implied by `audit.view`. |
| Committee | Workspace and Launcher by default only; Governance access requires an active committee assignment, a valid mandate and explicit committee-specific permissions. |
| Manager | Workspace, HR, Portal, Calendar, Finance and Governance entry as listed; each domain feature is limited to the manager's explicit job/organization grants. |
| HR Manager | Workspace and HR entry; personnel data is HR-role and organization scoped. No Finance or Governance privileges implied. |
| Secretary | Workspace, Portal, Calendar and Governance entry; operational secretary permissions only, not Board-wide or committee-administration authority. |
| Tenant Admin | Tenant-scoped administration only; cannot cross tenant boundaries or override protected domain/record policies. |
| Platform Admin | Explicit platform operations only; no automatic tenant-business access or Finance/HR/AI privilege. |
| Super Admin | System-level authority only through audited, explicit system permissions and controlled break-glass procedures; all actions remain attributable and logged. |

## 5. Domain-specific controls

### Governance
- Every Governance route and API action requires its dedicated `governance.*` permission and tenant/record scope.
- Shareholder-safe Governance overview and body structure are distinct from confidential meeting detail.
- Shareholder proxy self-service is restricted to the authenticated shareholder or verified representative and the caller's own proxy records.
- Do not grant shareholders meeting attendance, general proxy list/review/verification/approval/audit, election-committee, confidential document or member-directory permissions.
- Board and committee authority, appointment, quorum, delegation, voting and approval powers must be represented as explicit permissions and validated against adopted governing instruments; proposed or interim authority limits are not active grants.

### Finance and Cashier
- `finance.access` is only application entry. Ledger, accounts, reports, journal, payment, settlement, approval and reversal permissions are separate.
- Board, President and CEO receive no Finance ledger/report access merely from application entry.
- Shareholders receive no Finance application access until approved-and-published shareholder report endpoints enforce publication, audience and tenant scope.
- Cashier execution must use a dedicated settlement-only response and UI. Never broaden Governance meeting access or Finance account/report access to make a mixed approval/settlement screen work.

### Files and documents
- No generic tenant-wide `file.list`, `file.view`, `file.download` or upload grants for shareholders.
- Shareholder document access requires a dedicated owner-or-recipient-scoped API and matching UI permission.
- Board and other roles receive only explicit document workflow permissions; private personnel, privileged legal, unpublished financial and non-audience records remain denied.

### Notifications and communications
- Notification recipients are derived server-side from tenant, ownership/relationship, role permission and event audience; clients cannot choose arbitrary recipients.
- Delivery is idempotent and transactionally coupled to the originating lifecycle event through an outbox or equivalent durable mechanism.
- Notification destinations are allow-listed and re-authorized on navigation; never trust a stored client destination or expose another user's notification payload.
- Announcements are visible only when published and addressed to the caller's permitted audience. Read/unread state is caller-scoped.

### Calendar, HR, Administration and AI
- Calendar requires platform entry plus operation-specific `calendar.*` permission and tenant/organization scope.
- Administration's launcher tile requires `app.admin.access`; individual modules require their own page/action permissions. A blanket Admin parent guard must not override explicitly authorized module access.
- HR and AI permissions do not make an unimplemented platform ready or deployed. Keep unavailable entries out of the launcher until paired API, route, tests and deployment evidence exist.

## 6. Enforcement and reconciliation requirements

1. Maintain one permission catalogue and stable role slugs; domain seeders own their domain grants.
2. Role reconciliation must be idempotent, preserve grants owned by other domain seeders, and dispatch permission-cache invalidation when grants change.
3. Resolve the active tenant and role assignment from authenticated server-side context; never trust tenant, role, owner, recipient or audience values supplied by the browser.
4. API middleware/policies enforce application, feature/action and data-scope layers. Frontend route guards, navigation links and launcher tiles mirror the same contract but fail closed when identity, tenant, permission or readiness data is missing.
5. Every registered app and every protected frontend route must map to an API permission or an explicitly documented public route. Unmapped protected routes are denied.
6. Add contract tests for every role/platform allow and deny cell, sensitive feature boundaries, tenant isolation, owner/recipient isolation, notification recipient safety, and cache invalidation.
7. API and App paired workflows must pin immutable exact SHAs. The pair is accepted only when both workflows verify the same matrix revision and exact counterpart SHA.
8. Changes to this contract require synchronized API/App updates in the same integration cycle. Do not maintain divergent role matrices.

## 7. Explicit product gaps — do not bypass with broader grants

- Shareholder-published Finance reports and shareholder-visible Governance publications need dedicated server-side publication/audience contracts.
- Owner/shared document retrieval needs an owner-or-recipient-scoped API and matching UI.
- Cashier requires a dedicated settlement-only API and UI with separated mapping approval, payable approval and execution authority.
- Organization and Projects grants must not be invented until those domains are registered with route/API contracts.
- HR and ARNA AI launcher readiness must remain false until paired implementations are verified.

## 8. Release acceptance checklist

- [ ] API role catalogue, application seeder, domain seeders and permission cache match this contract.
- [ ] API route/middleware/policy map proves every protected endpoint has feature and data-scope enforcement.
- [ ] App launcher, route guards, platform links and page actions match the same allow/deny matrix.
- [ ] Board Admin/HR/AI denials and shareholder Finance/file/meeting-detail denials are tested.
- [ ] Shareholder own-record and proxy self-service isolation are tested across tenants and representatives.
- [ ] Notification recipient derivation, outbox atomicity, idempotency and destination authorization are tested.
- [ ] Clean-install MySQL, migration idempotence, full PHPUnit, frontend build/tests and browser SSO pass on exact paired SHAs.
- [ ] Complete workflow logs, JUnit, skipped-test inventory and artifacts are inspected.

**No production migration, seeding, merge to main or deployment is authorized by this document.**
