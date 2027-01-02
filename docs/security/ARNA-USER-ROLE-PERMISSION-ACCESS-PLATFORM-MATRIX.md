# ARNA User–Role–Permission–Platform Access Matrix

**Contract status:** canonical cross-repository authorization baseline v2.0; API main is authoritative and this App copy is a byte-identical consumer mirror. Implementation and exact-SHA verification are required before release. The API is authoritative for every authorization decision; App route guards and navigation are presentation controls only.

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

## 3. Administrator catalogue discovery and navigation

The permission `platform.catalogue.discover` grants **metadata-only discovery** of every registered platform/application, including entries that are inactive or not frontend-ready. It does not grant application entry, feature actions, or access to business records.

| Administrator role | Catalogue discovery | Application entry |
|---|---|---|
| `super_admin` | All registered entries | All registered entries, subject to readiness, protected actions and audited controls |
| `platform_admin` | All registered entries | Only explicitly assigned platform/application entries; no implicit Finance, HR, Portal or ARNA AI entry |
| `tenant_admin` | All registered entries | Entries granted within the active tenant; tenant membership and record scope remain mandatory |

The API launcher returns the complete registered catalogue only when the authenticated user has `platform.catalogue.discover`. Each returned item includes a server-derived `can_access` boolean. It is true only when the application is active, its frontend is ready, and the user holds the matching `app.{slug}.access` permission. Other users receive only launchable entries. The client must render catalogue-only, inactive or not-ready entries as disabled, non-link items.

Discovery exposes catalogue metadata only. It must not expose tenant business data, role assignments, private records, or protected configuration. Every destination remains independently authorized by the API; direct URL navigation and API requests must fail closed without the relevant application, feature/action and data-scope grants.

Discovery is not a blanket application-entry grant. It must never add `app.finance.access`, `app.hr.access`, `app.portal.access` or `app.arna.access` to `platform_admin`. The application-entry matrix below remains authoritative for actual entry.

## 4. Application-entry matrix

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

## 5. Role-specific page, action and data boundaries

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

## 6. Domain-specific controls

### Governance
- Every Governance route and API action requires its dedicated `governance.*` permission and tenant/record scope.
- Shareholder-safe Governance overview and body structure are distinct from confidential meeting detail.
- Shareholder proxy self-service is restricted to the authenticated shareholder or verified representative and the caller's own proxy records.
- Do not grant shareholders meeting attendance, general proxy list/review/verification/approval/audit, election-committee, confidential document or member-directory permissions.
- Board and committee authority, appointment, quorum, delegation, voting and approval powers must be represented as explicit permissions and validated against adopted governing instruments; proposed or interim authority limits are not active grants.

### Finance and Cashier
- `finance.access` is only application entry. Ledger, accounts, reports, journal, payment, settlement, approval and reversal permissions are separate.
- Board, President and CEO receive no Finance ledger/report access merely from application entry.
- Shareholders receive Finance application entry only for personal financial transactions and own-record services. This does not grant corporate Finance data or actions. Any published shareholder financial report is separately gated by publication, audience and tenant scope.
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

## 7. Enforcement and reconciliation requirements

1. Maintain one permission catalogue and stable role slugs; domain seeders own their domain grants.
2. Role reconciliation must be idempotent, preserve grants owned by other domain seeders, and dispatch permission-cache invalidation when grants change.
3. Resolve the active tenant and role assignment from authenticated server-side context; never trust tenant, role, owner, recipient or audience values supplied by the browser.
4. API middleware/policies enforce application, feature/action and data-scope layers. Frontend route guards, navigation links and launcher tiles mirror the same contract but fail closed when identity, tenant, permission or readiness data is missing.
5. Every registered app and every protected frontend route must map to an API permission or an explicitly documented public route. Unmapped protected routes are denied.
6. Add contract tests for every role/platform allow and deny cell, sensitive feature boundaries, tenant isolation, owner/recipient isolation, notification recipient safety, and cache invalidation.
7. API and App paired workflows must pin immutable exact SHAs. The pair is accepted only when both workflows verify the same matrix revision and exact counterpart SHA.
8. Changes to this contract require synchronized API/App updates in the same integration cycle. Do not maintain divergent role matrices.

