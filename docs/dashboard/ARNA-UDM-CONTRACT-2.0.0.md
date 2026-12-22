# ARNA Universal Dashboard Management Engine — Contract 2.0.0

**Document ID:** ARNA-UDM-CONTRACT-2.0.0  
**Status:** FROZEN — normative W0 contract  
**Owner:** `akefadaka-git/arna-api`  
**Freeze date:** 2026-12-22 EAT  
**Compatibility:** schema 1.1.0 is donor-only; no silent reinterpretation.

## 1. Contract purpose

Define a typed, permission-aware discovery and composition contract for the owner-directed hierarchy:

`Global (DB01) → Executive (DB02) → Platform (DB08) → Application → Domain (D01–D30) → Department/functional`.

DB family IDs (DB01–DB30) are presentation/dashboard catalogue identifiers. D-domain IDs (D01–D30) are business-domain identifiers. They are not interchangeable. A node can reference one DB family and one D-domain only through explicit registry mapping.

## 2. Contract invariants

1. API owns registry, authorization evaluation, provider selection, scope enforcement, data classification, composition and audit.
2. App is a typed consumer/renderer. It cannot create permissions or broaden scope.
3. Every node has a stable opaque ID, explicit type, explicit parent, owner and lifecycle state.
4. Every node entry and every widget is independently authorized server-side.
5. Provider reads are projections from authoritative domain services. Dashboard endpoints never mutate business records.
6. Every value carries source/lineage, calculation version and freshness metadata.
7. Missing data is never converted to zero, fabricated or silently treated as healthy.
8. Public Site consumes a separately allowlisted public projection; it cannot discover private nodes or metadata.
9. Tenant, legal entity, application, domain and resource scope are explicit and server-derived/validated.
10. Sensitive responses use private/no-store cache semantics unless a separately reviewed safe cache policy exists.
11. Stale/out-of-order client requests must not overwrite newer context.
12. Contract evolution is additive only within a minor version; breaking changes require a new major version.

## 3. Canonical node types and identifiers

`node_type` enum:
- `global`
- `executive`
- `platform`
- `application`
- `domain`
- `department`
- `functional`

Canonical initial node IDs:
- `global:main` (DB01)
- `executive:main` (DB02)
- `platform:main` (DB08)
- `app:<registered-app-slug>`
- `domain:<Dxx>` only when an authoritative mapping exists
- `department:<stable-org-unit-id>` only after org ownership and authorization are approved
- `functional:<stable-route-or-workflow-id>`

No numeric-only IDs, display labels, URL slugs or array positions as primary identity. Every non-root node has `parent_node_id`. Root parent is null. Parent type must be valid for the hierarchy; cycles are rejected.

## 4. Canonical envelope

All API responses use:
- `schema_version`: exact contract version, `2.0.0` for this freeze.
- `request_id`: server-generated correlation ID.
- `generated_at`: ISO-8601 timestamp with offset.
- `context`: effective app, tenant, legal entity, audience and scope identifiers after server validation.
- `data`: typed payload.
- `meta`: pagination, freshness and provider diagnostics where applicable.

Do not return internal permission slugs, hidden node names or denial reasons to a caller who is not authorized to discover them.

## 5. Node manifest fields

Required:
- `node_id`, `node_type`, `parent_node_id`
- `label_key`, `description_key`
- `owner_application_slug`, optional `owner_domain_id`, optional `dashboard_family_id`
- `audience_profiles[]`
- `entry_permission`
- `lifecycle_state` (`draft|active|suspended|retired`)
- `manifest_version`
- `children_discovery` (`allowed|denied`)
- `widgets[]` (may be empty)

Optional but typed:
- `route_name` (named client route, never arbitrary executable URL)
- `icon_key`
- `layout_profile`
- `tags[]`
- `sort_order`
- `data_scope_policy`
- `public_projection_key` only for explicitly public-safe nodes.

A manifest describes capabilities. It does not grant them. Unknown permission IDs, owner slugs or provider keys fail closed.

## 6. Widget manifest

Each widget declares:
- `widget_id` (stable within node), `widget_type`
- `title_key`, optional `description_key`
- `provider_key`, `provider_contract_version`
- `permission` (independent of node entry permission)
- `audience_profiles[]`
- `data_classification` (`public|internal|confidential|restricted`)
- `scope_requirements[]` (`application|tenant|legal_entity|domain|resource`)
- `lineage` (source system, source resource, calculation version)
- `freshness_policy` (max age, refresh hint, timestamp field)
- `cache_policy` (`private_no_store` default; any shared cache requires separate security review)
- `visualization` (`metric|table|line|area|bar|stacked_bar|donut|heatmap|funnel|timeline|status|graph`)
- `layout_constraints` (min/max width/height, responsive breakpoints)
- `drilldown_route_name` (named route plus authorized params schema)
- `empty_state_key`, `error_state_key`.

No arbitrary component import, HTML, script, SQL, URL, expression or client-side permission logic is accepted from a manifest.

## 7. Composition payload and provider state

