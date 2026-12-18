# ARNA Policy v2 — role assignment and application-entry contract

**Status:** A3.1 implementation contract  
**Baseline:** API main `de9d95dcbcfb2497d76dacf7a768d0b3e9e18343`  
**Policy authority:** User-approved Policy v2, 2026-12-17

## Canonical RBAC relationship

- `roles`, `permissions`, `role_has_permissions`, `user_has_roles`, and `user_has_permissions` remain the canonical RBAC catalogue and grant family.
- `user_has_roles` remains the canonical user-to-role membership pivot. A scoped assignment row cannot exist without its matching canonical pivot pair.
- `user_role_assignments` is a child scope/effectivity record for that canonical assignment. It does not define a second role catalogue or replace the pivot.
- The extension carries tenant, application, department, financial entity, HR unit, governance body, position and committee/mandate context, effective dates, status, assigner, revoker, reason and approval reference.
- Legacy role pivots are backfilled. Platform administrators without an explicit platform assignment, managers without a department, Finance Manager/Cashier roles without a financial entity, HR managers without an HR unit, and committee members without an active committee mandate are suspended pending scope reconciliation.
- The role-grant seeder remains additive for domain-owned grants, then detaches a narrow, explicit Policy v2 deny-list (for example, President/Board Administration access, Manager tenant-wide task/user/file grants, and Cashier journal/report/approval grants). Unrelated domain pivots are preserved.
- Direct permission grants and deny overrides are not introduced by this work package. The existing direct-grant path remains a separately controlled capability.

## Application entry versus authority

All eligible authenticated roles receive common entry/discovery grants for Workspace, Launcher, Portal, Finance and ARNA AI, plus recipient-scoped notifications and announcements. These grants do not confer data visibility or business-operation authority.

Administration is limited to super administrator, scoped platform/tenant administrators, CEO and explicitly assigned users. President, Board, COO, Auditor and Committee do not receive Administration access by default.

Platform administrators receive broad authority only for explicitly assigned platform applications. Common app-entry grants are distinct from platform authority; a platform administrator's assignment to one platform does not block common entry to the other apps, but does not grant their data or action permissions.

Tenant administrators remain tenant-bound. Manager department, Finance financial-entity/account/period, HR unit, governance body/position, committee mandate and shareholder ownership checks remain record/action-level enforcement responsibilities; app-entry grants never replace those checks.

## Role catalogue additions and boundaries

- `coo`: tenant/organizational operational role; no implicit Administration or domain-wide data grant.
- `auditor`: read-only audit grant; no write, approval, posting, settlement, publishing or administrative grant.
- `committee`: catalogue identity only; committee authority requires an active assignment with committee, mandate and term.
- No new `cfo` slug is created. Existing `finance_manager` remains the Finance authority role.

## Launcher readiness contract

The API returns authorized active applications with their readiness state. The client renders:
- authorized + ready: actionable destination;
- authorized + not ready: visible, disabled/unavailable state;
- not authorized: omitted;
- inactive: omitted.

The Launcher application itself is not rendered as a tile. The public website remains anonymously browsable and is not an authenticated app-entry permission.

## Welcome journey

Successful authentication proceeds to the canonical Welcome host at `https://app.maalearna.com.et/welcome`, except mandatory password-change/onboarding routes. Welcome shows recipient-scoped notifications, published announcements addressed to the current user, synchronization status and a link to Launcher. Launcher then opens an authorized platform dashboard; page and record permissions remain API-enforced.

Private Welcome data is not written to persistent browser storage in this phase. In-memory data may be shown as stale if connectivity drops while the current page remains open. Persistent offline storage requires a separately reviewed device-key/encryption lifecycle before personal notifications or tenant-confidential updates can be cached across reloads.