## 8. Explicit product gaps — do not bypass with broader grants

- Shareholder-published Finance reports and shareholder-visible Governance publications need dedicated server-side publication/audience contracts.
- Owner/shared document retrieval needs an owner-or-recipient-scoped API and matching UI.
- Cashier requires a dedicated settlement-only API and UI with separated mapping approval, payable approval and execution authority.
- Organization and Projects grants must not be invented until those domains are registered with route/API contracts.
- HR and ARNA AI launcher readiness must remain false until paired implementations are verified.

## 9. Release acceptance checklist

- [ ] API role catalogue, application seeder, domain seeders and permission cache match this contract.
- [ ] API route/middleware/policy map proves every protected endpoint has feature and data-scope enforcement.
- [ ] App launcher, route guards, platform links and page actions match the same allow/deny matrix.
- [ ] Board Admin/HR/AI denials and shareholder Finance/file/meeting-detail denials are tested.
- [ ] Shareholder own-record and proxy self-service isolation are tested across tenants and representatives.
- [ ] Notification recipient derivation, outbox atomicity, idempotency and destination authorization are tested.
- [ ] Clean-install MySQL, migration idempotence, full PHPUnit, frontend build/tests and browser SSO pass on exact paired SHAs.
- [ ] Complete workflow logs, JUnit, skipped-test inventory and artifacts are inspected.

**No production migration, seeding, merge to main or deployment is authorized by this document.**


## 10. Expanded role and permission matrices (A3 extension)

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

## 11. Organization, department, coordinator and project management model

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


---

## 12. Binding authorization contract v2.0 — complete role × platform × permission × scope matrix

This section controls wherever an earlier section conflicts with it. It applies to API authorization, App navigation/route guards, role/permission seeders, and contract tests. It does not declare an unimplemented platform or workflow production-ready.

### 11.1 Canonical roles

Canonical profiles: super_admin, platform_admin, tenant_admin, manager, cfo, hr_manager, shareholder, board, president, secretary, cashier, ceo, coo, auditor, committee, employee, department_head, committee_chair.

finance_manager is a legacy alias for cfo; preserve existing assignments and grants during transition, but create no new assignments under the legacy slug. department_coordinator, project_manager and project_coordinator are resource-scoped assignment profiles, not tenant-wide global roles. A role profile is not proof of an appointment, employment, committee mandate, project membership or delegation. Unknown, expired, suspended, revoked, unbound or ambiguous assignments fail closed.

### 11.2 Platform-entry matrix

X means application entry only. Every X still requires page/action permission and data-scope checks. — means denied by the role profile unless a separately approved, time-bounded assignment grants entry. G means conditional on active appointment and mandate.

| Role | Workspace | Launcher | Portal | Calendar | Governance | Finance | Administration | HR | ARNA AI |
|---|:---:|:---:|:---:|:---:|:---:|:---:|:---:|:---:|:---:|
| super_admin | X | X | X | X | X | X | X | X | X |
| platform_admin | X | X | — | X | X | — | X | — | — |
| tenant_admin | X | X | X | X | X | X | X | X | X |
| manager | X | X | X | X | X | X | — | X | — |
| cfo | X | X | — | — | — | X | — | — | — |
| hr_manager | X | X | — | — | — | — | — | X | — |
| shareholder | X | X | X | X | X | X* | — | — | — |
| board | X | X | X | X | X | X* | — | — | — |
| president | X | X | X | X | X | X | — | — | — |
| secretary | X | X | X | X | X | — | — | — | — |
| cashier | X | X | — | — | — | X | — | — | — |
| ceo | X | X | X | X | X | X | — | — | — |
| coo | X | X | — | X | — | — | — | — | — |
| auditor | X | X | — | — | — | — | — | — | — |
| committee | X | X | — | — | G | X* | — | — | — |
| employee | X | X | — | — | — | X* | — | — | — |
| department_head | X | X | — | X | — | — | — | — | — |
| committee_chair | X | X | — | — | G | — | — | — | — |

