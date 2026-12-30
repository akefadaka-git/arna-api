# ARNA UDME W1.2 — Family Runtime API Scope Freeze

**Document ID:** ARNA-UDME-W1.2-FAMILY-API-SCOPE-001  
**Decision:** Owner-approved scope; documentation freeze candidate  
**Approval:** User approval recorded 2026-12-30; option A — family-runtime W1.2  
**API base SHA:** `c6b3768fcbceef292ae9f275bd6b040ecfd2dc94`  
**Paired App base SHA:** `a6b97f6a8cb7b3e7388198a19e2403aa59a39d4c`  
**API contract:** `1.0.0`  
**Manifest schema:** `1.1.0`  
**Related App freeze:** `docs/dashboard/UDME-W1.2-FAMILY-RUNTIME-SCOPE-FREEZE-2026-12-30.md` in `arna-app`  
**Status:** Scope freeze only. No W1.2 implementation is authorized until both repository documents are frozen and cross-verified.

## 1. Decision and contract boundary

W1.2 advances the accepted W1.1 **family-based runtime contract** only. The wire contract remains API runtime `1.0.0` and manifest schema `1.1.0`; these are separate version identifiers.

The repository also contains a separate v2-native W1 design specification. This W1.2 scope does not implement, adapt, merge, or claim compatibility with the v2-native registry, node hierarchy, DTOs, endpoints, or renderer. The v2 specification remains a separate design track. No v2 endpoint or v2 schema is introduced by W1.2.

W1.2 is split into:
- **W1.2-S:** this API scope freeze and its paired App scope freeze.
- **W1.2-A:** API family runtime implementation, permitted only after both scope documents are frozen.
- **W1.2-C:** App family runtime consumer implementation, permitted only after both scope documents are frozen.
- **W1.2-X:** paired exact-SHA integration, security, regression and acceptance evidence.

This document authorizes documentation freeze only. It does not authorize coding, route activation, provider activation, permission grants, production configuration, database changes or deployment.

## 2. Frozen deliverables

### W12-API-01 — Authenticated family runtime

Implement a read-only runtime endpoint within the existing API namespace and authentication conventions. It resolves only server-registered family manifests and returns a typed response conforming to API contract `1.0.0` and manifest schema `1.1.0`.

The endpoint must not permit client-selected providers or client-supplied authority-bearing tenant, entity, currency, principal, or effective-scope values.

### W12-API-02 — Independent server-side authorization

Enforce two independent gates:
1. Family entry permission before family metadata or family-scoped provider execution is exposed.
2. Each widget's own permission before its provider is resolved or invoked and before widget metadata, lineage, or sensitive availability is returned.

Family access never implies widget access. Unauthorized widgets are omitted without revealing protected IDs, labels, provider names, lineage, denial reasons, or hidden counts. Authorization is evaluated on every request using current server-side policy.

### W12-API-03 — Immutable effective-context resolver

Resolve principal, active application, tenant, entity and currency only from trusted authenticated server context and verified relationships. Construct an immutable, request-scoped context after authentication and authorization prerequisites. Reject unresolved required scope; never interpret null as unrestricted access.

Do not accept client context as an override. Validate tenant membership and entity authorization independently where those dimensions are required. Currency must be server-resolved and consistent with the authorized entity/context.

### W12-API-04 — Typed provider execution boundary

Dispatch only server-registered providers through typed interfaces compatible with W1.1. Providers receive immutable server-resolved context and validated non-authoritative filters. Provider execution is read-only, bounded, and returns sanitized typed outcomes. Fail closed for unknown, disabled, malformed, unauthorized, or unsupported providers/widgets/families.

Provider failures must not leak SQL, stack traces, internal paths, connection details, credentials, raw exception messages or service internals. Apply bounded execution time, response-size/fan-out limits and safe partial-result handling. No business-record writes or workflow execution.

### W12-API-05 — Cache, privacy and observability

All private runtime responses use `Cache-Control: private, no-store`. Do not use shared/CDN caching for principal- or tenant-scoped responses. Do not persist sensitive response payloads in shared caches. Logs must not contain credentials, tokens, raw payloads or unnecessary sensitive filters; use safe correlation identifiers. Unauthorized metadata must not be observable through cache, errors, timing-dependent disclosure, or diagnostics.

