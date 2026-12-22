# ARNA Universal Dashboard API v2 — Node, Manifest and Runtime Contract

**Contract:** ARNA-UDM-API-002  
**Version:** 2.0.0  
**Implementation branch:** `feat/universal-dashboard-w0-w1-api-current-main`  
**Base:** `f9b123b13b0d1115861af71329930658c04f4fe2`  
**Normative schema:** `arna_core/src/Dashboard/Contracts/universal-dashboard-v2.schema.json`

## 1. Contract boundary

This is a major contract revision. API v1.1 family manifests remain an immutable historical donor format; they are not silently reinterpreted as v2. The v2 envelope introduces the universal hierarchy, application/domain ownership, audience projection, public isolation and manifest lifecycle. A v1.1 adapter may exist only for explicitly registered private pilot families and must map to a v2 node without weakening authorization. No automatic v1-to-v2 permission grant is permitted.

The API is authoritative for node discovery, visibility, composition, provider status, trusted scope and management authorization. App clients render API-approved metadata and cannot authoritatively grant access.

## 2. Canonical hierarchy

The logical parent chain is:

`global:main` (DB01) → `executive:main` (DB02) → `platform:main` (DB08) → `app:<slug>` → `domain:Dxx` / `dashboard:DBxx.<slug>` → `department:<id>` / `functional:<id>`.

The root is the only node without a parent. Executive and Platform IDs are stable. Application slugs are `workspace`, `shareholder-portal`, `admin`, `finance`, `public-site`. Every domain/application edge is explicit registry data; no ownership is inferred from a DB or D number. Shared domain adapters may appear in more than one app, but one domain service remains authoritative.

DB03 Board is an Executive audience view, not a peer business domain. DB04 Workspace is the in-app workspace surface and is distinct from the cross-app launcher. DB05 Governance is a domain dashboard family. Existing DB01–DB30 and D01–D30 identifiers are preserved.

## 3. Node record

Required fields:
- `node_id`: stable typed identifier.
- `node_type`: global | executive | platform | application | domain | department | functional | audience_view.
- `parent_node_id`: explicit parent (null only for global).
- `application_id/application_slug`: explicit app owner for application and app-owned descendants.
- `domain_id`: optional D01–D30 business domain identity.
- `dashboard_family_id`: optional DB01–DB30 family identity.
- `audience_profile_ids`: approved audience profile identifiers.
- `entry_permission`: canonical existing RBAC slug or null only for an approved public node.
- `lifecycle_state`: draft | active | suspended | retired.
- `metadata_version`: monotonically increasing node metadata revision.

Registry validation rejects duplicate IDs, missing parents, cycles, invalid parent types, orphan app/domain mappings, unknown D/DB identifiers, inactive parent chains and public/private projection mismatches. Node visibility is calculated for the current principal; hidden nodes and denial reasons are omitted from client responses.

## 4. Widget manifest

Every widget declares:
- stable widget ID, provider key and schema version;
- owning D-domain (or null for platform/global metadata);
- independent canonical permission and audience allowlist;
- classification: public, internal, confidential or restricted;
- tenant/entity/currency/resource scope;
- visualization adapter type;
- source domain/key/table references and calculation version;
- observed/generated timestamps, maximum age and stale behavior;
- independently authorized drilldown route;
- enabled/lifecycle state.

A node entry permission never authorizes widget data. The API rechecks current RBAC and domain policy for each widget, resolves tenant from authenticated context, resolves legal entities through existing policy, and executes only read-only providers. An unknown permission, provider, route or source is fail-closed.

## 5. Public projection

The public site is `app:public-site`, but unauthenticated requests use a separate `audience=public`, `classification=public`, `scope=public-published` projection with a required publication allowlist ID. Public composition cannot call private Global, Executive, Platform, Finance, shareholder, People or tenant providers. Public and authenticated cache namespaces are disjoint. No public endpoint may accept a client-supplied tenant/entity/principal as authority.