X* is strictly personal Finance entry, not corporate Finance. Committee Governance entry requires an active committee appointment, valid mandate, relevant body membership and explicit permissions. Committee Chair receives only chair-specific actions expressly authorized by the mandate. Calendar entry does not imply access to every tenant calendar. Platform readiness is independent of authorization; unavailable paired routes/APIs must not be advertised as ready.

### 11.3 Permission families

Reuse existing semantically identical slugs. Proposed names are not active until registered in the API catalogue, seeded idempotently, enforced by API policy and tested.

| Platform/domain | Required permission families | Minimum data scope |
|---|---|---|
| Workspace | app.app.access; workspace.dashboard.view; workspace.widget.view/manage; user.profile.view/update | Own profile; each widget independently filtered by its data permissions |
| Launcher | app.launcher.access; launcher.application.view/open | Active, ready apps for which entry is granted |
| Portal | app.portal.access; shareholding.view_own; certificate.view_own; wallet.view_own; loan.view_own; shareholder.profile.view_own/update_own; portal.statement.view_own | Own authenticated shareholder identity or verified representative |
| Calendar | app.calendar.access; calendar.view/create/update/cancel/reserve; calendar.attendance.view/manage | Own or assigned events; private events remain private |
| Governance | app.governance.access; governance.view; governance.meeting.view/manage; governance.attendance.view/manage; governance.body.view; governance.member.view; governance.document.view; governance.resolution.view/propose/approve; governance.vote.cast | Published audience, active body membership, Board assignment, mandate and meeting |
| Proxy self-service | governance.proxy.view_own/create_own/update_own/submit | Own proxy records only; administrative verify/review/approve/reject/revoke/audit are separate |
| Finance personal | app.finance.access; finance.personal.dashboard.view; finance.personal.transaction.view_own/create_own/update_own/submit_own; finance.personal.wallet.view_own; finance.personal.statement.view_own; finance.personal.receipt.view_own | Authenticated owner only; server derives owner; no client owner/account selector |
| Finance corporate | finance.entity.view/manage; finance.account.view/manage; finance.period.view/manage; finance.journal.view/create/cancel/post/reverse; finance.report.view; finance.document.view; finance.payment.*; finance.settlement.*; finance.governance_settlement.*; finance.integration.* | Tenant + legal entity + account/period/transaction; approval ceiling and maker/checker |
| Administration | app.admin.access; user.list/create/update/deactivate; user.assign_roles; role.list/create/update/deactivate; role.assign_permissions; permission.list; permission.catalogue.manage; application.registry.view/manage; platform.access.assignments.read/manage; platform.access.overrides.manage; platform.access.audit.read | Platform scope for platform admin; active tenant scope for tenant admin |
| HR | app.hr.access; people.employee.view/create/update/deactivate; people.employee.profile.view_own/update_own; hr.attendance.view/manage; hr.leave.view_own/request_own/decide; hr.payroll.view_own/manage | Own self-service or assigned HR tenant/legal entity/department; sensitive fields and payroll separately gated |
| ARNA AI | app.arna.access; arna.chat; arna.conversation.view_own/delete_own; arna.agent.use/manage; arna.knowledge.view/manage; arna.tool.execute | Own conversation; approved agent/tool/knowledge base and tenant; tool execution separately consented and audited |
| Organization | organization.management.access; organization.unit.view/create/update/archive; organization.assignment.view/create/update/revoke | Active tenant/legal entity and assigned unit/descendants |
| Department | department.member.view/manage; department.coordinator.assign; department.work.view/update; department.report.view | Explicit active department assignment |
| Projects | project.view/create/update/archive; project.team.view; project.member.assign; project.task.view/create/update/assign; project.milestone.view/manage; project.document.view/manage; project.risk.view/manage | Named project and active project membership |
| Project finance | project.budget.view/manage; project.cost.view/record/approve | Named project + independent Finance permission + legal entity + approved ceiling |
| Audit | audit.engagement.view; audit.evidence.view; audit.finding.create/update/close; audit.view | Active engagement, period and source scope; read-only by default |
| Notifications | notification.view_own/read_own; announcement.view/manage/publish | Caller recipient/read state; published audience; server-derived recipients |
| Files | file.list/view/download/upload/update/delete/share | Owner, recipient, project, department or explicit document workflow |
| Delegation | authority.delegate.create/revoke; authority.approval.execute | Delegator ceiling, domain, resource, delegate and effective period |

