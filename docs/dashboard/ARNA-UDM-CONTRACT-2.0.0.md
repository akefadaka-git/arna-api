# ARNA Universal Dashboard Management Engine — Contract 2.0.0

**Document ID:** ARNA-UDM-CONTRACT-2.0.0  
**Status:** FROZEN — normative W0 wire contract  
**Owner:** `akefadaka-git/arna-api`  
**Freeze date:** 2026-12-22 EAT  
**Compatibility:** schema 1.1.0 is donor-only; no silent reinterpretation.

## 1. Purpose and hierarchy

Define a typed, permission-aware discovery and composition contract for:

`Global (DB01) → Executive (DB02) → Platform (DB08) → Application → Domain → Department/functional`.

DB family identifiers (DB01–DB30) are dashboard/presentation catalogue identifiers. Business-domain identities are a separate, versioned authoritative catalogue. Current-main evidence identifies an unresolved 24-domain constitution vs D01–D30 foundation discrepancy. The wire contract therefore does **not** freeze either domain count or D01–D30 as canonical. W0 may populate domain nodes only from an owner-approved `domain_catalogue_id` and `domain_catalogue_version`.

## 2. Contract invariants

1. API owns registry, authorization evaluation, provider selection, scope enforcement, classification, composition and audit.
2. App is a typed consumer/renderer; it cannot create permissions or broaden scope.
3. Every node has a stable opaque ID, explicit type, explicit parent, owner and lifecycle state.
4. Every node entry and every widget is independently authorized server-side.
5. Provider reads are projections from authoritative domain services; dashboard endpoints never mutate business records.
6. Every value carries source/lineage, calculation version and freshness metadata.
7. Missing data is never converted to zero, fabricated or silently treated as healthy.
8. Public Site consumes a separately allowlisted public projection; it cannot discover private nodes or metadata.
9. Tenant, legal entity, application, domain and resource scope are explicit and server-derived/validated.
10. Sensitive responses use private/no-store cache semantics unless separately reviewed.
11. Stale/out-of-order client requests cannot overwrite newer context.
12. Breaking wire changes require a new major version.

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
- `domain:<stable-canonical-domain-key>` — only from the approved catalogue version
- `department:<stable-org-unit-id>` — only after org ownership and authorization are approved
- `functional:<stable-route-or-workflow-id>`

No numeric-only IDs, display labels, URL slugs or array positions as primary identity. Every non-root node has explicit `parent_node_id`; root parent is null. Parent type must be valid and cycles are rejected.

## 4. Canonical response envelope

Every API response includes:
- `schema_version`: exact `2.0.0`.
- `request_id`: server-generated correlation ID.
- `generated_at`: ISO-8601 timestamp with offset.
- `context`: effective app, tenant, legal entity, audience and scope after server validation.
- `data`: typed payload.
- `meta`: pagination, freshness and safe provider diagnostics.

Do not return hidden node names, internal permission slugs or denial reasons to unauthorized callers.

## 5. Node manifest fields

Required:
- `node_id`, `node_type`, `parent_node_id`
- `label_key`, `description_key`
- `owner_application_slug`
- `audience_profiles[]`
- `entry_permission`
- `lifecycle_state` (`draft|active|suspended|retired`)
- `manifest_version`
- `children_discovery` (`allowed|denied`)
- `widgets[]` (may be empty)

Required for domain nodes:
- `domain_catalogue_id`
- `domain_catalogue_version`
- `owner_domain_key` (stable key in that catalogue)

Optional:
- `dashboard_family_id` (DB family, never confused with domain ID)
- `route_name` (registered client route, never arbitrary URL)
- `icon_key`, `layout_profile`, `tags[]`, `sort_order`
- `data_scope_policy`
- `public_projection_key` only for explicitly public-safe nodes.

Unknown catalogue versions, owner keys, permissions or providers fail closed. Manifest metadata describes capabilities; it does not grant them.

## 6. Widget manifest

Each widget declares:
- `widget_id`, `widget_type`
- `title_key`, optional `description_key`
- `provider_key`, `provider_contract_version`
- `permission` independent of node entry permission
- `audience_profiles[]`
- `data_classification`: `public|internal|confidential|restricted`
- `scope_requirements[]`: `application|tenant|legal_entity|domain|resource`
- `lineage`: source system/resource and calculation version
- `freshness_policy`: max age, refresh hint and timestamp field
- `cache_policy`: `private_no_store` by default
- `visualization`: `metric|table|line|area|bar|stacked_bar|donut|heatmap|funnel|timeline|status|graph`
- `layout_constraints`: dimensions and responsive breakpoints
- `drilldown_route_name`: named route plus authorized params schema
- `empty_state_key`, `error_state_key`.

No arbitrary component import, HTML, script, SQL, expression or remote URL is accepted from a manifest.

