# ARNA UDME W1.1 — API Contract Freeze

**Phase:** W1.1 only  
**Base SHA:** 37876bbb0bc145a9e251e5b6ff23e21f65a28ecc  
**Branch:** feat/udme-w1-contract-freeze-api-20261230  
**Status:** candidate implementation; exact-SHA acceptance pending

## Scope

This package ports the typed, versioned dashboard-family manifest and runtime response contracts into the current API mainline. It includes JSON Schema/OpenAPI artifacts, pure manifest validation, provider DTO/interface definitions, and focused contract tests.

The runtime API contract is **1.0.0**. The manifest schema is **1.1.0**, which includes the explicit family-level `entry_permission` required by the permission-boundary decision. These versions are intentionally distinct.

## Frozen invariants

- Authenticated, read-only API contract; no client-selected provider or authority-bearing tenant/entity/currency.
- Family entry permission and each widget's permission are independent gates in subsequent runtime work.
- Widget permissions are evaluated server-side; unauthorized widget metadata and lineage are omitted.
- Private response cache semantics are `private, no-store`; no shared cache.
- Typed provider contracts accept only server-resolved immutable context and sanitized outcomes.
- Existing Executive Overview and Admin routes are not changed by W1.1.
- No controller, route, service registration, provider implementation, family manifest population, migration, seeder, permission grant, production configuration or deployment is included.
- No domain nodes are populated or exposed. The constitutional 24-domain catalogue remains owner-governed; D01–D30 remains non-canonical.

## Acceptance gates

1. PHP lint and focused manifest/schema/provider-contract tests.
2. OpenAPI and all JSON Schema documents parse and cross-reference consistently.
3. Full PHPUnit and API exact-SHA workflow pass on the candidate SHA.
4. Existing Executive Overview and Admin route/authorization regression checks pass.
5. Every required job and step is inspected; skips are classified and recorded.

Any later source commit invalidates this candidate's evidence. W1.2+ runtime implementation remains separately gated and cannot be inferred from this contract package.