Action permissions are independent: view does not imply create; create does not imply approve; approve does not imply execute; execute does not imply reverse. A generic manage grant must not replace separately sensitive actions.

### 11.4 Role × permission × data-scope matrix

| Role | Workspace / Launcher | Portal | Calendar | Governance | Finance | Admin / HR / AI | Organization / Projects | Audit / Files |
|---|---|---|---|---|---|---|---|---|
| super_admin | System diagnostics and administration, audited | Support only through explicit system grant | System support | System support | Break-glass only, separately approved and logged | System administration; HR/AI still require explicit grants/readiness | System operations, audited | Audit trail; file access case-specific |
| platform_admin | Platform configuration and launcher registry | Deny | Platform configuration only | Platform configuration only | Deny | Platform-scope administration only | No tenant business records | Platform audit evidence; no tenant file browsing |
| tenant_admin | Tenant dashboard and application assignments | No personal shareholder records by default | Tenant calendar administration | Configuration only where explicitly granted | Entry only; no ledger/journal/report by default | Tenant user/role/access administration; HR private records and AI tools separately gated | Tenant configuration with explicit permissions | Tenant access audit; files by workflow |
| manager | Own/assigned team dashboard and tasks | Published audience and own-linked records | Assigned team/department events | Assigned body/meeting only | Personal records plus separately granted project/operational finance; no ledger/journal by default | No Admin; HR only explicit workforce grants; no AI administration | Assigned department and project membership | Assigned documents; no audit mutation |
| cfo | Finance dashboard and own profile | Deny | Deny | Deny | Corporate Finance in assigned legal entities; journal actions require maker/checker, limits and audit | No Admin/HR/AI by role alone | Project budget/cost only with separate scope and Finance grants | Finance evidence; no audit finding modification |
| hr_manager | HR/workforce dashboard | Deny | Assigned HR events | Deny | Deny | HR lifecycle in assigned tenant/entities; sensitive fields/payroll segmented | Organization view for HR; no project control | HR documents in scope; no audit editing |
| shareholder | Own dashboard/profile and audience | Own shares, certificates, wallet, loans, statements and own proxy | Own/eligible published events | Shareholder-safe published content and own proxy only | Personal transactions and own records only | Deny | Deny | Own/recipient documents; own notifications |
| board | Board dashboard and own profile | Own linked shareholder records only | Board/assigned meetings | Board-specific records, deliberations, votes and approvals only under valid authority | Personal transactions and own records only; no corporate ledger/accounts/reports/payments/settlement | Deny | No administration unless separately delegated | Board-authorized records; no tenant-wide file listing |
| president | Board/President dashboard | Own linked shareholder records | Chair/Board events by assignment | Chairing and Board actions within adopted authority/quorum/delegation | Corporate actions only with separate grants and approval ceiling | No Admin/HR/AI by role alone | Executive/Board scope only when assigned | Board records; audit read only if separately granted |
| secretary | Secretary dashboard and own profile | Own linked shareholder records | Assigned meeting logistics | Meeting preparation, minutes and publication; no Board vote or committee administration unless separately granted | Deny corporate Finance; own personal records only if independently granted | Deny | Assigned governance/organization scope | Assigned meeting documents only |
| cashier | Cashier operational dashboard | Deny | Deny | Deny | Settlement execution only for assigned eligible transactions/limits; no journal, ledger, mapping/payable approval or reports | Deny | Deny | Transaction evidence only |
| ceo | Executive dashboard | Own linked shareholder records | Executive events by assignment | Executive oversight and delegated actions; no automatic Board vote | Corporate actions only through separate grants/thresholds | No Admin/HR/AI by role alone | Company/portfolio only with active executive scope | Executive evidence by audience; no audit editing |
| coo | Operations dashboard | Deny | Assigned operational events | Deny | No corporate Finance | No Admin/HR/AI | Active executive unit scope and assigned projects; no tenant-wide structural changes | Assigned operational documents |
| auditor | Audit workspace | Deny | Engagement schedule only | Read-only evidence if in engagement | Read-only Finance evidence only with explicit grant; no source mutation | No Admin/HR/AI | Read-only evidence within engagement and period | Read-only scoped evidence; findings require separate workflow grants |
| committee | Committee dashboard while mandate active | Deny | Assigned committee meetings | Committee records/actions within mandate; no Board powers or general committee administration | Personal transactions and own records only | Deny | Deny | Mandate-scoped documents; own notifications |
| employee | Own dashboard/profile/tasks | Deny | Own/assigned events | Deny | Personal transactions and own records only | Own HR self-service only | Own department published info and assigned project tasks | Own/assigned documents; no audit |
| department_head | Own dashboard and department widgets | Deny | Assigned department events | Deny | No corporate Finance | No HR private records/Admin/AI | Assigned department and descendants; no structural administration | Department-authorized documents |
| committee_chair | Committee dashboard while mandate active | Deny | Assigned committee meetings | Chair-specific agenda and decisions only where mandate permits | Deny corporate Finance | Deny | Deny | Committee mandate records only |

