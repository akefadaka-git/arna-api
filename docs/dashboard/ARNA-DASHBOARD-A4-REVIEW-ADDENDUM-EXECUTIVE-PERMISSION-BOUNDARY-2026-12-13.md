# ARNA Dashboard A4 Review Addendum — Executive Permission Boundary

Date: 2026-12-13  
Repository: akefadaka-git/arna-api  
Reviewed API head: f77e60290d0a9254bad0ab7e15c2ef07cd9d1163  
Related App candidate: 2f5a87c2b416ce380fcf7330ea72bdccb46a44fb

## High-severity finding

The Executive Overview entry policy documents that dashboard.executive.view is necessary but not sufficient, and that domain permissions must be checked separately. The current dashboard manifest defines one executive.overview widget using that entry permission. The provider interface also says providers do not make permission decisions. The family access policy therefore gates this single widget by the Executive Overview audience/entry policy, not by each source-domain permission.

The legacy ExecutiveOverviewController separately checks finance.report.view, finance.entity.view and people.workforce.view before returning Finance and People data. A single aggregate executive.overview provider must not bypass those grants.

## Required correction

- Keep the Executive Overview entry permission and frozen audience as an outer gate.
- Split source-domain data into separate widgets with their own permissions and scope.
- First provider slice: people.workforce.active, gated by people.workforce.view and active tenant membership.
- Keep Finance widgets unregistered/hidden until trusted legal-entity and currency scope resolution plus per-entity authorization are implemented.
- Never wrap the legacy aggregate ExecutiveOverviewController as one provider.

## Test evidence gap

The PR adds no dedicated DashboardFamilyAccessPolicy test. The new DashboardFamilyCompositionServiceTest replaces the real policy with a stub that returns every manifest widget. That test does not exercise audience, widget permission, active membership, permission revocation or tenant isolation.

Required tests: direct policy allow/deny/revoke matrix; active/inactive membership; wrong-tenant isolation; entry permission plus source-widget permission; and route-level authenticated requests proving private metadata and values are not disclosed.

This is a development review finding only. No source code, provider registration, merge or deployment was changed.
