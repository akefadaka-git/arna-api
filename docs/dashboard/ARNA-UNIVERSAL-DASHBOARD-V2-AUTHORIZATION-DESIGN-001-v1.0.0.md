# ARNA Universal Dashboard v2 Authorization Design
Version: 1.0.0
Status: implementation contract; fail-closed
Owner architecture: Global DB01 → Executive DB02 → Platform DB08 → Application → Domain → Department/functional views.

## 1. Security invariant

The graph is a governance and navigation hierarchy, not an authorization inheritance tree. A parent being visible does not grant visibility to a child. Each node and each widget is independently authorized. The API returns only nodes whose lifecycle, projection, audience, entry permission, and scope checks all pass. Composition repeats the checks; discovery is not an authorization token.

The server owns all projection selection. Clients cannot submit a projection, tenant ID, legal-entity ID, audience profile, provider key, permission override, or public allowlist ID as authority.

## 2. Three projection classes

### 2.1 Platform projection
- Projection scope is `platform`; it is authenticated and private.
- The API requires a globally scoped active role whose slug is in the node/widget audience list, plus `AuthorizationService::hasPlatformPermission(permission, user)`.
- The permission service only accepts active platform-scope grants with NULL tenant scope. A tenant grant, active tenant, or tenant role cannot satisfy it.
- Platform projection has no tenant context. Provider context must carry `tenantId=null`. Any widget requiring tenant, legal-entity, or currency context is omitted/denied until a trusted resolver exists.
- Response cache is private/no-store and varies by principal and audience.

### 2.2 Trusted-tenant projection
- Projection scope is `tenant`, `legal-entity`, or `own-record`; it is authenticated and private.
- Tenant identity comes exclusively from `TenantContextService`, populated by trusted tenant middleware. Request body, query, route parameters, and arbitrary headers are not tenant authority.
- The user must have active membership in that resolved tenant. Node entry permission is checked through the existing `DashboardPermissionGate::hasFamilyEntryPermission`; widget permissions use `hasTenantWidgetPermission`.
- Those gates require an active role in the resolved tenant whose slug is included in the configured audience, and `AuthorizationService::hasTenantScopedPermission`. That permission method additionally rejects an explicit tenant that differs from middleware-established trusted context and only accepts tenant-scope grants.
- Legal-entity, own-record, entity-set, currency, and resource-policy filtering require authoritative domain resolvers/policies. Until a specific resolver is registered and tested, the affected widget is denied/omitted; no tenant-wide fallback is allowed.
- Response cache is private/no-store and varies by principal, tenant, entity, and audience.

### 2.3 Public-published projection
- Public scope is `public-published`, audience is `public`, classification is `public`, `public_safe=true`, and a non-empty server-owned `public_allowlist_id` is mandatory.
- The allowlist ID is matched against server configuration. A client cannot nominate or widen the allowlist.
- Manifest lifecycle must be published and node lifecycle active; publication timestamp must exist and not be in the future.
- Every widget must be public-classified, public-audience, public tenant scope, entity/resource not-applicable, permission null, and public-cacheable or private-no-store. Public-cacheable responses may contain only the already-published allowlisted projection; private-no-store is preferred when freshness or response variance requires it.
- Public requests never authenticate as a substitute for publication. Authenticated platform/tenant grants never make content public. Public responses never fall back to private nodes or private providers.
- Public providers must be explicitly registered as public-safe read-only providers. Until that registry is present, public composition returns no widget values (fail closed).

## 3. Authorization order

1. Validate the envelope against the strict v2 schema and semantic validator.
2. Reject non-active node lifecycle or non-published manifest for runtime exposure.
3. Select the projection from the server-stored envelope; reject unsupported scope/audience combinations.
4. Resolve trusted principal and, for tenant scope, trusted tenant middleware context and active membership.
5. Apply node audience and node entry permission using the existing DashboardPermissionGate and AuthorizationService methods.
6. Independently authorize each widget audience, permission, classification, and scope.
7. Resolve only server-registered providers and construct provider context from the authorized scope. Never pass request-selected provider or scope values.
8. Apply bounded execution, sanitize provider errors, and emit private/no-store or explicitly public cache headers.
9. Re-check all gates for composition and drilldown. A visible node/widget is not a grant to its descendants or drilldown route.

## 4. Mapping to existing authorization services

| Projection | Existing service path | Additional mandatory check |
|---|---|---|
| Platform | `AuthorizationServiceDashboardPermissionGate::hasPlatformWidgetPermission` → `AuthorizationService::hasPlatformPermission` | Active global role/audience; no tenant fallback |
| Trusted tenant | `hasFamilyEntryPermission` / `hasTenantWidgetPermission` → `hasTenantScopedPermission` | Trusted middleware tenant + active membership |
| Public published | No RBAC grant | Server-owned publication allowlist + public-safe provider registry |

The existing Executive Overview policy remains an additional frozen boundary for `dashboard.executive.view`; v2 must not broaden its CEO/President/Finance Manager audience or bypass it with a generic role check.

## 5. Explicit fail-closed cases

- Empty or invalid node registry: no v2 nodes are exposed.
- Unknown projection scope, audience mismatch, inactive node, unpublished manifest, missing permission, missing tenant context, inactive/missing membership, or unsupported entity/resource/currency scope: deny or omit.
- Public allowlist mismatch, non-public widget, permission-bearing public widget, private tenant/entity/resource scope, or unregistered public provider: deny or omit.
- Provider failure/timeout: return an unavailable status without leaking exception details or source records.
- A parent being visible never authorizes a child.
- No role slug is itself a permission. No application-catalog readiness flag is an RBAC grant.

## 6. Required endpoint contract

- `GET /api/dashboard/v2/nodes`: authenticated private discovery for platform and trusted-tenant projections; returns only independently authorized active nodes. Public discovery is a separate unauthenticated public-published surface.
- `GET /api/dashboard/v2/nodes/{nodeId}/composition`: re-evaluates node and widget authorization, then composes only authorized widgets.
- `GET /api/public/dashboard/v2/nodes` and `GET /api/public/dashboard/v2/nodes/{nodeId}/composition`: expose only public-published allowlisted nodes; no authenticated projection is reachable from these routes.
- All endpoints are read-only, rate-limited, private/no-store except explicitly public-cacheable publication responses.

## 7. Closure gates

Runtime contract is not complete until:
- v2 discovery and composition routes are registered with the correct middleware and response cache policy;
- configured server-side node graph is non-empty and passes graph/contract validation;
- platform, tenant, and public provider registries are explicit and server-owned;
- tests prove cross-tenant isolation, tenant-to-platform non-escalation, platform-to-tenant non-escalation, public allowlist enforcement, private-data non-disclosure, lifecycle enforcement, independent child/drilldown authorization, and fail-closed unsupported scopes;
- API and App contracts agree on status, freshness, lineage, timestamps, and node identity.

No validation workflow, merge, release, or deployment is authorized by this design document.