Resource-scoped assignment profiles:
- department_coordinator: Workspace/Launcher only; department work, schedule and report permissions for one active department; cannot appoint department heads, change structure, approve budgets or grant permissions.
- project_manager: Workspace/Launcher only; project/team/task/milestone/document/risk actions for the named project. Budget/cost permissions are separate.
- project_coordinator: Workspace/Launcher only; task, schedule, milestone-status and approved-document coordination for the named project; no team appointment, budget approval, payment, settlement or journal authority.

### 11.5 Personal Finance boundary

shareholder, committee, board and employee receive app.finance.access only together with the personal Finance permission family. Permitted operations are limited to their own transactions, wallet, statements, receipts and eligible self-service requests.

The API derives owner from authenticated principal and resolves the personal account/relationship server-side. Client-supplied user_id, owner_id, shareholder ID, wallet ID, account ID, tenant ID or legal-entity ID cannot widen results. Every read and mutation rechecks ownership and active tenant relationship.

These four roles must not receive finance.entity.*, finance.account.*, finance.period.*, finance.journal.*, corporate finance.report.view, finance.payment.*, finance.settlement.*, finance.governance_settlement.* or project-finance approval grants by virtue of personal Finance entry. Personal create/update/submit is allowed only where a corresponding self-service endpoint exists.

### 11.6 Precedence and deny rules

1. Deny overrides allow; narrower scope overrides broader scope.
2. Platform entry, feature/action permission and data scope are independent mandatory checks.
3. Multiple roles combine only grants attached to each active assignment's own scope. One assignment cannot widen another.
4. Explicit deny, suspension, expiry, revoked membership, invalid mandate, missing assignment or ambiguous owner blocks access.
5. Delegation cannot exceed delegator authority, domain, resource, approval ceiling or effective period.
6. Approval, posting, reversal, settlement and payment execution are distinct. Enforce maker/checker and prohibit self-approval where required.
7. System administrators use named, time-bounded, audited break-glass for exceptional business-domain access.
8. API resolves principal, tenant, legal entity, assignment, owner, recipient, audience and resource scope from trusted server state. Browser selectors cannot confer authority.
9. App guards, launcher visibility and disabled controls mirror API decisions; they never replace API policies.

### 11.7 API and App obligations

- API owns permission catalogue, canonical role catalogue, role grants, route-to-permission map, policy checks, scope resolution and authorization audit.
- App consumes the same slugs and matrix, gates routes/actions, hides unauthorized navigation and handles denied/unavailable states without leaking protected data.
- Existing semantically identical permission slugs remain canonical. New permissions must be registered before grants reference them. Unknown slugs must fail contract validation, not be silently ignored.
- Role reconciliation is idempotent; domain seeders preserve grants owned by other domains; grant/revocation changes invalidate permission caches.
- API and App copies of this document are byte-identical. The App exact-SHA workflow checks out an immutable API commit and compares documents byte-for-byte.
- Tests enumerate every role/platform allow/deny cell, permission allow/deny groups, cross-tenant isolation, own-record isolation, recipient isolation, mandate/assignment expiry, legal-entity isolation, delegation limits and maker/checker boundaries.
- Permission vocabulary does not prove route/UI/workflow implementation. Unimplemented features remain unavailable.


