# ARNA UDME W1 — v2-Native Implementation Specification

**Document ID:** ARNA-UDME-W1-V2-SPEC-001  
**Status:** Review candidate; specification only  
**API base:** `37876bbb0bc145a9e251e5b6ff23e21f65a28ecc`  
**App paired baseline:** `2e0fb07b1239f372846be26a76043502e9c2c376`  
**Normative wire contract:** `docs/dashboard/ARNA-UDM-CONTRACT-2.0.0.md`  
**Scope:** W1 design specification. No runtime implementation, routes, provider activation, permission grants, migrations, seeders, production configuration, or deployment.

## 1. Decision and compatibility boundary

W1 is to be implemented natively against UDME contract 2.0.0. The historical family-based v1.0.0 runtime / 1.1.0 manifest contract is not the v2 wire contract and must not be transplanted or silently adapted into v2. Reusable ideas (typed provider outcomes, bounded execution, cancellation, and independent authorization gates) may be re-expressed only where they satisfy the v2 contract.

The current open API PR #450 is a v1 family-contract candidate (family manifest/runtime schema 1.1.0 / 1.0.0). It is not a source of v2 endpoint, DTO, registry, or renderer semantics. Do not merge it as a substitute for this specification.

W1 is split into:
- **W1-S (this document):** v2-native implementation specification and review.
- **W1-A:** API registry, authorization, provider resolution and composition implementation.
- **W1-C:** App typed client, navigation integration and UniversalDashboardRenderer.
- **W1-X:** paired API/App exact-SHA, security, privacy, regression and acceptance evidence.

No W1-A/W1-C runtime behavior is authorized by this document alone.

## 2. Baseline and governing invariants

### 2.1 Source baselines

- API `main`: `37876bbb0bc145a9e251e5b6ff23e21f65a28ecc`.
- App `main`: `2e0fb07b1239f372846be26a76043502e9c2c376`.
- API and App implementation branches must derive from these exact baselines or record a reviewed, explicit rebase to newer main SHAs before work begins.
- Every paired validation record must identify both exact SHAs. A result from one API/App pair cannot be reused for another pair.

### 2.2 Contract invariants

1. API is authoritative for registry, node identity, discovery, authorization, scope resolution, provider selection, composition, classification, lineage and audit.
2. App is a typed consumer and renderer. It cannot grant permissions, infer scope, synthesize nodes, select arbitrary providers, or broaden a response.
3. Node entry and each widget are independently authorized server-side.
4. Tenant, application, legal entity, domain and resource scopes are explicit. Tenant scope does not imply legal-entity scope.
5. Dashboard providers are read-only projections over authoritative services. They do not mutate business records.
6. Missing, unauthorized, unavailable or stale data is never converted to zero or a healthy state.
7. Public projections are a separate allowlisted boundary, not a public mode of private discovery.
8. All sensitive responses default to `private, no-store`; no shared cache of principal- or tenant-scoped data.
9. Unknown schema major, node type, provider, permission, catalogue version or scope policy fails closed.
10. Domain nodes remain unpopulated and undiscoverable until the owner-approved versioned 24-domain catalogue is formally supplied and validated.

## 3. v2 registry model

The registry is a server-owned, versioned catalogue of node manifests. It is not a client-authored tree and is not derived from database table names, route slugs, directory roots, dashboard-family IDs, or display labels.

### 3.1 Node types and hierarchy

Canonical `node_type` values:
- `global`
- `executive`
- `platform`
- `application`
- `domain`
- `department`
- `functional`

The canonical hierarchy is:

`Global → Executive → Platform → Application → Domain → Department/functional`

Permitted parent relationships are constrained by a server-side node-type relation table. The root has a null parent. Every other node has exactly one explicit parent. Reject cycles, orphan nodes, duplicate IDs, invalid parent/type combinations, retired parents with active children, and depth beyond the configured maximum.

Canonical initial identities:
- `global:main` (DB01)
- `executive:main` (DB02)
- `platform:main` (DB08)
- `app:<registered-app-slug>`
- `domain:<stable-canonical-domain-key>`
- `department:<stable-org-unit-id>`
- `functional:<stable-server-owned-function-key>`

IDs are opaque to clients. They are stable across label/localization changes. Never use numeric array positions, display labels, arbitrary URLs or client-provided slugs as authority-bearing identity.