A composed node returns only authorized widgets. Each widget result contains:
- `widget_id`, `provider_key`, `provider_contract_version`
- `status`: `ok|empty|partial|stale|unavailable|timeout|error|forbidden`
- `generated_at`, `observed_at`, `fresh_until` (where available)
- `data`: typed widget-specific object or null
- `lineage`: approved source/calculation metadata
- `diagnostics`: opaque safe correlation token; no stack traces or sensitive query data.

Semantics:
- `ok`: complete successful response.
- `empty`: source succeeded and returned no records.
- `partial`: some independent sub-results failed; successful portions are identified.
- `stale`: source data exists but exceeded freshness policy.
- `unavailable`: provider disabled or unavailable.
- `timeout`: bounded execution budget elapsed.
- `error`: provider failed; safe error code only.
- `forbidden`: server authorization rejected the widget; never include its data.

A missing widget is not an implicit zero. The UI must render each status distinctly and must not claim real-time freshness unless the provider supports it.

## 8. API surface

Versioned endpoints under authenticated API:
- `GET /api/dashboard/v2/nodes` — authorized discovery; filters are hints, server re-evaluates scope.
- `GET /api/dashboard/v2/nodes/{nodeId}` — authorized node manifest and permitted child summaries.
- `POST /api/dashboard/v2/nodes/{nodeId}/compose` — bounded read-only composition for the requested widget IDs.
- `GET /api/dashboard/v2/providers/health` — only providers the caller is authorized to inspect.

The public projection is separate:
- `GET /api/public/dashboard/v2/projections/{projectionKey}` — allowlisted published data only; no authenticated/private registry discovery.

The route names above are frozen contract targets. Implementation must reconcile Laravel route naming, prefix conventions, versioning and existing route groups before adding endpoints. Do not ship unprotected placeholders.

## 9. Authorization evaluation order

1. Authenticate principal and validate password-change/session requirements.
2. Resolve active application and tenant context.
3. Verify tenant membership where tenant scope applies.
4. Verify application access.
5. Verify node entry permission and audience.
6. Resolve legal entity/domain/resource scope and policy.
7. Independently authorize each widget permission and classification.
8. Select provider and enforce its own domain policy.
9. Return only allowed payloads and safe status metadata.
10. Record sensitive admin configuration and access events.

A UI route guard is defense-in-depth only. API authorization is mandatory for every request and every widget.

## 10. Composition safety and budgets

- Read-only provider interface; no write methods in provider contract.
- Per-provider timeout, concurrency cap, response-size cap and total composition budget.
- Isolate provider failures; one failed widget must not disclose or suppress unrelated authorized widgets.
- Prevent N+1 provider fan-out and duplicate requests through request-scoped batching.
- Validate provider output against its declared schema.
- Enforce maximum child depth, node count, widget count and payload bytes.
- Request cancellation and context versioning in the client.
- Rate-limit discovery, composition and health inspection.
- Correlation IDs across API, provider and frontend diagnostics.

Initial budgets are configuration defaults to be tuned with measured A4 performance evidence; they are not hardcoded user-visible SLAs.

## 11. Caching, privacy and public projections

- Default `private, no-store` for authenticated/confidential/restricted data.
- Any cache key must include principal/role, app, tenant, legal entity, permission version, node, widget and filter scope; no cross-principal reuse.
- Never cache restricted data in shared caches.
- Public projection requires an explicit allowlist, publication state and field-level serializer. Public projection cannot query private Global/Executive/Platform nodes.
- No personal identifiers in traffic/telemetry aggregates unless a separately approved lawful purpose and retention policy exists.

## 12. Contract compatibility

- API and App both send/accept exact `schema_version`.
- Unknown major version: fail closed with explicit `UNSUPPORTED_SCHEMA_VERSION`.
- Unknown optional fields: ignore only if the major version declares forward-compatible optionality.
- Unknown node/widget/provider/permission type: reject; never render arbitrary content.
- v1.1.0 is not upgraded in place. Any temporary adapter must be explicit, tested and limited to its old private pilot surface.
- Contract changes require paired API/App schema fixtures and negative tests.

## 13. Frozen acceptance criteria

W0 is complete only when:
1. JSON Schema/OpenAPI definitions and representative fixtures validate.
2. Node parent/type/cycle and identity validation passes.
3. v1.1.0 compatibility behavior is explicit and tested.
4. Entry permission and per-widget permission negative tests pass.
5. Tenant/application/legal-entity isolation tests pass.
6. Public projection allowlist tests prove private data cannot appear.
7. Provider state/freshness/lineage semantics pass contract tests.
8. Payload, timeout, concurrency and rate limits are tested.
9. No migration, domain mutation or permission grant is introduced.
10. API and App contract fixtures are pinned to exact paired commits.

W1 is complete only when the API registry/composition engine and App renderer consume this exact v2 contract on current-main-derived isolated branches; all five application builds and cross-app privacy/access tests pass on the same recorded API/App SHA pair.

**Freeze rule:** this document is normative. Any change to required fields, enum values, authorization order, public boundary or endpoint semantics requires a documented contract change and explicit owner review. Cosmetic or implementation details that preserve wire semantics may change without a major version bump.
