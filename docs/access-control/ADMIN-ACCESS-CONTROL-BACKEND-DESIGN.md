# ARNA Central Access Control — Backend Design

Status: implementation contract for A3
Branch: `a3/access-control-management-20261217`
Base: API PR #369 head `c1bc9f7cfb965b6f2597945ef0715596ea0b8324`

## 1. Authority and invariants

Administration is the central management surface, but authorization is enforced by the API and each destination application. Frontend visibility is never an authorization boundary.

1. Every authenticated, active user with active tenant membership may use the Application Launcher. Launcher access is a platform baseline, not an optional business-role grant.
2. The Launcher lists only active applications that are frontend-ready and authorized for the current user and tenant.
3. Each destination API independently enforces application, feature, action, tenant, and record-level authorization.
4. Tenant boundaries, record ownership, separation of duties, and mandatory security policies cannot be overridden by ordinary role grants or user grants.
5. Role-based grants are the default. User-level grants and denials are exceptions with reason, actor, timestamps, optional expiry, and audit history.
6. Changes to roles, assignments, overrides, application availability, or permissions invalidate effective-access caches.
7. Seeder execution creates missing canonical catalogues/defaults but must not overwrite administrator-managed assignments or custom roles.
8. No access-management operation changes production data outside normal authenticated API requests.

## 2. Authorization resolution

Resolve access in this order:

- Deny if account is inactive, tenant membership is inactive, tenant context is invalid, or the target application is inactive/not frontend-ready.
- Enforce mandatory system policies and record/data-scope constraints.
- Collect grants from all active assigned roles in the current tenant/platform scope.
- Apply active direct user grants.
- Apply active direct user denials as the final user-specific override.
- Apply mandatory separation-of-duties and ownership constraints last; these are non-overridable.
- Deny by default when no effective grant exists.

A direct user denial overrides role and direct grants. A direct user grant cannot bypass tenant boundaries, ownership, restricted shareholder data, or reserved system permissions. Platform-wide roles must not implicitly authorize company financial approvals.

## 3. Data model changes

Reuse the existing `roles`, `permissions`, `role_has_permissions`, `user_has_roles`, `user_has_permissions`, `platform_applications`, and `audit_logs` tables.

Add migration(s) for:

### 3.1 User permission override metadata

Extend `user_has_permissions` with:
- `effect`: enum/string `allow|deny`, default `allow`
- `tenant_id`: nullable tenant FK/context
- `reason`: nullable text, required by API for new overrides
- `starts_at`: nullable timestamp
- `expires_at`: nullable timestamp
- `revoked_at`: nullable timestamp
- `revoked_by`: nullable user FK
- `approval_reference`: nullable string
- `updated_by`: nullable user FK
- preserve `assigned_at` and `assigned_by`

Backfill existing rows to `effect=allow`. Enforce unique active override per user, permission, and tenant context in service logic (portable MySQL index strategy).

### 3.2 Role assignment metadata

Extend `user_has_roles` with:
- `tenant_id`: nullable tenant FK/context
- `starts_at`, `expires_at`, `revoked_at`
- `revoked_by`, `reason`, `approval_reference`
- preserve `assigned_at` and `assigned_by`

Existing rows remain active and permanent after migration. Expired/revoked assignments are ignored by effective-access resolution.

### 3.3 Role permission assignment metadata

Extend `role_has_permissions` with:
- `tenant_id` where tenant-specific role configuration is supported
- `assigned_by`, `reason`, `updated_at` where compatible with existing pivot conventions

Do not change existing role/permission IDs or slugs.

### 3.4 Audit

Use the existing append-only `audit_logs` service/table. Record before/after values and actor, tenant, request ID, IP, user agent, target type/id, reason, and approval reference. Never log passwords, tokens, or unnecessary sensitive record data.

## 4. API surface

All endpoints are under `/api/admin/access`, require Sanctum authentication, active tenant membership where tenant-scoped, `app.admin.access`, and a specific access-management permission. Platform-only endpoints must use a separate explicit platform scope. Do not rely on UI hiding.

### Overview and catalogue
- `GET /overview` — counts, pending approvals, expiring assignments, recent changes.
- `GET /applications` — registry, active/readiness status, permission counts.
- `PATCH /applications/{application}` — update active/readiness/display metadata; readiness changes require deployment evidence/reference.
- `GET /permissions` — searchable, filterable canonical permission catalogue.
- `GET /permissions/{permission}` — permission detail and role/user usage.
- `POST /permissions` — create tenant-scoped custom permission only; system catalogue slugs are immutable.
- `PATCH /permissions/{permission}` — update display metadata/active state; cannot mutate a system slug or silently remove in-use permission.