### 3.2 Node manifest DTO

Required fields:
- `node_id: string` — opaque, immutable identifier.
- `node_type: NodeType`.
- `parent_node_id: string | null`.
- `label_key: string`; optional `description_key: string`.
- `owner_application_slug: string` (or an explicitly registered platform owner for platform-level nodes).
- `audience_profiles: string[]`.
- `entry_permission: string` — permission key evaluated by API.
- `lifecycle_state: draft | active | suspended | retired`.
- `manifest_version: string`.
- `children_discovery: allowed | denied`.
- `widgets: WidgetManifest[]` (empty is valid).

Required only when `node_type=domain`:
- `domain_catalogue_id: string`
- `domain_catalogue_version: string`
- `owner_domain_key: string`

Domain-only fields MUST be absent for non-domain nodes. The `node_id` is exactly `domain:<stable-canonical-domain-key>`; `domain_catalogue_id`, `domain_catalogue_version`, and `owner_domain_key` remain separate required metadata fields and are not concatenated into the node ID. The `owner_domain_key` must equal the stable canonical key encoded in `node_id`. A domain node is invalid unless all three metadata fields resolve in the exact owner-approved catalogue version. No fallback to D01–D30, directory roots, table groups or inferred names is allowed. This aligns with the frozen `ARNA-UDM-CONTRACT-2.0.0.md` and existing `DashboardNodeIdentity` tests.

Optional presentation-only fields include `icon_key`, `layout_profile`, `tags`, `sort_order`, and `dashboard_family_id`. Dashboard family IDs (DB01–DB30) identify dashboard/presentation arrangements, not business domains.

### 3.3 Widget manifest DTO

Each widget declares:
- `widget_id`, `widget_type`, `title_key`, optional `description_key`.
- `provider_key` and exact `provider_contract_version`.
- `permission` independent of the node's `entry_permission`.
- `audience_profiles[]`.
- `data_classification: public | internal | confidential | restricted`.
- `scope_requirements[]` from `application | tenant | legal_entity | domain | resource`.
- `lineage_policy` identifying approved source and calculation metadata.
- `freshness_policy` including max age and source timestamp semantics.
- `cache_policy`, default `private_no_store`.
- `visualization` from a closed allowlist: `metric | table | line | area | bar | stacked_bar | donut | heatmap | funnel | timeline | status | graph`.
- `layout_constraints` with bounded responsive sizing.
- Optional named `drilldown_route_name` and validated parameter schema.
- `empty_state_key` and `error_state_key`.

No manifest may contain arbitrary HTML, JavaScript, CSS, SQL, expressions, component imports, executable templates, or arbitrary remote URLs.

## 4. v2 DTOs and response schemas

### 4.1 Common response envelope

Every v2 response uses:
- `schema_version: "2.0.0"`
- `request_id: string` generated by server
- `generated_at: RFC3339 timestamp with offset`
- `context: EffectiveContext`
- `data: typed payload`
- `meta: ResponseMeta`

`EffectiveContext` records only validated effective dimensions: application, audience, tenant (when applicable), legal entity (when applicable), node and authorized scope. Do not echo rejected client selectors as effective context. Do not disclose hidden node names, internal permission slugs, provider internals or denial reasons to unauthorized callers.

### 4.2 Discovery DTO

`GET /api/dashboard/v2/nodes` returns authorized root/child summaries only:
- `nodes: NodeSummary[]`
- `next_cursor: string | null`
- `catalogue_revision: string` for the registry revision, not a domain catalogue assertion.

A summary contains `node_id`, `node_type`, `parent_node_id`, localized label key/value, lifecycle state, and safe child-presence metadata. Include only nodes for which the principal passes entry permission, audience, lifecycle and scope checks. Do not return unauthorized placeholders that reveal node existence.

### 4.3 Node detail DTO

`GET /api/dashboard/v2/nodes/{nodeId}` returns:
- authorized node manifest projection;
- permitted child summaries, if `children_discovery=allowed`;
- widget manifests filtered independently by widget permission, audience, classification and scope;
- registry revision and effective context.

Do not return hidden widget IDs, titles, provider keys, lineage or denial reasons.

### 4.4 Composition request DTO

