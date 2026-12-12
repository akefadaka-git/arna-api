# ARNA Dashboard Runtime API v1 — Frozen W1.1 Contract

**Contract version:** 1.0.0  
**Status:** W1.1 contract frozen; OpenAPI/JSON schemas and typed provider interface/DTOs implemented. Runtime routes, registry and concrete providers remain subsequent W1 work.  
**API baseline inspected:** W0 exact-SHA candidate `6e204f1f6c4d8b8e5034610d906fda255cc1a36a`.  
**Existing API convention:** authenticated tenant-scoped routes, Sanctum authentication, `RequirePasswordChange`, ARNA success/error envelopes and `Cache-Control: private, no-store`.

## Canonical endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/dashboard/v1/families` | Discover families visible to the current principal |
| GET | `/api/dashboard/v1/families/{familyId}/composition` | Compose one authorized family |

No public endpoint is defined. Both endpoints are read-only, authenticated and rate-limited to 60 requests per minute per principal. Contract source of truth is `arna_core/src/Dashboard/Contracts/dashboard-family-runtime-v1.openapi.json`, with separate discovery and composition response-data schemas.

## Authentication, authorization and scope

- Use the existing authenticated ARNA Sanctum principal and current middleware pipeline.
- These endpoints are authenticated but are not unconditionally nested under tenant-membership middleware: the family scope policy decides whether trusted tenant membership is required or platform authorization applies.
- Family audience is evaluated server-side on every request.
- Each widget's manifest permission is re-evaluated server-side on every request using the central authorization service and current trusted tenant context; grant and revocation mutations must invalidate the authorization cache before the next request is evaluated. Do not rely on stale frontend state or client-side authorization.
- Tenant membership is verified for tenant-scoped families. Platform-scoped families require their own platform authorization.
- Tenant, legal-entity and currency context are derived from trusted server context and applicable domain policy. The client cannot choose or override tenant, legal entity, currency, audience, provider, permission or data source.
- Widget permissions that are not granted are omitted. Do not return a `forbidden` widget placeholder or its provider, source, lineage or values.
- An unknown family, a family outside the principal's audience, or a family with no currently visible widgets returns the same `DASHBOARD_FAMILY_NOT_FOUND` 404 shape. This avoids family/widget existence disclosure.
- A family requiring tenant scope with no trusted tenant returns `TENANT_REQUIRED` (400). A resolved tenant for which the principal lacks membership returns `TENANT_ACCESS_DENIED` (403).
- Provider IDs in manifests are allow-list references only. The request never chooses a provider or passes arbitrary SQL, table names or executable selectors.

## Success envelopes

Every successful response uses the existing ARNA envelope:

```json
{ "success": true, "data": { "...": "..." } }
```

Discovery data:
- `contract_version`: `1.0.0`
- `generated_at`: RFC 3339 timestamp
- `families`: stable ascending `family_id` list containing only visible families and `visible_widget_count` for visible widgets. An empty list is valid.

Composition data:
- `contract_version`: `1.0.0`
- `family_id`, `generated_at`
- family `status`: `complete`, `partial`, or `unavailable`
- `widgets`: manifest-order results for authorized widgets only.

Widget result statuses:
- `available`: fresh data; `value` required.
- `empty`: valid provider response with no applicable records.
- `not_applicable`: the widget does not apply in the resolved scope.
- `stale`: data is present but exceeds the manifest freshness threshold; `value` remains available and `freshness.is_stale=true`.
- `unavailable`: provider is not configured or cannot serve the widget.
- `error`: provider failed; only a sanitized `error_code` is exposed.

Every widget result carries `freshness` (`max_age_seconds`, nullable `observed_at`, `is_stale`) and `lineage` (`domain`, `source_key`, `calculation_version`). Raw exceptions, SQL, stack traces, internal paths and provider diagnostics are never returned in widget payloads.

Family status:
- `complete`: all widget results are `available`, `empty` or `not_applicable`.
- `partial`: at least one widget is usable (`available`, `empty`, `not_applicable` or `stale`) and at least one widget is degraded (`stale`, `unavailable` or `error`).
- `unavailable`: all visible widget results are `unavailable` or `error`.

## Typed read-only provider contract

The API-side PHP contract is defined in `arna_core/src/Dashboard/Contracts`:

- `DashboardWidgetProvider::key()` returns the stable allow-list key that must match the manifest's provider identifier.
- `DashboardWidgetProvider::provide(DashboardWidgetProviderContext)` accepts only an immutable server-resolved context. The context carries nullable tenant ID, nullable legal-entity ID, nullable ISO 4217 currency code and server-selected `asOf` time. Entity/currency scope without a tenant is rejected.
- The provider receives no HTTP request, arbitrary query parameters, authenticated user object, provider class name, SQL selector or client-supplied tenant/entity/currency selector.
- `DashboardWidgetProviderResult` permits only `available`, `empty` and `not_applicable` provider outcomes. Available results require an observation timestamp; empty/not-applicable results carry no value.
- `DashboardWidgetProviderFailureCode` exposes only `PROVIDER_TIMEOUT` or `PROVIDER_FAILED`. A missing allow-listed provider is mapped by the registry to `PROVIDER_NOT_CONFIGURED`. Internal exception messages and stack traces never cross the API boundary.
- Providers are read-only. The future registry/composition executor owns provider allow-listing, execution bounds, timeout handling, freshness classification, lineage attachment and sanitized failure conversion.

## Error envelope

All errors retain the canonical ARNA shape:

```json
{
  "success": false,
  "error": {
    "code": "DASHBOARD_FAMILY_NOT_FOUND",
    "message": "The requested dashboard family is not available.",
    "request_id": "request-id",
    "timestamp": "2026-12-13T00:00:00+00:00"
  }
}
```

Expected codes/statuses: `UNAUTHENTICATED` 401, `TENANT_REQUIRED` 400, `TENANT_ACCESS_DENIED` 403, `DASHBOARD_FAMILY_NOT_FOUND` 404, `VALIDATION_ERROR` 422 where request validation applies, rate limit 429, and sanitized `INTERNAL_SERVER_ERROR` 500. Family-level authorization failures must not reveal whether a family exists.

## Cache, determinism and compatibility

- All success and error responses: `Cache-Control: private, no-store`, `Pragma: no-cache`, and `Vary: Authorization, Cookie`.
- No shared cache, public cache, ETag or conditional response is permitted for this data.
- Discovery order is ascending `family_id`; composition widget order is manifest order.
- The API is read-only. No writes, seeding, provider registration mutation or domain side effects occur during discovery/composition.
- Provider execution is bounded and allow-listed; timeout/failure maps to the sanitized statuses above.
- Additive optional fields are reserved for a later compatible minor contract; changing required fields, status meaning, authorization semantics or endpoint paths requires a new contract version.

## Explicitly out of scope for W1.1

No controllers, routes, registry, provider adapters, production domain providers, App data-fetching client, dashboard renderer, database migration or production configuration change are included in this contract-freeze commit. These are subsequent W1 packages and must consume this frozen contract.

## Acceptance tests

- OpenAPI document parses as JSON and declares both canonical GET operations.
- Discovery and composition schemas enforce strict keys, version 1.0.0, stable IDs and enumerated states.
- Contract tests verify envelope, auth, privacy/cache headers, authorization filtering, scope derivation, error non-disclosure and no client-selected provider/scope.
- App type definitions match the same response contract.