## 7. Composition payload and provider state

Each authorized widget result contains:
- `widget_id`, `provider_key`, `provider_contract_version`
- `status`: `ok|empty|partial|stale|unavailable|timeout|error|forbidden`
- `generated_at`, `observed_at`, `fresh_until` where available
- `data`: typed widget object or null
- `lineage`: approved source/calculation metadata
- `diagnostics`: opaque safe correlation token; no stack traces or sensitive query data.

Status meanings:
- `ok`: complete successful response.
- `empty`: source succeeded with no records.
- `partial`: independent sub-results failed; successful portions are identified.
- `stale`: data exists but exceeded freshness policy.
- `unavailable`: provider disabled or unavailable.
- `timeout`: bounded execution budget elapsed.
- `error`: provider failed; safe error code only.
- `forbidden`: authorization rejected; no data included.

Missing data is never an implicit zero. UI must distinguish statuses and must not claim real-time freshness unless the provider supports it.

## 8. API surface

Authenticated endpoints:
- `GET /api/dashboard/v2/nodes` — authorized discovery.
- `GET /api/dashboard/v2/nodes/{nodeId}` — authorized manifest and permitted child summaries.
- `POST /api/dashboard/v2/nodes/{nodeId}/compose` — bounded read-only composition for requested widget IDs.
- `GET /api/dashboard/v2/providers/health` — only providers caller may inspect.

Separate public endpoint:
- `GET /api/public/dashboard/v2/projections/{projectionKey}` — allowlisted published data only; no private registry discovery.

These are frozen contract targets. Implementation must reconcile Laravel route prefixes and middleware before adding endpoints. Do not ship unprotected placeholders.

## 9. Authorization evaluation order

1. Authenticate principal and validate session/password-change requirements.
2. Resolve active application and tenant context.
3. Verify tenant membership where tenant scope applies.
4. Verify application access.
5. Verify node entry permission and audience.
6. Resolve legal entity/domain/resource scope and policy.
7. Independently authorize each widget permission and classification.
8. Select provider and enforce its domain policy.
9. Return only allowed payloads and safe status metadata.
10. Record sensitive configuration and access events.

Frontend guards are UX defense-in-depth only. API authorization is mandatory for every request and widget.

## 10. Composition safety and budgets

- Read-only provider interface; no write methods.
- Per-provider timeout, concurrency cap, response-size cap and total composition budget.
- Isolate provider failures.
- Prevent N+1 fan-out through request-scoped batching.
- Validate provider output against declared schema.
- Bound depth, node count, widget count and payload bytes.
- Request cancellation and context versioning in client.
- Rate-limit discovery, composition and health inspection.
- Correlate API, provider and frontend diagnostics.

Initial budgets are configuration defaults to be tuned with measured A4 evidence, not hardcoded SLAs.

## 11. Cache, privacy and public projections

- Default `private, no-store` for authenticated/confidential/restricted data.
- Cache keys include principal/role, app, tenant, legal entity, permission version, node, widget and filter scope; no cross-principal reuse.
- Never shared-cache restricted data.
- Public projection requires explicit allowlist, publication state and field-level serializer. It cannot query private Global/Executive/Platform nodes.
- No personal identifiers in traffic/telemetry aggregates absent separately approved lawful purpose and retention.

## 12. Compatibility

- API and App pin exact `schema_version`.
- Unknown major: fail closed with `UNSUPPORTED_SCHEMA_VERSION`.
- Unknown optional fields are ignored only when declared forward-compatible.
- Unknown node/widget/provider/permission/catalogue type is rejected.
- v1.1.0 is not upgraded in place; any temporary adapter is explicit and restricted to its old private pilot.
- Contract changes require paired fixtures and negative tests.

## 13. Frozen acceptance criteria

W0 complete only when:
1. JSON Schema/OpenAPI definitions and fixtures validate.
2. Node identity, parent/type/cycle and depth validation passes.
3. Domain catalogue ID/version is supplied by an owner-approved source; no unratified D01–D30 assumption.
4. v1.1.0 compatibility behavior is explicit and tested.
5. Entry and per-widget authorization negatives pass.
6. Tenant/application/legal-entity isolation passes.
7. Public projection allowlist proves private data cannot appear.
8. Provider status/freshness/lineage semantics pass.
9. Payload, timeout, concurrency and rate limits are tested.
10. No migration, domain mutation or permission grant is introduced.
11. API and App fixtures are pinned to exact paired commits.

W1 complete only when API registry/composition engine and App renderer consume this exact v2 contract on current-main-derived isolated branches; all five builds and cross-app privacy/access tests pass on the same recorded API/App SHA pair.

**Freeze rule:** this document is normative. Required fields, enums, authorization order, catalogue version semantics, public boundary and endpoint semantics require explicit contract change and owner review. Implementation details may change if wire semantics remain identical.
