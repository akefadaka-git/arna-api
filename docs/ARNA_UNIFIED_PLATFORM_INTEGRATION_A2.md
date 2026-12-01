# ARNA Unified Platform — API Integration Reconciliation (A2)

**Status:** A2 RECONCILED — API-side identity/SSO implementation baseline  
**Companion:** `arna-app/docs/ARNA_UNIFIED_FIVE_HOST_INTEGRATION_A2.md`

## 1. API authority

The ARNA API remains the sole authority for identity, account status, tenant scope, application registry/readiness, application access, roles, permissions, domain policies, audit and token revocation. The App is a presentation and routing client, not an authorization authority.

## 2. Authenticated and public origins

The four authenticated SPA hosts are exactly:
- `https://app.maalearna.com.et`
- `https://admin.maalearna.com.et`
- `https://finance.maalearna.com.et`
- `https://portal.maalearna.com.et`

The public website `https://www.maalearna.com.et` remains a public CORS origin only. It must not appear in `SANCTUM_STATEFUL_DOMAINS`. The current production preflight enforces exactly the four authenticated SPA hostnames and separately validates the broader nine-origin HTTPS CORS allow-list.

## 3. SSO mechanism — preserve, do not replace

Preserve the existing custom ARNA Sanctum token-cookie bridge. The API issues a revocable personal-access token in the HttpOnly `arna_sso_token` cookie scoped to the approved parent domain. This is not a shared Laravel web-guard session. The token is never exposed to JavaScript, browser storage, URL parameters, logs or analytics.

The browser-managed cookie restores identity through the existing authenticated API bootstrap (`GET /api/user`) on each approved SPA. Preserve CSRF validation, exact Origin checks against both CORS and Sanctum stateful lists, Secure/HttpOnly attributes, approved SameSite policy, expiry, rotation, revocation, logout propagation and account-disable behavior. CORS permission alone does not confer stateful authentication or API authorization.

## 4. Application access and permission boundaries

- Application access, route access and domain/business-action permissions are distinct.
- The API application registry's active/readiness state and the user's effective application access determine launcher eligibility.
- The API independently enforces all route and domain permissions; hiding a link is not enforcement.
- Finance application access does not imply `finance.entity.view` or any financial action permission.
- Administration requires its own application access and privileged action permissions.
- Tenant/organization scoping applies to every relevant query and mutation.
- Existing role grants are preserved; this integration must not add direct grants, infer access from job titles or widen permissions to satisfy frontend visibility.

## 5. Verification required

1. Login succeeds at each of app/admin/finance/portal and establishes the shared HttpOnly cookie only after successful authentication (including MFA completion where applicable).
2. Each sibling SPA can bootstrap `GET /api/user` without a JavaScript-readable bearer token.
3. Logout/revocation/expiry/account disable are reflected on all four hosts.
4. Public `www` is excluded from Sanctum stateful origins; anonymous public requests do not require employee identity.
5. Untrusted sibling origin, missing/invalid CSRF and unauthorized application/route/action requests fail closed.
6. Cross-tenant access remains denied.
7. All results are attached to exact current API and App SHAs.

## 6. Scope boundary

This is an A2 reconciliation baseline. It does not change production environment values, secrets, database state, Plesk configuration or deployment. Any API implementation correction must be bounded, tested and committed on the existing integration branch; no merge or deployment is implied.
