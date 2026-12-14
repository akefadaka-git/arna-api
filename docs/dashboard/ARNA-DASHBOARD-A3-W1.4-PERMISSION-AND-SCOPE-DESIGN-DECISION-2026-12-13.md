# ARNA Dashboard W1.4 — Permission and Scope Design Decision

Date: 2026-12-13  
Base work-package branch: feat/dashboard-a3-w1.4-provider-adapters-2026-12-13

## Executive access must be two independent gates

The Executive Overview family has an entry boundary and each widget has a domain boundary. They must not be collapsed into one permission.

1. Family entry: approved Executive Overview audience plus active tenant-scoped dashboard.executive.view grant.
2. Widget access: the widget's own source-domain permission, current active grant and scope-specific checks.

The current manifest only defines a widget-level permission and the current policy special-cases dashboard.executive.view. A future People widget using people.workforce.view would otherwise pass the generic path without proving the family entry grant. Conversely, a single executive.overview widget using only dashboard.executive.view would not prove Finance/People source permissions.

## Required contract/policy change

- Add an explicit family-level entry permission field (for example, entry_permission) to the manifest contract, or an equivalently explicit server-owned policy binding.
- Because the manifest schema rejects unknown fields and fixes schema_version to 1.0.0, do not silently add this field under the same frozen schema. Publish a compatible manifest schema revision and fixtures, then update the API and App validators together.
- Apply the family entry policy before evaluating widgets.
- Apply each widget's own permission and scope after the family entry gate.
- Keep providers free of authorization decisions; providers receive only an already-authorized server-resolved context.
- Add direct policy tests proving that either missing gate denies access, revocation takes effect on the next request, and no private widget metadata/value/lineage leaks.

## Scope semantics

For tenant-scoped widgets, derive tenant identity from trusted TenantContextService state and require active membership. Never trust route/query/body tenant identifiers.

For platform-scoped widgets, do not substitute the currently selected tenant ID when evaluating a platform permission. Define and test global/platform grant semantics explicitly; a tenant-only grant must not authorize a platform widget.

For legal-entity/currency-required widgets, keep the widget undiscoverable until trusted server-side resolvers and source-domain policies supply those dimensions. Do not accept entity or currency from the browser as authority.

## First provider

The first candidate remains people.workforce.active, using the existing WorkforceAggregateProvider and its people.workforce.view permission, but only after both the Executive family entry gate and widget gate are enforced. Finance trial-balance remains deferred until entity/currency scope is resolved and per-entity access is tested.

No source code or provider registration is changed by this decision note.