### W12-API-06 — API tests and evidence

Add focused unit, feature, integration, security and regression coverage for the runtime, context resolver, authorization gates, provider boundary, response validation, cache headers and failure behavior. Preserve exact-SHA evidence and artifacts for the acceptance gates in §8.

## 3. API responsibilities and non-negotiable enforcement order

The API is authoritative for family lookup, effective context, permission evaluation, provider selection, provider invocation, response filtering, sanitization, and cache policy.

Required request sequence:
1. Authenticate principal and validate active session/security state.
2. Resolve active application and trusted server-side context.
3. Resolve the requested family from a server-owned registry; reject unknown or disabled families.
4. Resolve and validate required tenant/entity/currency scope from trusted relationships.
5. Evaluate family entry permission. On denial, stop before returning protected family metadata or invoking any provider.
6. Resolve the family manifest and independently evaluate each widget permission and applicable scope/classification policy.
7. Resolve only the registered provider for each authorized widget.
8. Invoke authorized providers with immutable context and validated filters under bounded execution.
9. Validate and sanitize each result; omit unauthorized widget metadata and lineage.
10. Return the contract-versioned response with private no-store headers and safe diagnostics.

No provider may run before both family entry and its own widget authorization pass. Authorization failure, missing scope, stale session, unknown family/widget/provider, or invalid contract must fail closed.

## 4. App-facing API contract compatibility

- API runtime contract stays exactly `1.0.0`.
- Manifest schema stays exactly `1.1.0`.
- Preserve family-level `entry_permission` and independent widget permission semantics.
- Preserve W1.1 typed provider interfaces and sanitized outcome shape; any required change must be backward-compatible within the frozen contract or submitted as a separate versioned proposal and approved before implementation.
- Do not import v2-native DTOs, registry semantics, endpoints or renderer assumptions into this family runtime.
- The App consumes only server-filtered family/widget data; it does not receive hidden widget metadata.

## 5. Privacy, isolation and security invariants

- Authenticated access only; read-only runtime.
- Server-side principal, tenant, entity and currency resolution.
- Tenant isolation is enforced in both context resolution and provider data predicates.
- Tenant membership does not imply entity authorization.
- Family-entry and widget permissions are separate, independently tested gates.
- No provider dispatch for a widget that fails its permission/scope gate.
- Immutable request-scoped context prevents cross-request or concurrent tenant-context mixing.
- `Cache-Control: private, no-store`; no shared cache.
- No sensitive payload persistence in browser/shared caches or server shared caches.
- No tokens, credentials, secrets, raw payloads or exception internals in logs.
- Safe, non-enumerating errors and omission of unauthorized metadata/lineage.
- Expired/revoked sessions and permission changes cannot reuse stale authorized responses.

## 6. Existing routes and protected scope

Existing Executive Overview and Admin routes and their authorization behavior must remain intact. Finance, Shareholder Portal and Workspace routes must not be replaced or silently redirected by this work. W1.2 may add only the approved family-runtime API boundary and supporting internal services/tests. No public dashboard route or anonymous access is included.

## 7. Explicit exclusions

W1.2 does **not** include:
- Production family manifest population, family activation, domain nodes, domain widgets, or domain-provider registration.
- Adoption, generation or canonicalization of D01–D30.
- Any alteration to the owner-governed constitutional 24-domain catalogue or its approval process.
- Owner permission grants, automatic role expansion, or changes to role/permission catalogues.
- Production DB migrations, seeders, data writes, or production DB access.
- Financial, dividend, shareholder, ledger, currency-conversion or other authoritative business calculations/aggregation.
- Cross-tenant analytics or broadening a tenant provider to global scope.
- Provider writes, transactions, workflow execution, AI financial/governance decisions.
- Public dashboards, anonymous access, public projections, or public navigation.
- Replacement of existing dashboards, Executive Overview/Admin routes, or route authorization.
- v2-native W1 endpoints, schemas, registry, node hierarchy or renderer.
- Production configuration/secrets changes, deployment, release activation or operational cutover.

