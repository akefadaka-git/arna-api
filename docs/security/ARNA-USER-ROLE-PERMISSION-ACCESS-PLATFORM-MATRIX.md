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
| `cfo` (preferred CFO role) | X | X | — | — | — | X | — | — | — |
| `finance_manager` (legacy CFO alias) | X | X | — | — | — | X | — | — | — |
| `employee` | X | X | — | — | — | — | — | — | — |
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

The canonical `cfo` role is now registered. Existing `finance_manager` assignments remain supported as a legacy-compatible alias with the same Finance grants during transition; new assignments should use `cfo`. The `employee` role is a baseline identity role only. Unknown role names must never map to privileged roles.

**Unmapped-role default:** COO, Auditor and Committee receive Workspace and Launcher only until an Owner-approved application-entry row is adopted. No additional application entry is implied by the role name or by an unrelated feature permission. Committee Governance access, if approved, must be conditional on an active committee assignment, a valid mandate and explicit committee-specific permissions. Auditor access to audit records requires separately scoped audit permissions; it does not imply Administration or Finance application entry.

**Board restriction is mandatory:** Board receives Workspace, Launcher, Shareholder Portal, Calendar, Governance and Board-specific Finance application entry only. Board must not receive Administration, HR or ARNA AI application-entry grants. Finance entry does not grant ledger, account, report, payment or unrestricted financial-data permissions.

## 4. Role-specific page, action and data boundaries

| Role | Required boundary |
|---|---|
| Shareholder | Own shareholder identity, shareholding, certificates, wallet and loan records only; recipient-scoped announcements/notifications; safe Governance overview/body structure; own proxy appointment create/view/update/submit only. No other shareholder's data, general member directory, meeting attendance, proxy administration, committee/election administration, Finance app, Administration, HR or ARNA AI. |
| Board | Board-specific Governance read/oversight and explicitly assigned actions; Board-specific Finance entry and only separately granted finance permissions. No Administration/HR/AI entry. No generic tenant-wide file listing, viewing or downloading. Board deliberations and privileged records remain individually scoped. |
| President | President/Board authority and operational permissions only where separately granted; cross-platform entry does not grant unrestricted Finance data or bypass approval/delegation rules. |
| CEO | CEO operational and governance permissions with explicit approval/delegation limits; Finance data permissions remain independent from Finance entry. |
| CFO / `cfo` / legacy `finance_manager` | Finance operational feature set, including the retained journal create/post/reverse grants, subject to segregation of duties, approval limits, tenant and legal-entity scope, and audit requirements; no implied Administration, HR or AI entry. |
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


## 9. Expanded role and permission matrices (A3 extension)

The following role definitions are added to the catalogue. A role is a reusable job/authority profile, not proof that the holder occupies a position. The API remains authoritative. New application-entry rows are deliberately narrow; domain grants remain subject to active assignments and scope.

### 9.1 Application-entry matrix additions

| Role | Workspace | Launcher | Portal | Calendar | Governance | Finance | Administration | HR | ARNA AI |
|---|:---:|:---:|:---:|:---:|:---:|:---:|:---:|:---:|:---:|
| `cfo` | X | X | — | — | — | X | — | — | — |
| `finance_manager` (legacy CFO alias) | X | X | — | — | — | X | — | — | — |
| `employee` | X | X | — | — | — | — | — | — | — |

The preferred CFO slug is `cfo`. Existing `finance_manager` assignments remain valid and retain the same Finance grants during a controlled transition; do not auto-duplicate user assignments or silently elevate either role. New CFO assignments should use `cfo`. The employee role is a baseline authenticated workforce role and grants no HR employee-record, Finance, Governance, project administration or department-management authority.

### 9.2 Domain permission catalogue and role matrix

Permission suffixes below are proposed stable permission families. They must be registered in the canonical API permission catalogue before use. Application entry is never a substitute for these permissions.

| Domain | Permission family | Minimum scope requirement |
|---|---|---|
| Organization | `organization.unit.view/create/update/archive` | Tenant + legal entity + parent/child unit |
| Organization assignments | `organization.assignment.view/create/update/revoke` | User + unit + role + effective period |
| Department leadership | `department.member.view/manage`, `department.coordinator.assign` | One or more explicitly assigned departments |
| Workforce | `people.employee.view/create/update/deactivate` | HR authority + department/tenant scope; sensitive fields separately gated |
| Projects | `project.view/create/update/archive` | Tenant + legal entity + project membership |
| Project delivery | `project.member.assign`, `project.task.assign`, `project.milestone.manage` | Named project and active assignment |
| Project finance | `project.budget.view/manage`, `project.cost.view/record/approve` | Named project + Finance permission + budget ceiling |
| Audit | `audit.engagement.view`, `audit.evidence.view`, `audit.finding.create/close` | Read-only by default; finding workflow separately assigned; no source-record mutation |
| Delegation | `authority.delegate/create/revoke` | Delegator's own authority ceiling, permitted domain and validity period |

