# ARNA Unified Platform — API Identity and Application Contract

**Status:** A1 FROZEN — subject to A2 read-only reconciliation  
**Version:** 1.0.0  
**Companion specification:** `arna-app/docs/ARNA_UNIFIED_ENTERPRISE_PLATFORM_A1_v1.0.md`

## 1. Authority

The ARNA API remains authoritative for identity, sessions, active accounts, organization/tenant scope, roles, permissions, application registry, authorization decisions and audit records. Frontend visibility is never a security boundary.

## 2. Trusted application origins

The authenticated first-party SPA set is exactly:
- `https://app.maalearna.com.et`
- `https://admin.maalearna.com.et`
- `https://finance.maalearna.com.et`
- `https://portal.maalearna.com.et`

The public `https://www.maalearna.com.et` origin is public and is not added to the stateful authenticated SPA allow-list merely because it shares corporate branding.

A2 must verify the actual production scheme, ports, CORS configuration, Sanctum stateful domains, session cookie domain/name/path, proxy HTTPS detection, CSRF cookie behavior, session driver, and all current origin allow-lists before any change.

## 3. SSO security contract

- Preserve one central authentication authority and the existing ARNA login flow.
- Extend the existing ARNA SSO mechanism: the API issues a revocable Sanctum personal-access token in the HttpOnly `arna_sso_token` cookie scoped to the approved parent domain. This is a custom token-cookie bridge, not a shared Laravel web-guard session.
- The SSO token cookie must be HTTPS-only, Secure, HttpOnly and configured with the existing SameSite=Lax policy, subject to exact production verification. The separate Sanctum XSRF-TOKEN cookie is intentionally readable by the SPA and is not the authentication credential.
- Use a parent-domain cookie only if the security assessment confirms it is required and safely scoped; do not broaden cookie scope to unrelated domains.
- Credentialed CORS must enumerate exact trusted origins and must never use wildcard origins.
- Stateful requests must pass CSRF validation. State-changing requests must not be made cross-origin through unsafe GET semantics.
- Rotate session identifiers at authentication and privilege elevation; enforce expiry, logout/revocation and account-disable behavior across applications.
- Never put session IDs or bearer credentials in URLs, browser storage, logs, analytics or launcher links.
- Enforce authorization on every API endpoint and domain policy, regardless of frontend route visibility.

## 4. Application registry contract

Each application record must provide, at minimum:
- stable slug and canonical domain;
- Amharic and English display names and descriptions;
- active/disabled lifecycle state;
- frontend readiness state;
- icon/category/display order;
- launch route/metadata where needed;
- any domain-specific authorization policy reference.

The effective launcher catalogue is the intersection of active applications, frontend-ready applications, valid launch targets and the authenticated user's effective permissions and organization/tenant scope. The API must not expose secrets or internal configuration in launcher responses.

The current Finance catalogue entry is explicitly marked `is_frontend_ready=false`; it must remain unavailable for launch until the frontend and end-to-end readiness criteria are met. A2 must reconcile Admin, Portal, Workspace and Public catalogue definitions and avoid duplicate ownership of metadata.

## 5. Authorization and audit

- Keep the existing RBAC and policy model authoritative; no parallel role tables or implicit direct user grants.
- Application access, navigation access and business-action permissions are distinct decisions.
- Organization/tenant scope must be applied to every relevant query and mutation.
- Privileged user/role/permission changes and consequential financial actions must preserve existing approval requirements and audit trails.
- Application registry metadata cannot grant permissions.
- Denials must fail closed and produce appropriate audit/security telemetry without leaking sensitive information.

## 6. Required verification matrix

- Anonymous request to each authenticated application API is rejected or redirected through the established login flow.
- One login at any approved authenticated host permits navigation to other approved hosts without another login.
- The public www host receives no internal session privilege by default.
- Untrusted sibling/subdomain origin is rejected by CORS and stateful-origin validation.
- Missing/invalid CSRF token blocks state-changing requests.
- Logout, session revocation, account disable and expiry take effect across all authenticated hosts.
- Users see only active, ready applications they are authorized to access.
- Directly requesting a hidden application's route/API is denied without the corresponding permission.
- Cross-tenant access is denied even when a user knows another record's identifier.
- Privileged changes preserve approval and audit controls.

## 7. Delivery boundary

This document freezes the intended contract only. A2 is read-only. Any implementation must follow the companion frontend specification, exact-main reconciliation and separate A3/A4/A5 gates. No production configuration, secrets, database state or deployment target is changed by this specification.
