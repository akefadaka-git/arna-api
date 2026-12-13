# ARNA Calendar — A3.0 application and expanded API contract freeze

Status: **FROZEN FOR A3 IMPLEMENTATION**  
Scope: Calendar application identity, Launcher access, category/event contract, ownership boundaries and dashboard query contract.  
Repositories: `akefadaka-git/arna-api` and `akefadaka-git/arna-app`.

## 1. Application identity and launch contract

- Application slug: `calendar`
- English name: `Calendar`
- Amharic name: `የቀን መቁጠሪያ`
- Launcher destination: `app.maalearna.com.et/calendar`
- Resolved URL: `https://app.maalearna.com.et/calendar`
- Application access permission: `app.calendar.access` (scope: `application`)
- In-app view permission: `calendar.view` (scope: `tenant`)
- Create/update/reserve permissions remain separate: `calendar.create`, `calendar.update`, `calendar.reserve`.

The API launcher catalogue is the application authorization source. A tile is returned only when the authenticated user has the corresponding `app.{slug}.access` permission. Calendar API requests independently enforce authenticated user, active tenant membership, tenant scope and the relevant Calendar permission. The Launcher tile is not a security boundary.

The App accepts only approved first-party destinations. Ordinary registered subdomains may target their host root. The Workspace host may target only the explicitly allowlisted `/launcher` and `/calendar` paths. Schemes, credentials, ports, query strings, fragments, encoded separators, traversal and arbitrary paths are rejected.

## 2. Least-privilege application access

Explicit Calendar application access is granted to roles already intended to use Calendar: `platform_admin`, `tenant_admin`, `manager`, `shareholder`, `board`, `president`, `secretary` and `ceo`. Existing Calendar permissions continue to determine which Calendar actions and records each role can access.

No Calendar application grant is added to `finance_manager`, `hr_manager` or `cashier` solely because those roles exist. `super_admin` retains the platform's existing wildcard behavior. Category and record authorization must never be inferred from application access alone.

## 3. Calendar category vocabulary

Canonical category keys:

- `personal`, `team`, `department`, `management`
- `finance`, `reporting`, `meeting`, `project`, `plan`, `performance`
- `company`, `public`, `religious`, `governance`
- `people`, `documents`, `operations`, `task`, `appointment`

Labels are localized by the App. Category visibility is controlled by the source record's owning-domain policy plus Calendar visibility policy. A category key does not itself grant access.

## 4. Event and projection contract

Calendar owns calendar-native events, schedules, recurrence, invitations, attendance, reminders and event lifecycle metadata. The canonical event representation must retain the existing event identifiers, tenant ownership, start/end instants, all-day and recurrence behavior, attendee links, reminders, and source links.

Expanded event metadata:

- `category`: one canonical category key.
- `visibility`: `private`, `team`, `department`, `tenant`, or `public`.
- `owner_user_id`: authenticated user or accountable owner.
- `department_id` and `team_id`: optional organizational scope references.
- `lifecycle_status`: `draft`, `submitted`, `pending_approval`, `approved`, `rejected`, `changes_requested`, `scheduled`, `published`, `completed`, or `cancelled`.
- `source_ref`: typed source-domain reference; source data remains authoritative in its owning module.

Existing status fields must be mapped through a compatibility migration/adapter rather than silently reinterpreted. Approval authority is server-resolved by category policy; submitter identity, approver identity, timestamps and decisions are audit evidence. Self-approval is prohibited wherever separation of duties applies.

## 5. Source ownership and linked projections

| Source | Calendar responsibility |
|---|---|
| Task | Display authorized task deadlines and due dates; Task remains authoritative |
| Governance | Display linked meetings, bodies and governance milestones |
| Finance | Display approved payment/period/reporting milestones; Finance remains authoritative |
| People / Organization | Display authorized staff, team and department events |
| Documents | Display review, expiry and approval milestones |
| Public Content | Display published public events and authorized publication milestones |
| Projects | Future source adapter; no project record is created or owned by Calendar |
| Reporting | Future source adapter for report periods and due dates |
| Plans | Future source adapter for plan milestones and checkpoints |
| Performance | Future source adapter for targets, reviews and checkpoints |
| Religious calendar | Curated calendar source with separate publishing authority |

Calendar source references must be tenant-bound, type-validated and re-authorized against the owning domain on every read. Calendar must not duplicate financial, project, report, plan or performance business state.

## 6. Dashboard and query contract

The first dashboard contract is a user/tenant-aware aggregate, with optional date window and timezone:

- `GET /api/calendar/dashboard?from={ISO-8601}&to={ISO-8601}&timezone={IANA}`
- `GET /api/calendar/events?category={key}&from={ISO-8601}&to={ISO-8601}`
- `GET /api/calendar/events/{eventId}`

Dashboard response sections:

- `today`, `upcoming`, `overdue`, `appointments`
- `deadlines`, `invitations`, `pending_approvals`
- `team_activity`, `department_activity`, `project_milestones`
- `plan_checkpoints`, `performance_checkpoints`, `reminders`
- `counts` grouped by category and lifecycle status.

All sections are permission-filtered before aggregation. The API returns stable resource references and navigation identifiers, not duplicated source-domain records. Empty or unavailable source domains return an empty section plus source availability metadata; the API must not synthesize business records.

## 7. Time and localization

Persist event instants in UTC. Interpret civil-day windows using the requested IANA timezone and preserve the existing Africa/Addis_Ababa / Ethiopian Calendar behavior. Gregorian and Ethiopian display values are presentation fields; they do not replace the canonical instant. Recurrence expansion must remain deterministic across daylight/timezone boundaries.

## 8. Notifications and approval integration

Calendar uses the central ARNA NotificationService and the existing reminder outbox. In-app notification persistence is distinct from external email/push/SMS delivery. Channel success is not asserted without provider delivery evidence. User notification preferences, quiet hours and frequency rules are applied by the notification delivery layer, not by a duplicate Calendar inbox.

Approval transitions are category-policy-controlled and audited. The Calendar UI may display actions, but the API is the authority for every transition.

## 9. Compatibility and implementation gates

- Preserve existing Calendar and appointment endpoints unless a versioned compatibility change is explicitly tested.
- Preserve existing Calendar event links, reminders, recurrence and attendee behavior.
- No dashboard implementation begins until this contract is accepted by API and App tests.
- No production migrations, seed execution or deployment are part of A3.0.