`POST /api/dashboard/v2/nodes/{nodeId}/compose` accepts:
- `widget_ids: string[]` — bounded, unique, non-empty; each ID must belong to the selected node.
- `filters: object` — validated against each provider's declared filter schema; never accepted as authority-bearing tenant/entity selectors.
- `client_context_version: string` — opaque client navigation generation token for response ordering only.

Tenant, legal entity, application, domain and resource context are resolved from trusted server context and authorized route/resource relationships, not trusted from request JSON.

### 4.5 Composition response DTO

Each requested and authorized widget result includes:
- `widget_id`, `provider_key`, `provider_contract_version`.
- `status: ok | empty | partial | stale | unavailable | timeout | error | forbidden`.
- `generated_at`, `observed_at`, optional `fresh_until`.
- `data` (typed object or null).
- `lineage` (approved source, source revision/watermark, calculation version, and observation time).
- `diagnostics` (opaque correlation token and safe error code only).

Meanings:
- `ok`: complete successful result.
- `empty`: provider succeeded and found no records.
- `partial`: independent sub-results completed unevenly; returned portions are explicitly identified.
- `stale`: data exists but exceeds freshness policy; include age and source timestamp.
- `unavailable`: provider is disabled or its dependency is unavailable.
- `timeout`: provider or composition budget elapsed.
- `error`: provider failed; return safe error code, not exception details.
- `forbidden`: authorization failed; `data=null`, no lineage or source details.

An unauthorized widget should normally be omitted from the response. The `forbidden` status is reserved for a request whose widget identity is already safely visible to that caller and whose per-widget authorization must be reported without disclosing protected metadata. Never use it to enumerate hidden widgets.

### 4.6 JSON Schema/OpenAPI requirements

The implementation package must publish JSON Schemas and OpenAPI 3.1 definitions for:
- common envelope and effective context;
- node type, lifecycle, node manifest, node summary and discovery;
- widget manifest and closed enums;
- composition request, per-widget result, lineage, freshness and status;
- safe error response;
- public projection response, separately versioned.

Schemas must use `additionalProperties: false` for authority-bearing objects, explicit required arrays, bounded strings/arrays/numbers, RFC3339 formats, and closed enums. Schema fixtures must include valid and invalid examples for every conditional rule, particularly domain-only catalogue metadata and non-domain rejection. OpenAPI must describe authentication, authorization responses, pagination, rate limits and no-store behavior. Contract version is exactly 2.0.0; v1 family schemas are not reused as v2 schemas.

## 5. Authorization matrix — verified current-main providers

The following is a conservative crosswalk of current-main route/controller evidence. It is not a grant of new permissions. All node and widget checks are additive to route middleware, not replacements for it.

