# ARNA Universal Dashboard Management Engine — Architecture Decision 2.0.0

**Decision ID:** ARNA-UDME-ADR-2.0.0  
**Status:** Owner-authorized architecture baseline  
**Decision date:** 2027-01-02 (EAT)  
**Canonical architecture:** UDME v2.0.0  
**API authority:** `akefadaka-git/arna-api`  
**App consumer:** `akefadaka-git/arna-app`  
**Supersedes:** The unresolved 24-domain disposition in `ARNA-UDM-V2-DOMAIN-CATALOGUE-DISPOSITION-001.md` for the target catalogue decision only.  
**Does not supersede:** The v2.0.0 wire contract, existing authorization policy, domain ownership boundaries, or W1.2 family-runtime scope freezes.

## 1. Decision

ARNA will implement **one canonical, database-driven Universal Dashboard Management Engine (UDME) v2.0.0**. It will support a versioned enterprise dashboard hierarchy across Global, Executive, Platform, Application, Domain, Department/Functional, and personalized views.

The target business-domain catalogue is **D01–D30 (30 domains)** as enumerated in §3. The prior conservative 24-domain disposition is superseded for this target architecture. The 30-domain target is now the governing design target; activation of domain nodes remains gated on completing the canonical owner/key/application/provider/permission mapping and publishing a versioned catalogue artifact. This decision does not fabricate those mappings or authorize automatic permission grants.

**D08 is Task & Work Management.** D08 owns task/work-item lifecycle, assignment, prioritization, dependencies, execution status, and task-level reporting. It does not absorb Organization & Structure, project/programme/portfolio governance, HR/personnel records, calendar scheduling, or domain-specific approval authority.

**Organization & Structure remains a separate organizational master-data capability and remains unassigned to a D01–D30 domain owner pending an explicit ownership mapping.** It is not folded into D08 and does not create a D31. Organizational units and reporting relationships may be referenced by authorized domains through stable organization identifiers and domain-owned contracts.

## 2. Canonical hierarchy and identity

The supported hierarchy is:

`Global → Executive → Platform → Application → Domain → Department/Functional`

Personal dashboards are personalized views over already-authorized resources; they are not an authority tier and cannot expand scope.

Canonical node types remain `global`, `executive`, `platform`, `application`, `domain`, `department`, and `functional`. Nodes have stable opaque IDs, explicit parent IDs, owners, lifecycle state, manifest versions, and independently enforced entry permissions. Reject duplicate IDs, cycles, orphan nodes, invalid parent/type pairs, unknown catalogue revisions, and unapproved owner mappings.

Dashboard-family identifiers **DB01–DB30** identify dashboard/presentation families only. Business-domain identifiers **D01–D30** identify business domains only. These namespaces are disjoint and must never be substituted for one another.

## 3. Target business-domain catalogue

The following 30-domain target is normative for architecture planning. The canonical machine-readable catalogue must subsequently add immutable keys, descriptions, accountable owner, contributing applications/platforms, permission vocabulary, provider contracts, lifecycle state, and effective revision for each row.

| ID | Target domain |
|---|---|
| D01 | Corporate Strategy & Enterprise Planning |
| D02 | Enterprise Performance Management |
| D03 | Corporate Governance & Board Management |
| D04 | Enterprise Risk Management |
| D05 | Compliance & Internal Control Management |
| D06 | Legal & Regulatory Affairs |
| D07 | Project, Programme & Portfolio Management |
| D08 | Task & Work Management |
| D09 | People & Human Capital Management |
| D10 | Shareholder & Ownership Management |
| D11 | Finance & Accounting Management |
| D12 | Treasury & Cash Management |
| D13 | Loan & Credit Management |
| D14 | Wallet & Digital Financial Services |
| D15 | Procurement & Supplier Management |
| D16 | Inventory & Supply Chain Management |
| D17 | Sales, Marketing & Customer Relationship Management |
| D18 | Operations & Service Delivery Management |
| D19 | Enterprise Asset & Facilities Management |
| D20 | Documents & Records Management |
| D21 | Communication & Stakeholder Engagement |
| D22 | Calendar, Events & Scheduling Management |
| D23 | Enterprise Reporting & Business Intelligence |
| D24 | Information Technology & Digital Systems Management |
| D25 | Investment & Capital Management |
| D26 | Business Development & Strategic Partnerships |
| D27 | Corporate Development, Mergers & Acquisitions |
| D28 | Product, Service & Innovation Management |
| D29 | Grants, Funding & Financing Management |
| D30 | Enterprise Investment Asset Portfolio |

A later catalogue revision may refine labels or ownership through a recorded, versioned decision; it must not silently renumber or reuse a retired key. The current target list does not by itself assert that every domain is already implemented, staffed, permissioned, or exposed in the application.

## 4. Canonical engine responsibilities