### Roles
- `GET /roles` — list roles and assignment/permission counts.
- `POST /roles` — create custom role within actor's authorized scope.
- `GET /roles/{role}` — role detail, assigned permissions, assigned users.
- `PATCH /roles/{role}` — edit name, description, scope, active state.
- `PUT /roles/{role}/permissions` — replace the role permission set transactionally; validate permission scope and protected exclusions; audit diff.
- `POST /roles/{role}/duplicate` — clone a role's configurable grants without copying system identity.
- `GET /roles/{role}/effective-preview` — preview permission effects without changing state.

### Users and assignments
- `GET /users` — searchable user list within authorized tenant scope.
- `GET /users/{user}/access` — roles, direct overrides, effective permissions, application destinations, scope explanations.
- `PUT /users/{user}/roles` — transactional role assignment set; supports starts_at, expires_at, reason, approval reference.
- `POST /users/{user}/overrides` — add allow/deny override with reason, optional expiry and approval reference.
- `DELETE /users/{user}/overrides/{override}` — revoke, never hard-delete.
- `POST /users/{user}/access-preview` — simulate proposed roles/overrides and return effective access without persisting.
- `POST /users/{user}/access-revoke` — emergency revocation of active overrides/assignments or session tokens subject to explicit scope and audit.

### Auditing and review
- `GET /audit` — tenant-scoped access change history with filters.
- `GET /reviews/expiring` — assignments/overrides expiring soon.
- `POST /reviews/{assignment}/renew` — renew with reason and approval reference.
- `POST /reviews/{assignment}/revoke` — revoke with reason.

All mutation endpoints use FormRequest validation, policies, DB transactions, explicit tenant scoping, optimistic concurrency where practical, and audit writes in the same transaction.

## 5. Permission naming and catalogue shape

Keep existing slugs canonical. Group permissions by:
- application: `app.finance.access`
- module/resource: `finance.journal.view`
- action: `finance.journal.post`
- data scope: a separate policy/scope definition, not an invented broad permission wildcard.

The catalogue UI may display a hierarchy (Application → Module → Feature → Action), but the stored slug remains the authoritative stable identifier. Do not generate permission slugs from labels at runtime.

The Launcher baseline is resolved by authenticated active tenant membership and is not dependent on an optional business-role grant. Existing `app.launcher.access` may remain as a compatibility/catalogue marker but must not block valid users from Launcher.

## 6. Required security controls

- No wildcard grant may include reserved finance approval, governance, identity verification, shareholder-private-data, or platform security permissions.
- Protect last active platform administrator and last authorized tenant administrator from accidental removal.
- Require step-up confirmation/approval for platform-wide grants, financial approval authorities, user denials affecting privileged accounts, and emergency revocation.
- A user cannot grant permissions to themselves or assign permissions beyond their own delegation ceiling.
- A tenant administrator cannot mutate platform roles or another tenant's users.
- Shareholder policies are owner-scoped at query/service level; changing record IDs must not reveal another shareholder's data.
- API returns 403 for authenticated but unauthorized callers and 401 for unauthenticated callers.
- Return `Cache-Control: private, no-store` for access and user-security responses.

## 7. Acceptance tests

1. Every active authenticated tenant member can access Launcher without a role-specific launcher grant.
2. Launcher only lists active, frontend-ready, authorized applications.
3. Direct URL/API access is denied when application permission is absent.
4. Role permission updates take effect and invalidate cached effective access.
5. Multiple roles union their grants, subject to direct denials and mandatory policy constraints.
6. Direct user denial overrides role grant; direct user grant cannot bypass mandatory restrictions.
7. Expired and revoked assignments/overrides are ignored.
8. Cross-tenant role/user/permission mutation is denied.
9. Shareholder cannot read another shareholder's records by altering IDs.
10. Finance app access does not imply journal posting or approval authority.
11. Audit log captures actor, target, tenant, reason, before/after, and request metadata.
12. Seeder reruns preserve administrator-managed role assignments and custom roles.
13. Last administrator protection and delegation ceiling work.
14. Public corporate website remains outside authenticated SSO and Launcher destinations.

## 8. Delivery sequence

A3.1 schema and resolver → A3.2 API controllers/policies/audit → A3.3 Administration pages → A3.4 cross-app authorization integration → A4 exact-SHA tests and independent review. Keep deployment blocked until all gates pass. Production migrations/seeding remain the user's Plesk responsibility.
