# ARNA Calendar A3.1 — Dashboard API implementation progress

Status: **IMPLEMENTED — source verification passed; refreshed head verification pending**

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

## Exact-SHA verification history

The source implementation and test repairs were verified on API SHA `42075c3eaa931ecd7992cd9a635771c5560f3175`:

- Push full PHPUnit, disposable MySQL migration, and exact-SHA verification: all successful.
- PR full PHPUnit, clean-install MySQL, exact-SHA verification, and D08/Calendar MySQL regression: all successful.
- Full PHPUnit JUnit: 2,451 tests, 10,538 assertions, zero failures, zero errors, 38 environment-specific skips.
- D08 + Calendar MySQL regression: 39 tests, 301 assertions.
- Clean-install Calendar tenant/lifecycle/recurrence/concurrency group: 151 tests, 549 assertions; migrations, repeatability, seeding and backup/restore checks passed.
- The only failed PR check was the retired A3.3.1 PR #305 rebase workflow, which failed at checkout of its deleted hard-coded branch before running any rebase or test step. That obsolete workflow has now been removed from `main` in commit `047b20dc410a106148d925e958d2a753b339252d`.
- This progress-document refresh changes no PHP source. CI must still complete on the resulting new head SHA before PR #341 can be considered review-ready.

## Boundaries

No production migrations, seeding, deployment or PR merge are part of this increment. PR #341 remains draft until the refreshed exact-SHA checks are complete and its A3.0 dependency PR #340 is merged and the stack is reconciled.

## Source adapters added after the initial dashboard increment

- **D08 Task deadlines / overdue:** CalendarTaskDeadlineAdapter requires task.view and delegates visibility to the owning TaskService. The projection is read-only and applies the existing tenant plus creator/assignee visibility rules.
- **Notifications / reminders:** CalendarNotificationReminderAdapter reads recent Calendar-category items from the canonical tenant/user-scoped NotificationService inbox and pending reminder rows from the Calendar reminder outbox. Delivery and retry behavior remain owned by CalendarReminderDispatcher.
- **Organization activity:** CalendarOrganizationActivityAdapter requires organization.unit.view and projects append-only organization_audit_events for units in the active tenant, splitting exact team and department unit types. It omits before/after payloads and free-form audit reasons from the dashboard.
- The dashboard now exposes notifications, reminders, team_activity and department_activity as source-backed collections with explicit per-source availability.
- New tests cover Task adapter permission denial/success, Calendar reminder and notification projection, and Organization activity permission/type scoping.

## Remaining source boundaries

- **Pending approvals:** no generic approver policy has been established for a cross-domain dashboard. Keep unavailable until each owning workflow provides an authorized pending-approval projection; do not infer approver authority.
- **Project milestones, plan checkpoints, performance checkpoints:** no verified owning-domain source tables/services were found in the current API repository. Keep unavailable rather than introducing duplicate records or synthetic data.
