# ARNA Calendar A3.1 — Dashboard API implementation progress

Status: **IN PROGRESS — exact-SHA verification pending**

Base contract: `ARNA_CALENDAR_A3_0_APPLICATION_AND_API_CONTRACT_FREEZE.md`  
A3.0 application/access gate: verified on API SHA `a0b03d2b817a2eeee2c113feab74f90698811070` and App SHA `40b63219fea91e819101e486657c5ae4b0eea4f8`.

## Implemented in this increment

- Added `GET /api/calendar/dashboard` inside the authenticated, password-change-enforced, active-tenant middleware group.
- Required `calendar.view`; the endpoint does not grant or infer any additional permission.
- Accepts optional ISO date bounds and IANA timezone; defaults to the current Addis Ababa civil day through a 30-day window.
- Aggregates actor-visible Calendar events, current appointments and pending invitations through existing tenant-scoped Calendar services.
- Returns all frozen dashboard sections and counts, with explicit source availability metadata.
- Does not synthesize Tasks, approvals, team/department activity, project milestones, plans, performance or reminders when their authorized source adapters are not yet connected.
- Applies the requested timezone to timed event grouping and treats all-day dates as civil dates rather than UTC instants.

## Verification to complete

- Full PHPUnit and focused Calendar HTTP authorization/contract tests on the exact A3.1 API head SHA.
- MySQL clean-install / migration regression on the exact A3.1 API head SHA.
- Confirm no regression in existing Calendar, appointment, recurrence, invitation and reminder tests.
- Review source availability and payload compatibility before the App consumes the endpoint.

## Boundaries

No production migrations, seeding, deployment, PR merge or changes to `main` are part of this increment. The A3.1 PR remains draft until exact-SHA evidence is complete.

## Source adapters added after the initial dashboard increment

- **D08 Task deadlines / overdue:** CalendarTaskDeadlineAdapter requires task.view and delegates visibility to the owning TaskService. The projection is read-only and applies the existing tenant plus creator/assignee visibility rules.
- **Notifications / reminders:** CalendarNotificationReminderAdapter reads recent Calendar-category items from the canonical tenant/user-scoped NotificationService inbox and pending reminder rows from the Calendar reminder outbox. Delivery and retry behavior remain owned by CalendarReminderDispatcher.
- **Organization activity:** CalendarOrganizationActivityAdapter requires organization.unit.view and projects append-only organization_audit_events for units in the active tenant, splitting exact team and department unit types. It omits before/after payloads and free-form audit reasons from the dashboard.
- The dashboard now exposes notifications, reminders, team_activity and department_activity as source-backed collections with explicit per-source availability.
- New tests cover Task adapter permission denial/success, Calendar reminder and notification projection, and Organization activity permission/type scoping.

## Remaining source boundaries

- **Pending approvals:** no generic approver policy has been established for a cross-domain dashboard. Keep unavailable until each owning workflow provides an authorized pending-approval projection; do not infer approver authority.
- **Project milestones, plan checkpoints, performance checkpoints:** no verified owning-domain source tables/services were found in the current API repository. Keep unavailable rather than introducing duplicate records or synthetic data.