| Role | Organization structure | Department operations | Project operations | HR records | Finance | Audit | Assignment condition |
|---|---|---|---|---|---|---|---|
| `super_admin` | System-level, audited | System-level | System-level | Break-glass only | Break-glass only | Audit trail | Explicit system permission; logged break-glass |
| `tenant_admin` | Tenant-wide administration | Tenant-wide configuration | Tenant-wide configuration | No employee-record access by default | No ledger authority by default | Admin audit only | Active tenant assignment |
| `ceo` | View organization; approve structure only when delegated | Executive oversight | Portfolio oversight; sponsor authority only when assigned | Workforce aggregates only if separately granted | App entry only; data/actions separate | No audit editing | Tenant + approved delegation |
| `coo` | View structure; manage operational units only when assigned | Department performance and operational tasks in assigned units | Portfolio coordination; project sponsor only when assigned | No HR private-record access | No ledger or journal authority | No audit editing | Active COO assignment + explicit unit scope |
| `department_head` | View own unit and descendants | Manage own department's operational work and team assignments | Participate in projects only through project membership | No HR private records unless separately granted | No Finance authority | No audit editing | Active appointment to one or more departments |
| `department_coordinator` | View assigned unit | Coordinate schedules, tasks, reports and documents; cannot appoint/remove department head | No project authority unless separately assigned | No private HR files | No Finance authority | No audit editing | Active department coordinator assignment |
| `project_manager` | No organization hierarchy administration | No department administration | Manage named project plan, tasks, milestones and project team | No HR private records | Project budget/cost only with separate Finance grants and limits | No audit editing | Active project manager assignment |
| `project_coordinator` | No organization hierarchy administration | No department administration | Coordinate tasks, schedules, status and documents on named project; no budget approval | No HR private records | No project financial approval | No audit editing | Active project coordinator assignment |
| `employee` | No structural administration | View own department's published information only | View and update assigned tasks; project data only when member | Own profile/self-service only | No Finance access | No audit access | Active employment + explicit unit/project membership |
| `hr_manager` | View organization units for HR administration | HR staffing and employee lifecycle | No project control by default | HR records within assigned tenant/entities; sensitive fields segmented | No Finance authority | No audit editing | Active HR application assignment |
| `cfo` / legacy `finance_manager` | No organization administration | No department management | Project budget/cost only with explicit project scope | No HR records | Existing Finance grants retained, including journal create/post/reverse; approval limits and audit controls remain mandatory | No audit editing | Active Finance assignment + legal-entity scope |
| `auditor` | Read-only evidence as authorized | Read-only evidence as authorized | Read-only evidence as authorized | No unrestricted employee files | Read-only Finance evidence only with explicit grants | Read-only by default; findings separately granted | Active audit engagement + scope + period |
| `committee` | No structure administration | No department management | No project control | No HR records | No Finance authority | No audit authority | Active committee appointment and valid mandate |
| `cashier` | No structure administration | No department management | No project authority | No HR records | Settlement execution only; no journal, ledger or approval inferred | No audit editing | Active cashier assignment + transaction-level limits |

### 9.3 Finance authority and separation of duties

The Owner has confirmed that the CFO role retains the current `finance_manager` permission set, including journal creation, posting and reversal. This is a retained authority decision, not permission to bypass controls. Enforce: (a) journal preparer/poster/reverser identity and timestamps; (b) immutable posted journals and linked reversal entries; (c) approval thresholds and delegated limits; (d) no self-approval where a workflow requires an independent approver; (e) separate settlement mapping configuration, settlement approval and cashier execution; and (f) complete audit evidence. If the CFO is also the maker, the workflow must route required independent approval to another authorized person.

### 9.4 Role composition and precedence

A user may hold multiple concurrent scoped assignments (for example employee + department coordinator + project coordinator). Effective permissions are the union of active grants only within each grant's own resource scope, subject to explicit deny, tenant isolation, expiry and delegation ceilings. One assignment must never widen another assignment's scope. Unknown roles, missing assignments, expired mandates and ambiguous resource ownership fail closed.

Do not create global roles for every department title or project duty. Reuse role profiles and bind them to specific resources through assignment records.

## 10. Organization, department, coordinator and project management model

**Owner decision (2026-12-19):** the 12 functional departments and codes 01–12 in `docs/standards/arna-entity-department-document-type-code-register.md` are approved for Maale Arna Share Company. This is catalogue approval, not automatic activation. Create operational OrganizationUnit records only after tenant/legal-entity binding and parent structure are verified.

### 10.1 Organization structure

Reuse the existing Organization domain hierarchy: `company → division → branch → department → team`. Each unit has a stable ID, tenant and legal-entity binding, parent, type, code, name (Amharic and English), status, effective dates and audit history. Department codes are identifiers, not permissions or approval authority. Units can be activated only after formal establishment and approval; do not create assumed departments as live operational units.

### 10.2 Positions and assignments

