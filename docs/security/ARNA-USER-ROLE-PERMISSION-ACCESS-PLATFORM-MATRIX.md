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

There is no generic `employee` or separate `cfo` role in the current role catalogue. Employee permissions are represented by explicit job roles (for example `manager`, `hr_manager`, and `secretary`); the existing CFO-equivalent role slug is `finance_manager`. Do not create aliases or silently map unknown role names to privileged roles.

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


## 9. Admin Console assignment and delegation contract

The Admin Console at `admin.maalearna.com.et` is the supported management surface for identity, tenant membership, groups, roles, permissions and application access. The API is authoritative. No administrator may edit authorization by direct database access or by changing frontend state.

### Assignment targets and supported operations

| Target | Roles | Platform/application access | Individual permissions | Required scope |
|---|---|---|---|---|
| One user | Assign/revoke scoped role memberships | Grant/revoke scoped application access | Grant/revoke explicitly scoped direct permission assignment | User must be an active member of the target tenant for tenant-scoped changes |
| Group | Assign/revoke roles to the tenant group; members inherit while active | Assign platform access through scoped group policy | Assign scoped permission bundle to the group | Group and all memberships are tenant-bound |
| Role | Define role's permission set and application-entry grants | Configure app/platform grants on the role | Add/remove permission catalogue entries | Tenant roles only for tenant admins; system/platform roles are owner-controlled |
| Tenant | Assign tenant default role bundles and tenant-wide scoped access policy to active members | Enable/disable tenant-available platforms, subject to global platform readiness | Apply tenant-scoped permission bundles through tenant policy/managed role assignment | Only that tenant; no global/system permissions or cross-tenant effects |

The interface must support both one-target and bulk assignment with a preview of affected users, effective grants, scope and expiry before confirmation. Tenant-level assignments apply only to active tenant members; suspended/revoked memberships do not gain access. Removing a tenant default or group assignment must recalculate effective access without deleting a user's independent valid assignment.

### Effective access and precedence

Effective access is the union of valid grants from (a) active role memberships, (b) active group-to-role/permission assignments, (c) tenant default role/policy assignments, and (d) explicit scoped user assignments, intersected with active account, tenant membership, platform readiness, role status, time validity and resource ownership/audience policies. A deny, suspended membership, revoked assignment, expired grant, inactive role, unavailable platform or failed policy check blocks access. No grant at one layer bypasses another layer's checks.

Direct permission grants to users/groups/tenants must use a first-class assignment record carrying subject type/id, tenant, permission, scope, grantor, reason, validity window and revocation metadata. Do not use an unscoped legacy user-permission pivot for tenant grants. If this scoped assignment primitive is not implemented and tested, the UI must not expose direct permission assignment; offer role/bundle assignment instead and clearly show its inherited source.

### Administration and privilege ceiling

- Tenant administrators may manage only their tenant's users, groups, tenant roles, tenant permissions and tenant-available applications.
- They cannot create, modify, assign or revoke platform/global/system roles, system permissions, cross-tenant memberships, or platform readiness.
- An actor may grant only permissions and roles within their own delegable grant ceiling. A role assignment is rejected if any permission in the role exceeds that ceiling.
- Tenant-wide assignment, bulk high-impact changes, role permission expansion, platform access changes, and privileged role changes require the established one-use, replay-resistant Owner-signed approval challenge binding actor, tenant, target set, action, exact role/permission set, reason and expiry; two-person approval applies where required by the security policy.
- A challenge is single-use and target-bound. Any change to the target, grant set, reason, tenant or expiry invalidates it. No client-supplied tenant identifier may widen the authenticated tenant context.
- Every create/update/assign/revoke/expire/bulk operation is atomic and emits immutable audit and security events with before/after effective grants, actor, approver, tenant, target, reason and correlation ID. Cache invalidation is synchronous or otherwise guaranteed before the mutation is reported successful.

### Group and tenant lifecycle

- Groups are first-class tenant-scoped resources with name, description, status, owner, membership and audit history. A user may belong to multiple groups within a tenant; cross-tenant group membership is forbidden.
- Group membership changes are audited and immediately recalculate inherited authorization.
- Tenant-wide role bundles are policy assignments, not an unrestricted permanent grant to every future or external identity. They apply to active memberships according to the policy's effective dates and eligibility conditions.
- The Admin Console must show assignment provenance: direct user, group, role, tenant policy, and inherited permission path. It must show why access is granted or denied and provide a safe revocation path.
- Deleting a role, group or permission referenced by active assignments is blocked or handled through an explicit migration/revocation workflow; no silent orphaning.

### Admin Console screens and API capabilities required

1. Identity directory and individual user detail: memberships, group membership, assigned roles, direct scoped grants, effective access, expiry and audit history.
2. Group directory and group detail: create/update/deactivate, membership management, role/permission bundle assignment and affected-member preview.
3. Role catalogue and role editor: role scope, platform/application entry, page/action permissions, delegation ceiling and assigned principals.
4. Permission catalogue: read-only canonical permission definitions, scope/category/system flag and usage; system permission definitions are not tenant-editable.
5. Platform/application registry: platform readiness, tenant availability and role/user/group access assignments, with global readiness controlled only by platform authority.
6. Tenant administration: tenant defaults, active-member targeting, bulk impact preview, approval challenge and effective-access report.
7. Audit and access investigation: immutable assignment history, effective permission explanation, denied decisions and export under dedicated audit permissions.

### Required API operations and acceptance tests

- List/search users, groups, roles, permissions, applications and tenants with server-side scope filters.
- Create/update/deactivate groups and add/remove group members with tenant isolation.
- Assign/revoke roles and scoped permission bundles to user, group, role and tenant targets.
- Assign/revoke application access to user, group, role and tenant targets while respecting global readiness.
- Preview effective access and bulk impact before mutation.
- Enforce grant ceiling, Owner challenge, two-person approval, atomic audit/security logging, cache invalidation and expiry/revocation.
- Test allow and deny paths for all four target types, mixed-tenant IDs, suspended/revoked members, nested or overlapping group/role grants, privilege escalation, stale cache, replayed/expired challenge, system permissions, Board exclusions, shareholder boundaries and unavailable platform entries.
- Frontend tests must prove the Admin Console hides unavailable actions but backend tests must independently prove that forged requests are denied.

**Current implementation status:** the historical Admin foundation candidate provides tenant identity/membership, tenant roles, role permission editing and per-user tenant-role assignment. It does not yet demonstrate first-class groups, group assignment, tenant-wide policy assignment, scoped direct user/group/tenant permission grants, or complete platform-access assignment workflows. These are required implementation gaps, not assumed capabilities.