| Provider / projection | Existing permission evidence | Existing scope evidence | v2 disposition |
|---|---|---|---|
| Platform overview | `platform.overview.read` + `app.admin.access` | Global/platform; no tenant-membership middleware or legal-entity scope evidenced | Platform-only candidate. Require platform audience, both permissions, trusted platform context; never infer tenant/entity access. |
| Application inventory | `platform.applications.read` + `app.admin.access` | Global/platform | Platform-only candidate. Same platform boundary; no tenant or legal-entity projection unless separately implemented and tested. |
| Platform domain inventory | `platform.domains.read` + `app.admin.access` | Global/platform inventory of application/tenant records; not the canonical 24 business domains | Platform metadata only. Must not create/expose business-domain nodes or claim a persistent domain registry. |
| Integration inventory | `platform.integrations.read` + `app.admin.access` | Global/platform, code-owned integration catalogue | Platform metadata only. No integration secrets, credential values or write actions. |
| Audit summary | `audit.view` + `app.admin.access` | Tenant-bound route with tenant membership; no legal-entity scope evidenced | Tenant-scoped candidate only after trusted tenant context and membership are resolved; entity-scoped widget is prohibited absent additional evidence. |
| Security-event summary | `security-event.view` + `app.admin.access` | Tenant-bound route; no legal-entity scope evidenced | Tenant-scoped read-only summary only. No event resolution, acknowledgement, mutation or cross-tenant aggregation. |
| Monitoring health | `monitoring.view` + `app.admin.access` | Tenant-bound route and tenant-filtered service reads | Tenant-scoped candidate only. Exclude monitoring.manage operations and configuration mutation. |
| People workforce aggregate (PR #325 donor) | `people.workforce.view` | Tenant context is passed; legal entity and optional dimensions are null in the candidate provider | Tenant aggregate only if PR #325 is selectively reconciled to current main and its authorization, query scope and output are independently verified. No legal-entity claim. |
| Other domain aggregates | Domain-specific permission not established by this audit | Provider-specific tenant/entity/domain/resource scope not established | Not registered. Requires separate source audit and explicit matrix row before implementation. |

### 5.1 Authorization gates

For every node request:
1. Authenticate principal and validate session/security state.
2. Resolve active application and audience.
3. Resolve trusted tenant context where required; validate active membership.
4. Verify application access.
5. Verify node lifecycle, audience and `entry_permission`.
6. Resolve and validate every required scope dimension.
7. For every widget, independently verify permission, audience, classification and scope.
8. Resolve only a server-registered provider/version.
9. Enforce provider read-only policy, budgets and output schema.
10. Emit safe metadata and audit the configured sensitive access event.

Platform-level permissions do not imply tenant membership. Tenant membership does not imply legal-entity access. A null or unresolved required scope is a hard denial, not an unrestricted wildcard. Frontend route guards are UX only.

### 5.2 Scope rules

- **Application:** active app registration and principal's app access must be resolved server-side.
- **Tenant:** trusted request/session tenant context plus active membership and provider-level tenant predicate are mandatory.
- **Legal entity:** require an explicit authorized entity relationship and query predicate. No current verified candidate above proves this scope.
- **Domain:** require owner-approved catalogue ID/version/key plus domain authorization and provider enforcement. Until then, all domain nodes/providers remain absent.
- **Resource:** resolve resource ownership and tenant/entity relationship before provider execution; never trust a raw resource ID alone.
- **Global/platform:** only explicit platform permissions and platform context. Never widen a tenant-scoped provider to global.
- **Public:** separate allowlisted serializer and published projection. No authenticated private registry, hidden widget metadata, PII or operational/security data.

## 6. Provider execution, composition budgets and failure isolation

Provider interface is read-only and receives an immutable `ProviderContext` created by the API after authorization:
- request ID and deadline;
- node and widget identity/version;
- principal/audience identifiers needed for policy (not exposed to the App);
- resolved app/tenant/entity/domain/resource scope;
- validated filters;
- permission-policy revision;
- cancellation signal.

A provider cannot accept a caller-created context, resolve a broader tenant, write business data, change permissions, or select a different provider.

### 6.1 Initial bounded budgets

These are conservative implementation defaults for the first bounded release, not measured SLAs. Keep them centrally configurable and record actual durations before tuning:
- total composition wall-clock deadline: **2,500 ms**;
- per-provider deadline: **1,000 ms**;
- maximum concurrent providers per composition: **4**;
- maximum widgets per composition: **12**;
- maximum node depth: **6**;
- maximum discovered nodes per page: **50**;
- maximum serialized composition response: **512 KiB**;
- maximum provider result: **128 KiB**;
- maximum filter object: **8 KiB**;
- maximum drilldown parameter count: **12**;
- bounded pagination page size: **50** (hard maximum 100);
- request rate: configurable per principal and tenant; distinct limits for discovery, composition and health.

Budget exhaustion cancels cooperative work and marks affected results `timeout`. Database statement timeouts must be applied where supported; arbitrary blocking/non-cooperative work must be isolated so it cannot hold the request beyond the total deadline. Do not claim hard preemption unless the execution mechanism proves it.

### 6.2 Failure isolation

- One provider failure must not erase unrelated successful widgets.
- Return `partial` only when the composition contains at least one valid result and at least one independently failed/omitted result whose existence is safe to reveal.
- If all visible providers fail, return individual safe statuses and an overall safe error summary.
- Never expose stack traces, SQL, connection strings, raw exception messages, internal paths or secrets.
- Validate each provider result against its widget schema before serialization.
- Enforce fan-out limits and request-scoped batching; prohibit unbounded N+1 provider calls.

## 7. Lineage, freshness and data integrity

Every data-bearing result must state:
- authoritative source service or source key;
- source record/aggregate revision or watermark where available;
- observation timestamp;
- calculation/aggregation version;
- optional source coverage interval;
- freshness policy and computed age;
- whether the result is complete or partial.

Freshness is provider-specific. Do not fabricate a timestamp when the source does not supply one; mark source timestamp unavailable and classify according to the declared policy. `generated_at` is the response-generation time, not the source-data time. A newly generated response can contain stale source data.

Missing/unknown values remain null/unknown. Do not coerce absent values to zero, empty success, current time or healthy status. Financial values must preserve currency, precision and period semantics; cross-currency aggregation is prohibited without an explicit approved conversion policy and lineage.

## 8. Cache, privacy and observability

- Authenticated responses: `Cache-Control: private, no-store` by default.
- No CDN/shared cache for private node or widget responses.
- Any future private cache must partition by principal/role, app, tenant, legal entity, permission revision, node, widget and validated filters; it requires a separate security review.
- Public projection caching is separate and keyed only by publication revision and allowlisted projection.
- Redact identifiers and filters from logs unless explicitly approved; use opaque correlation IDs.
- Audit access to restricted/security-sensitive summaries without logging payload contents.
- Do not expose hidden widget counts or provider health to unauthorized principals.

## 9. App UniversalDashboardRenderer contract

### 9.1 Responsibility boundary

The App implements a single reusable `UniversalDashboardRenderer` consuming only typed v2 DTOs. It renders node hierarchy and allowlisted widget types. It does not infer authorization from roles stored locally, synthesize registry entries, select providers, calculate authoritative business aggregates, or turn missing data into a success state.

### 9.2 Typed client modules

Required logical modules (names may follow existing App conventions):
- `DashboardV2ApiClient`: typed discovery, detail and compose calls; pins schema 2.0.0.
- `DashboardNavigationCoordinator`: maps opaque node IDs to authorized server-provided parent/child relationships; never constructs authority from route slugs.
- `UniversalDashboardRenderer`: renders authorized node metadata and widget results.
- `DashboardWidgetAdapterRegistry`: closed mapping from server `visualization` enum to local trusted components.
- `DashboardRequestCoordinator`: cancellation, request sequencing, navigation generation and stale-response rejection.
- `DashboardStatusPresenter`: consistent loading, empty, partial, stale, unavailable, timeout, error and forbidden states.
- `DashboardPublicProjectionClient`: separate client path and DTO for public allowlisted projections.

### 9.3 Renderer behavior

- Accept `schema_version=2.0.0` only; reject unknown major versions with a controlled unsupported-version state.
- Render only node/widget metadata returned by API.
- Render only local allowlisted adapters; unknown visualization types fail closed and produce safe diagnostics.
- Keep node entry authorization and widget authorization separate; never infer one from the other.
- Render each status distinctly. `empty` is not an error; `stale` must display age; `partial` must identify available vs unavailable sections; `timeout` must allow safe retry.
- No data means no chart/table values; never draw a zero-filled chart as a fallback.
- Drilldown uses registered route names and validated parameters only; no arbitrary server URL navigation.
- Preserve keyboard accessibility, screen-reader labels, responsive layouts and localization keys.
- Public projection pages use the public client and renderer boundary, not private discovery endpoints.

### 9.4 Request race and state rules

- Abort superseded discovery/detail/composition requests when the navigation context changes.
- Maintain a monotonically increasing local request generation; apply a response only if its generation and node context still match the current view.
- A late response must never overwrite a newer tenant, app, node or filter selection.
- On logout, tenant switch, app switch or permission/session refresh, clear private dashboard state and in-memory caches before loading the new context.
- Do not persist confidential/restricted dashboard payloads to local storage, browser storage or service-worker caches.
- Keep retry explicit and bounded; no infinite polling. Refresh cadence follows each widget's freshness policy and user-visible affordance.

### 9.5 Renderer acceptance

- Unit tests for every visualization adapter and every status.
- Contract fixtures generated from the API v2 schemas.
- Negative tests for unknown schema, node/widget types, provider status, missing scope and unauthorized metadata.
- Navigation tests for parent-child hierarchy, invalid parent, cycles and unavailable nodes.
- Race tests for rapid node/filter/tenant changes and out-of-order responses.
- Privacy tests for logout, tenant/app switching, cache clearing and public/private separation.
- Accessibility and localization tests for loading, empty, stale, partial and error states.
- Five application contexts (Workspace, Shareholders, Admin, Finance, Public) must be exercised; Public remains a separately allowlisted projection.

## 10. Domain catalogue governance gate

The constitutional source describes a 24-domain business model, but the current repository evidence does not yet provide a complete owner-approved, versioned machine-readable 24-entry catalogue with stable keys, owners, application/platform mapping and lifecycle. The constitutional document's proposed-baseline language also requires explicit ratification evidence to be attached to the catalogue approval record.

Therefore:
- do not generate the 24 rows from prose or invent stable keys;
- do not use D01–D30 as canonical;
- do not populate domain nodes, domain widgets, or domain-provider registrations;
- keep the domain registry resolver fail-closed;
- allow catalogue-neutral global, executive, platform and application work only where the verified provider matrix and authorization requirements are satisfied.

Before domain activation, the Owner must approve a versioned catalogue artifact containing all 24 entries, stable key, canonical name, accountable owner, application/platform mapping, lifecycle/deprecation status, source reference and ratification evidence. Only a later, separately accepted phase may enable it.

## 11. Implementation sequence and acceptance gates

### W1-A — API v2 foundation
1. Publish v2 schemas/OpenAPI and contract fixtures.
2. Implement registry DTOs, node-type/parent validation and catalogue-neutral fail-closed domain resolver.
3. Implement trusted effective-context resolution and per-node/per-widget authorization.
4. Implement only verified platform providers and tenant-scoped audit/security/monitoring read-only projections.
5. Implement bounded composition, result validation, status mapping, lineage and freshness.
6. Add negative authorization, tenant isolation, no-store/cache, timeout, payload, failure-isolation and route regression tests.
7. Do not add production routes/providers until exact-SHA acceptance and separate activation authorization.

### W1-C — App v2 renderer
1. Implement typed v2 client and schema pin.
2. Implement hierarchy/navigation and request coordinator.
3. Implement universal renderer and closed widget adapter registry.
4. Implement distinct status/freshness/lineage presentation.
5. Implement public projection as a separate allowlisted path.
6. Add race, context-switch, privacy, accessibility, localization and five-context tests.

### W1-X — paired acceptance
- Record exact API SHA and exact App SHA.
- Validate all schema fixtures and OpenAPI references.
- Run API focused and full regression/security suites on exact API SHA.
- Run App unit/build/regression suites on exact App SHA.
- Run paired contract tests with App pinned to the exact API SHA.
- Prove unauthorized node/widget metadata is absent, tenant isolation holds, entity scope is never inferred, and public projections cannot reveal private data.
- Inspect every required job, log, test report and artifact; no queued/running required check may be treated as pass.
- Any source change invalidates affected exact-SHA evidence and requires revalidation.

### Merge/deployment separation
A successful specification review does not complete W1 implementation. A successful W1 implementation merge does not authorize production route/provider activation, production database changes, migrations/seeders, secrets/configuration changes or deployment. Those remain separate approvals.

## 12. Source evidence and traceability

The specification is grounded in:
- `docs/dashboard/ARNA-UDM-CONTRACT-2.0.0.md` — frozen v2 hierarchy, DTO and security contract.
- `docs/dashboard/ARNA-UDM-V2-DOMAIN-CATALOGUE-DISPOSITION-001.md` — domain-node fail-closed rule.
- `docs/architecture/ARNA-ENTERPRISE-IMPLEMENTATION-MASTER-PLAN-001.md` — constitutional domain model and proposed-baseline/approval language.
- `app/Http/Controllers/Admin/PlatformOverviewController.php`.
- `app/Http/Controllers/Admin/PlatformApplicationsController.php`.
- `app/Http/Controllers/Admin/PlatformDomainInventoryController.php`.
- `app/Http/Controllers/Admin/PlatformIntegrationInventoryController.php`.
- `app/Http/Controllers/Admin/AdminAuditSecurityController.php`.
- `app/Http/Controllers/Admin/MonitoringOperationsController.php` and `app/Services/AdminMonitoringService.php`.
- `database/seeders/Data/PermissionCatalogue.php`.
- API PR #325 and App PR #214 as historical v1 donors only; neither is a v2 implementation baseline.

**Acceptance decision:** This document is a v2-native design specification only. It does not claim that any v2 endpoint, provider, registry, renderer, permission, schema implementation or production behavior currently exists.