Separate a person's employment record, organizational position, role profile and assignment. An assignment must record: subject user, role slug, resource type and ID, tenant/legal entity, start/end dates, status, appointing authority, delegation ceiling, mandate/appointment reference, and revocation reason. Enforce one active primary department where company policy requires it, while allowing additional non-primary/project assignments. Transfers close prior effective assignments and preserve history; they must not rewrite historical approvals or document ownership.

### 10.3 Coordinators

A department coordinator is an assignment to a specific department, not a tenant-wide role. A project coordinator is an assignment to a specific project. Coordinators can coordinate schedules, tasks, updates, meeting logistics and approved documents in that resource. They cannot appoint staff, approve budgets, authorize payments, post journals, change organization structure or grant permissions unless separately delegated.

### 10.4 Project lifecycle

A project should carry a unique code, title, purpose, sponsor, owning department, project manager, coordinator, members, start/end dates, status, milestones, deliverables, risks, documents and optional budget/cost centre. Project access is membership/assignment-based. Project finance is a distinct permission set and must be checked against Finance legal-entity scope and approved budget ceilings. Project completion/closure is audited and does not erase historical access or evidence.

### 10.5 Administration workflow

Tenant Admin or a separately authorized Organization administrator proposes a unit/project; authorized approver approves activation; an authorized appointing officer creates time-bounded assignments; the assignee accepts where policy requires; the system invalidates permission caches; every change is recorded in an immutable audit trail. Revocation, transfer, suspension and expiry take effect immediately for new requests.

### 10.6 Implementation status

The API now has a catalogue-backed department lifecycle, effective-dated department appointments, transactional employee transfer, project/team persistence, scoped project authorization and an initial Workspace management view. These are A3 implementation candidates, not release-ready functionality. The exact-SHA validation gates and remaining workflow gaps are recorded in §10.7.


### 10.7 Organization Management A3 implementation and scope controls

The A3 implementation adds an Amharic-first Workspace entry and tenant-scoped API operations. This is an implementation candidate pending exact-SHA MySQL, PHPUnit, App type-check/build and paired API/App validation; it is not production activation.

- **Catalogue creation:** only the 12 owner-approved DD entries can be created as departments. Creation produces `pending_activation`; the generic Organization unit endpoints cannot create, convert or reactivate departments. Activation requires an active same-tenant Finance LegalEntity, a valid parent, an evidence reference and an authorized activation event. The database enforces the tenant/legal-entity relationship. The catalogue code is preserved separately from the entity-prefixed operational code.
- **CEO/COO authority:** neither role receives tenant-wide Organization data or mutation grants. CEO/COO receive only `organization.management.access`, an entry-only permission that opens the Workspace and returns empty resource lists until a valid scope exists. A Tenant Admin with `organization.assignment.manage` appoints a CEO/COO `executive_scope` assignment to a company, division or branch, with effective dates and a fixed server-side permission set. The scope applies only to descendants of that unit. The CEO/COO role profile alone does not confer structural, transfer, leadership or project authority.
- **Department leadership:** `department_head` and `department_coordinator` are assignment types, not global roles. The server fixes each appointment's permission set and stores it on the resource-scoped Organization assignment. Department coordinators cannot appoint heads or change structure. Future appointments are date-gated; pending departments cannot exercise their assignments.
- **HR and transfers:** HR Manager retains Organization employee-assignment view/transfer permissions, not general department administration or project control. A transfer ends the source department assignment and creates the destination assignment transactionally; it does not create a second Person or rewrite the employment record.
- **Project teams:** projects are tenant-unique and owned by one active department. Manager/coordinator identities must be valid tenant Persons; the manager must hold an effective assignment in the owning department. Team membership is effective-dated, non-overlapping and Person-based. Team permissions are selected from a server allow-list and apply only to that project.
- **Project permission boundary:** `project.view`, `project.team.view`, `project.member.assign`, `project.task.*`, `project.milestone.*`, `project.document.*`, `project.risk.*`, `project.budget.view` and `project.cost.record` are distinct capabilities. Project detail responses hide team data without `project.team.view` and hide budget/currency metadata without `project.budget.view`. Project manager/coordinator read access is limited to their own project. Project budget/cost fields are metadata only; they do not authorize ledger access, journal creation/posting/reversal, budget approval, payments or settlement. Finance's own role, legal-entity scope and approval controls remain mandatory.
- **Audit and revocation:** department, appointment, transfer, project and team changes record actor, reason, effective dates and before/after state. Project audit events are append-only. Ending an ordinary team assignment revokes its project-scoped permissions for subsequent requests. Project manager/coordinator membership is protected from ordinary removal until a leadership replacement workflow is available.

The current A3 surface does **not** yet implement project task execution, milestone workflow, project document storage, risk workflow, cost transactions, budget approval, project closure/archival, or a complete HR employment lifecycle. Permission vocabulary is not proof those workflows exist. These remain separate implementation and test gates.
