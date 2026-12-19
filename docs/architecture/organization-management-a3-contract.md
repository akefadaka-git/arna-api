# Organization Management — A3 Implementation Contract

**Authority:** Owner-approved functional department catalogue (12 entries, DD 01–12) and existing Organization Domain contract.
**Status:** A3 implementation in progress; exact-SHA CI, app integration and independent review remain release gates.

## Scope

Organization Management is an extension of the existing Organization and People domains. It must not create a second person/account registry or move Governance appointments, bodies or terms out of Governance.

### Department catalogue and lifecycle

- The 12 approved catalogue entries and Amharic/English labels are immutable reference data for this release.
- Creating a department requires an active same-tenant LegalEntity binding and creates a catalogue-backed Organization unit in `pending_activation`; it does not activate a department. The entity code plus DD code generates the tenant-unique operational unit code.
- Activation requires an active LegalEntity record in the same tenant, a valid parent unit, an evidence reference supplied by the authorized actor, an activation permission, and an append-only audit event.
- Active department codes are generated from the LegalEntity code plus the approved catalogue code. The two-character catalogue code remains separately stored and stable.
- Generic Organization unit create/update endpoints cannot create or convert a unit into a department outside the approved catalogue workflow.
- The database enforces the tenant/legal-entity pair for activated units.

### Leadership, coordinators and employee transfers

- Department head and department coordinator are effective-dated Organization assignments, not global role slugs.
- Their permission sets are fixed by the server. A request cannot add arbitrary permissions to an appointment.
- Overlapping appointments of the same type in one department are rejected; prior appointments must be explicitly ended.
- Future appointments remain scheduled until their effective date and the department is active.
- Employee transfers close the source assignment and create a destination assignment in one database transaction. The employee's canonical Person identity and employment record are not recreated.
- Transfer records retain source/destination history and actor/reason audit events.

### Projects and project teams

- A project belongs to one tenant and one active owning department. It has a stable tenant-unique code, purpose, sponsor, manager, coordinator, dates, lifecycle status, optional budget metadata and audit history.
- The manager must have an effective department assignment in the owning department.
- Team membership is Person-based, tenant-verified, effective-dated and non-overlapping.
- Project members receive only the explicit allow-listed `project.*` permissions stored on their project membership. No membership grants tenant-wide access.
- Project manager/coordinator read access is limited to their own project. Team assignment requires the project manager/coordinator or a separately authorized organization permission.
- Project budget/cost permissions expose metadata only. They do not grant Finance application entry, ledger reads/writes, journal posting, payments, budget approval or settlement authority. Finance actions continue to require Finance's own permissions and legal-entity scope.

## Required verification

- Catalogue contains exactly DD 01–12 and matches the standards register.
- Pending department creation, same-tenant legal-entity activation, invalid entity rejection and audit evidence are tested.
- Generic endpoints cannot bypass catalogue creation or legal-entity activation.
- Leadership/coordinator overlap, future-effective appointment and fixed permission assignment are tested.
- Transfers are atomic, date-correct, tenant-safe and historically auditable.
- Project creation validates active department ownership and manager assignment.
- Project-team permissions are least-privilege and isolated across projects and tenants.
- Fresh disposable MySQL migration, repeat migration, API authorization tests, PHP lint, App type-check/build and exact-SHA artifact checks must pass.
- No production migration, seed, deployment or live data mutation is part of this PR.