The constitutional 24-domain catalogue remains owner-governed and unpopulated. D01–D30 is non-canonical. No domain nodes are exposed or populated by W1.2.

## 8. Acceptance gates — exact-SHA evidence required

### API source and contract
- PHP lint and static checks pass.
- API contract `1.0.0` and manifest schema `1.1.0` validate without unapproved drift.
- JSON Schema/OpenAPI artifacts parse and cross-reference consistently.
- Unit/feature tests cover family lookup, immutable context, family authorization, widget authorization, provider dispatch, typed outcomes, sanitization, timeout and bounded execution.
- Negative tests prove unknown/disabled family/widget/provider fails closed.

### Security and privacy
- Family permission denial prevents protected family response and provider execution.
- Family permission success without widget permission still prevents that widget's provider dispatch and omits its metadata/lineage.
- Forged tenant/entity/currency selectors cannot alter effective server context.
- Tenant A cannot read or infer Tenant B data or metadata.
- Missing entity relationship cannot widen scope.
- Expired/revoked session and permission revocation cannot reuse cached authorization.
- Concurrent requests cannot mix principal/tenant/entity context.
- Provider timeout, malformed output and exception produce safe bounded outcomes.
- Private response headers are verified; no shared-cache directives or sensitive payload logs.
- Security-negative tests may not be skipped without a documented, separately verified equivalent gate.

### Regression and paired acceptance
- Executive Overview and Admin route/authorization regression suites pass unchanged.
- Existing API full PHPUnit suite and relevant MySQL acceptance tests pass on exact API SHA.
- App/API paired integration pins both exact SHAs and confirms contract/schema versions.
- Composer security audit and PHP 8.3 release build pass.
- Inspect every required workflow, job, log, test report and artifact. Classify skips explicitly; no queued/running required check counts as pass.
- Any source change invalidates affected exact-SHA evidence; rerun only affected checks after inspecting active runs.

### Production boundary
- Tests use disposable/test databases only.
- No production migrations, seeders, data writes, production configuration changes or deployment.

## 9. Stop conditions

Stop the affected work immediately if:
- Any authorization relies only on client-side checks.
- Provider execution occurs before family and widget gates.
- Client-supplied context can override tenant/entity/currency.
- Cross-tenant data or metadata can be observed.
- Sensitive data is served from shared/persistent cache or exposed in logs/errors.
- API 1.0.0 / schema 1.1.0 compatibility is broken without separate approval.
- Executive Overview/Admin route or authorization regressions occur.
- Production DB writes/migrations/seeders become necessary.
- Domain catalogue governance is bypassed or domain nodes are populated/exposed.
- A required security/integration gate fails without an evidence-backed correction.

Correct only the demonstrated defect. Re-run only affected checks; do not create duplicate or superseding workflows.

## 10. Implementation authorization gate and sequence

**No implementation may begin until all conditions are met:**
1. This API scope document is committed to its documentation-only branch.
2. The paired App scope document is committed to its documentation-only branch.
3. Both documents are cross-checked for identical phase, contract versions, paired base SHAs, exclusions, security invariants and acceptance gates.
4. Both document commits are visible and their exact SHAs are recorded.
5. The owner is informed that the two-repository scope freeze is complete.

After that gate, implementation still proceeds as separately tracked API and App work:
A. API security/context foundation; B. provider boundary; C. App typed runtime consumer; D. paired exact-SHA integration; E. acceptance evidence. The scope freeze itself does not authorize production activation, migrations, seeders, grants, or deployment.

## 11. Baseline evidence

- API W1.1 accepted main baseline: `c6b3768fcbceef292ae9f275bd6b040ecfd2dc94`.
- App W1.1 accepted main baseline: `a6b97f6a8cb7b3e7388198a19e2403aa59a39d4c`.
- W1.1 family API contract: `1.0.0`; manifest schema: `1.1.0`.
- W1.1 scope docs are retained unchanged.
- A separate v2-native W1 specification exists in API history/mainline. It is explicitly outside this W1.2 family-runtime scope and must not be treated as the W1.2 wire contract.

**Freeze decision:** Owner-approved family-runtime W1.2 scope. Documentation only. Implementation remains blocked until the matching API and App scope documents are both committed and cross-verified.