## 6. Runtime endpoint contract

| Method | Endpoint | Purpose | Authorization |
|---|---|---|---|
| GET | `/api/dashboard/v2/nodes` | Discover only visible nodes and parent references | Authenticated principal; server-side node visibility |
| GET | `/api/dashboard/v2/nodes/{nodeId}` | Resolve one visible node and its permitted children | Same visibility resolver; unknown/hidden indistinguishable |
| GET | `/api/dashboard/v2/nodes/{nodeId}/composition` | Compose authorized widgets for one node | Node entry gate plus independent widget permission/policy |
| GET | `/api/public/dashboard/v2/nodes/{nodeId}/composition` | Public allowlisted projection only | Public allowlist and published state |
| GET | `/api/dashboard/v2/management/registry` | Admin registry inspection | Dedicated dashboard-management permission and platform policy |
| PUT | `/api/dashboard/v2/management/nodes/{nodeId}` | Version node metadata/layout | Dedicated management permission; optimistic version check |
| POST | `/api/dashboard/v2/management/manifests/{manifestId}/publish` | Publish validated manifest | Management permission, validation, audit |
| POST | `/api/dashboard/v2/management/manifests/{manifestId}/rollback` | Roll back to a prior immutable version | Management permission, audit and compatibility check |

Management permission names are not created by this contract. Until a canonical permission and role grant are separately approved and registered, management mutations remain disabled. Dashboard management cannot edit role grants or domain policy.

## 7. Composition response

Responses include `contract_version=2.0.0`, node identity, manifest version, generated timestamp, overall complete/partial/unavailable status and only authorized widget results. Each widget result is available, empty, not_applicable, stale, unavailable or error; includes source lineage and freshness; and omits unauthorized widgets entirely. Do not serialize hidden widget IDs, missing permission slugs or denial reasons.

Provider timeouts and family budgets are bounded. One provider failure does not fail the entire composition. No missing value is replaced by zero. Financial values retain signed amounts, currency and entity context.

## 8. Cache, audit and state isolation

Default authenticated responses are `private, no-store`. Any future scoped cache key must include principal, tenant, legal entity, audience, application, node, widget, period and schema version. Public cache entries use a distinct namespace and publication revision. Audit registry/layout/publish/rollback changes with actor, scope, before/after version and request ID. Never log sensitive widget values.

## 9. Migration and compatibility

- Keep v1.1 JSON schema and runtime fixtures as donor compatibility evidence.
- v2 nodes are new registry entities; DB and D identifiers remain stable references.
- A v1.1 family is not auto-promoted into v2 without an explicit parent app, domain owner, audience, entry gate, widget gates and public/private classification.
- During transition, clients negotiate exact contract version. Unknown major versions fail closed.
- No database migration is required for the pure schema/validator stage. Persisted registry tables require a separate reviewed migration and rollback plan.
- No role, user, permission pivot, tenant or production data is modified by this contract.

## 10. W0 acceptance

1. JSON Schema validates all positive and negative fixtures.
2. PHP validator enforces equivalent structural and semantic constraints.
3. Registry rejects duplicates, orphan nodes, cycles and invalid parent chains.
4. Public projection rejects any non-public classification, private scope or missing allowlist.
5. v1.1 fixture compatibility is explicit and cannot bypass v2 node authorization.
6. API route discovery/composition returns only authorized nodes/widgets.
7. Permission revocation and tenant/entity changes take effect without positive authorization cache leakage.
8. Every response is exact-schema validated and carries lineage/freshness.
9. Focused unit and integration tests run against exact current-main-derived SHA.

## 11. Implementation status

The v2 JSON Schema and D01–D30 static source crosswalk are committed to the current-main implementation branch. Runtime validator, hierarchy registry, v2 route/controller, provider migration and exact-SHA validation remain W0/W1 implementation work. No merge, release, production migration or deployment is authorized.