### 11.8 Admin Console authorization matrix management

The existing Admin Identity & Access Console is the operational editor for the canonical role and permission matrix. It is API-backed; it is not a client-side source of authorization truth.

Supported operations:
- Browse the platform role catalogue and the active permission catalogue, including application-entry permissions, catalogue scope, and policy-derived data-scope labels.
- Create and edit custom platform roles. Canonical role definitions are protected from metadata edits; the `super_admin` role is immutable.
- Assign and revoke platform roles for users. Administrators cannot change their own role assignments, assign the protected `super_admin` role, or delegate a role containing permissions they do not hold.
- Propose role permission grant/revocation changes as numbered change-set versions. The API snapshots the previous and proposed permission IDs and the scope metadata at proposal time.
- Require a different authorized administrator to approve a proposal. The proposer cannot approve or publish their own proposal.
- Publish only an approved, non-stale proposal. The API compares the current role grants to the captured before-snapshot and rejects stale proposals instead of overwriting concurrent changes.
- Record role creation, metadata changes, role assignments/revocations, proposals, approvals and publication in append-only platform audit logs with actor, reason, resource and before/after evidence.

Delegation and protection rules:
1. The acting administrator may grant only permissions they currently hold; removals do not grant new authority.
2. System permissions (`is_system=true`) cannot be added or removed through the matrix editor.
3. `super_admin` cannot be edited or assigned through this console.
4. Matrix management and approval are separate permissions. `platform_admin` may view and propose; approval is reserved for a separately authorized approver.
5. User role assignment is a separate audited operation and is not implied by editing a role's permissions.
6. The API is authoritative for every mutation. UI state, disabled controls, role names and client-supplied actor IDs never authorize an operation.

Data-scope configuration boundary:
- The editor displays each permission's catalogue scope and policy-derived data-scope class (for example own-record, mandate, department, tenant or global).
- Data scope is not an arbitrary client-editable string. It remains bound to the domain policy and its server-side query/object checks. A scope is not configurable until the consuming domain provides a validated server-side scope policy and tests for that scope. This prevents a console change from turning an own-record permission into tenant-wide access.
- The current editor therefore configures role-to-permission grants and custom role metadata, while displaying data scopes as enforced policy metadata. Editable domain scope profiles remain a release blocker where required by the business matrix.


### 11.9 Release acceptance

- [ ] Canonical role profiles and legacy alias behavior match this section.
- [ ] Every role/platform cell has an API allow/deny test.
- [ ] Admin Identity & Access provides API-backed custom role management, user role assignment, permission matrix proposals, independent approval, stale-version protection, publication and audit history.
- [ ] Delegation, protected roles/system permissions, data-scope metadata, revocation and audit history have automated regression coverage.
- [ ] Editable data-scope profiles are implemented only where the consuming domain policy enforces them server-side; unsupported scopes remain immutable.
- [ ] Every protected route and endpoint maps to a registered permission and scope policy.
- [ ] Personal Finance for shareholder, committee, Board and employee is own-record only; corporate Finance grants are absent.
- [ ] Committee and Committee Chair require a valid active mandate.
- [ ] CFO journal operations retain maker/checker, ceilings, immutable posting and linked reversal controls.
- [ ] HR sensitive fields, payroll, audit evidence, files and AI tool execution have independent permissions and scopes.
- [ ] API and App matrix copies are byte-identical at immutable exact SHAs.
- [ ] API PHPUnit/MySQL and App type-check, contract tests, builds and browser authorization checks pass on the exact pair.
- [ ] All relevant logs, JUnit, skipped-test inventories and artifacts are inspected.

**This contract does not authorize production migrations, production seeding, merge, deployment or activation of unimplemented platforms.**