The API is authoritative for node registry, catalogue resolution, authorization, tenant/legal-entity/resource scope, provider registration and execution, metric calculation, composition, classification, lineage, freshness, cache policy, publication, and audit.

The App is a typed consumer and renderer. It may manage presentation preferences and layouts only through authorized APIs; it cannot grant permissions, select arbitrary providers, resolve authority-bearing scope, or calculate authoritative business metrics.

The database stores versioned dashboard definitions, node/widget assignments, provider metadata, metric definitions, layouts, templates, role/user assignments, filters, saved views, report/alert/subscription definitions, public projection publication state, configuration revisions, and audit events. Existing ARNA identity, role, permission, tenant, and domain records remain authoritative; UDME must reference them rather than create duplicate authority tables.

Database-driven configuration is declarative only. Do not execute arbitrary SQL, JavaScript, expressions, templates, or component imports stored in the database. Providers remain trusted, allowlisted server-side code implementing read-only contracts.

## 5. Security and data-governance invariants

1. Enforce access at navigation, route, API, node, widget, action, and record/data-scope layers.
2. Authenticate and resolve trusted application, tenant, legal entity, and principal context server-side. Client selectors cannot broaden authority.
3. Independently authorize node entry and every widget; family/node access never implies widget access.
4. Resolve only registered providers and execute read-only, bounded operations.
5. Preserve tenant, legal-entity, application, domain, and resource isolation. Cross-tenant aggregation requires explicit permission and a reviewed safe aggregation policy.
6. Shareholder, Committee, Board, and Employee access to Finance remains limited to personal transactions/own records and explicitly authorized records; it does not imply corporate ledgers, other people's records, approvals, cashier, or administration access.
7. Workforce receives no blanket default grant. Every role/domain grant must be explicit and evidence-backed.
8. Missing, stale, partial, unavailable, forbidden, timed-out, and failed data are distinct states; never synthesize zero or healthy status.
9. Private data defaults to `private, no-store`. Cache keys include all effective security dimensions; no cross-principal, tenant, entity, or permission-version leakage.
10. Privileged configuration changes, publication, permission changes, and sensitive access are audited according to their respective durable/fail-closed policies.
11. Public Site uses separately allowlisted public projections and never private registry discovery.
12. Existing domain services retain ownership of business rules and authoritative data.

## 6. Version and compatibility policy

- UDME v2.0.0 is the canonical long-term universal architecture and uses the existing v2.0.0 API wire-contract baseline.
- The W1.2 family runtime remains a bounded compatibility/transition slice using API runtime contract 1.0.0 and manifest schema 1.1.0. It is not the universal v2 engine and must not import v2 DTOs, registry semantics, endpoints, or renderer assumptions.
- No second competing universal engine is to be created. Any temporary adapter must be explicit, versioned, narrow, and covered by paired contract tests.
- Breaking wire changes require a new major contract version. Catalogue changes require a catalogue revision and migration/compatibility plan.
- Existing Workspace, Executive Overview, Admin Console, Finance, Shareholder Portal, and Public Site routes/authentication boundaries remain intact until a replacement has passed paired acceptance.

## 7. Delivery gates

The ordered work packages are:

1. **ARNA-UDME-001 — Architecture and governance freeze:** this decision, catalogue target, compatibility boundary, D08 ownership, and ownership gaps.
2. **ARNA-UDME-002 — Current-main branch reconciliation:** reconcile API #464/#468 and App #304 without dropping relevant W1.2 behavior or carrying stale unrelated changes.
3. **ARNA-UDME-003 — Canonical v2 contract and schemas.**
4. **ARNA-UDME-004 — Persistent database schema and migrations.**
5. **ARNA-UDME-005 — Versioned node/widget/provider registry.**
6. **ARNA-UDME-006 — Authorization and scope engine.**
7. **ARNA-UDME-007 — Provider/composition engine.**
8. **ARNA-UDME-008 — Discovery, composition, and health APIs.**
9. **ARNA-UDME-009 — App client, navigation, renderer, and widget states.**
10. **ARNA-UDME-010/011 — Global/platform and application dashboards.**
11. **ARNA-UDME-012 — D01–D30 domain integration after catalogue ownership mapping.**
12. **ARNA-UDME-013 — Admin Studio, publication, audit, and enterprise acceptance.**

**Hard gate:** ARNA-UDME-003 through ARNA-UDME-013 do not begin until ARNA-UDME-001 and ARNA-UDME-002 are reconciled and their exact current-main commits are recorded. In particular, no database schema, migration, seeder, registry persistence, or universal engine implementation starts before that gate is met.

## 8. Explicit non-authorization

This architecture decision does not authorize production deployment, production database migrations or seeders, permission grants, release activation, destructive data changes, PR merging before implementation acceptance, or deletion of unrelated/unmerged branches. The user performs production installation and Plesk operations. Repository implementation and CI evidence are separate from production operations.
