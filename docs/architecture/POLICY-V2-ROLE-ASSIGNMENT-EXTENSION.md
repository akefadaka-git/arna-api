# ARNA Policy v2 — role assignment and application-entry contract

**Status:** A3.1 implementation contract, reconciled to the current scoped-authorization candidate  
**API candidate baseline:** `27e3c91c553a76d6a5e6991532b51b6bd79fdab8`  
**Policy authority:** User-approved Policy v2, 2026-12-17

## Canonical RBAC relationship

- `roles`, `permissions`, `role_has_permissions`, and `user_has_roles` remain the canonical RBAC catalogue and role-membership family.
- `user_has_roles` remains the canonical user-to-role membership pivot. A scoped assignment row cannot exist without its matching canonical pivot pair.
- `user_role_assignments` is a child scope/effectivity record for that canonical assignment. It does not define a second role catalogue or replace the pivot.
- The extension carries tenant, application, department, financial entity/account/period, HR unit, governance body, position and committee/mandate context, effective dates, status, assigner, revoker, reason and approval reference.
- Legacy role pivots are backfilled. Platform administrators without an explicit platform assignment, managers without a department, Finance Manager/CFO/Cashier roles without required financial scope, HR managers without an HR unit, and committee members without an active committee mandate remain suspended until their required scope is reconciled.
- The role-grant seeder remains additive for domain-owned grants, then detaches a narrow, explicit Policy v2 deny-list. Unrelated domain pivots are preserved.
- `role_has_permissions` defines the permissions belonging to a role; effective tenant authority still requires active tenant membership and a valid, active scoped role assignment.
- `user_has_permissions` is not an authority source for tenant-scoped requests. Individual tenant permission overrides are recorded in `scoped_permission_assignments`, with tenant, subject, permission, scope, status, validity, actor and reason.
- Tenant-wide policy grants are represented by `tenant_policy_assignments`; group-derived authority requires active group membership and active group role/permission assignments.

## Application entry versus authority

Eligible authenticated roles receive common entry/discovery grants for Workspace, Launcher, Portal, Finance and ARNA AI, plus recipient-scoped notifications and announcements. These grants do not confer data visibility or business-operation authority.

Administration is limited to super administrator, scoped platform/tenant administrators, CEO and explicitly assigned users. President, Board, COO, Auditor and Committee do not receive Administration access by default.

Platform administrators receive authority only within their assigned platform scope and explicit permission set. Common app-entry grants are distinct from platform authority; assignment to one platform does not confer data or action permissions in another platform.

Tenant administrators remain tenant-bound. Manager department, Finance financial-entity/account/period, HR unit, governance body/position, committee mandate and shareholder ownership checks remain record/action-level enforcement responsibilities; app-entry grants never replace those checks.

## Role catalogue additions and boundaries

The current 18-role matrix includes the six approved additions: COO, Auditor, Committee, CFO, Department Head and Committee Chair.

- `coo`: operational leadership; no implicit Administration or domain-wide data grant.
- `auditor`: read-only audit authority; no write, approval, posting, settlement, publishing or administrative grant.
- `committee`: catalogue identity only; committee authority requires an active assignment with committee, mandate and term.
- `cfo`: Finance-specific authority remains separately scoped; no journal-posting or account-management grant by default.
- `department_head`: department-scoped authority; no tenant-wide task or user grant by default.
- `committee_chair`: committee-chair identity does not replace the active committee mandate and appointment checks.

## Launcher readiness contract

The API returns applications the central `AuthorizationService` determines the user can access, with readiness as a separate presentation state. The client renders:

- authorized + ready: actionable destination;
- authorized + not ready: visible, disabled/unavailable state;
- not authorized: omitted;
- inactive: omitted.

The Launcher application itself is not rendered as a tile. The public website remains anonymously browsable and is not an authenticated app-entry permission.

## Welcome journey

Successful authentication proceeds to the canonical Welcome host at `https://app.maalearna.com.et/welcome`, except mandatory password-change/onboarding routes. Welcome shows recipient-scoped notifications, published announcements addressed to the current user, synchronization status and a link to Launcher. The Welcome API is tenant-membership and notification-view permission gated.

Private Welcome data is not written to persistent browser storage in this phase. In-memory data may be shown as stale if connectivity drops while the current page remains open. Persistent offline storage requires a separately reviewed device-key/encryption lifecycle before personal notifications or tenant-confidential updates can be cached across reloads.
