# ARNA Enterprise Implementation Master Plan & Architecture Constitution

**Document ID:** ARNA-EPMP-001  
**Version:** 1.0.0  
**Status:** Proposed baseline committed at the owner's direction; implementation remains gated by the approvals and evidence defined herein  
**Canonical repository:** `akefadaka-git/arna-api`  
**Canonical branch:** `main`  
**Canonical path:** `docs/architecture/ARNA-ENTERPRISE-IMPLEMENTATION-MASTER-PLAN-001.md`  
**Product:** Maale Arna Smart System (ARNA)  
**Company:** Maale Arna Share Company  
**Language and localization:** Amharic-first; Ethiopian calendar first; Gregorian calendar supported  
**Design principle:** One platform · One design language · All experiences  
**Architecture style:** Governed modular enterprise platform, API-first, event-capable, security-first, offline-aware  
**Document owner:** Product/system owner (explicitly authorized owner)  
**Effective baseline:** The Git commit containing this document, subject to owner approval of any explicitly marked decision gates.

---

## 0. Constitution, authority and change control

### 0.1 Purpose

This document is the controlling product, enterprise architecture, security, integration and implementation plan for ARNA. It establishes the intended system boundaries, domain responsibilities, application experiences, authoritative records, agent model, access controls, delivery sequence and acceptance gates. All subsequent specifications, issues, pull requests, schemas, APIs, user interfaces, automation and release decisions must trace to this document.

This is a plan and architecture constitution, not evidence that every described capability already exists or is production-ready. Existing code, migrations, tests, deployments and integrations must be reconciled before implementation. No planned feature may be represented as delivered without exact-commit evidence.

### 0.2 Authority hierarchy

When sources conflict, apply this order:

1. Applicable law, binding regulatory requirements and duly approved company resolutions.
2. Explicit written authorization or decision by the system owner, within their authority.
3. This approved and versioned architecture constitution.
4. Approved domain specifications and decision records that are consistent with this constitution.
5. Implementation details, code comments, tickets and informal discussions.

A lower-level artefact cannot silently override a higher-level rule. If a conflict is found, stop the affected work, record the conflict and request an authorized decision.

### 0.3 Immutable-baseline rule

After the owner explicitly approves this baseline, it is immutable by default. No agent, developer, administrator, department, contractor, automated workflow or AI model may silently edit, replace, reinterpret, downgrade or supersede it.

A change requires all of the following:

- A written change request identifying the exact section and proposed wording.
- A reason, business benefit, risk assessment and alternatives.
- Impact analysis covering data, APIs, security, permissions, finance, integrations, migration, user experience, cost, schedule and existing deployments.
- Backward-compatibility and rollback analysis.
- Explicit owner authorization for the specific change.
- A new version and a decision record; preserve the prior version and its Git history.
- Review and verification evidence before the new version becomes the active baseline.

Routine elaboration may clarify implementation details without changing approved intent. If elaboration changes scope, authority, data ownership, user rights, security posture, or an acceptance condition, it is a constitution change and requires authorization.

GitHub branch protection, CODEOWNERS, required reviews and signed/tagged release practices should reinforce this rule. Repository administrators can technically bypass controls; therefore repository permissions and audit records must be configured to make unauthorized changes difficult and detectable. Do not claim Git alone makes a document legally immutable.

### 0.4 Execution boundaries

- No merge, production deployment, production migration, production data mutation, DNS change, payment activation, external social posting, or irreversible action without the owner's explicit authorization.
- Work is developed in draft branches and draft PRs until all applicable gates pass.
- The owner retains production, hosting/Plesk and production-migration responsibility.
- No SSH access is part of this plan.
- Use free GitHub Actions where practical; no paid CI/browser automation or account top-ups are assumed.
- Every reported CI result must identify the direct run URL, run ID, state, exact commit SHA, jobs, test counts, skipped tests and artifacts when available.
- Never infer production readiness from a green test run alone.

### 0.5 Baseline decisions and unresolved gates

The following are architecture defaults for planning. They are not permission to activate external services or perform production changes.

| Decision | Baseline architecture | Gate / limitation |
|---|---|---|
| Initial enterprise | Maale Arna Share Company as the first tenant/legal entity; model branches, departments and future entities explicitly | Confirm legal-entity and consolidation rules before production accounting |
| Tenant architecture | Tenant-aware from inception; strict tenant isolation; do not introduce unnecessary multi-tenant complexity into the first deployment | Security review and isolation tests required |
| Commerce | Company-owned products/services first; design extension points for a marketplace | Multi-vendor marketplace requires a separate owner-approved phase |
| Accounting authority | ARNA Finance is the intended corporate subledger/ledger authority for ARNA-managed books; support controlled external accounting/bank/tax interfaces | Confirm chart of accounts, statutory reporting, tax treatment and migration/cutover before go-live |
| Social accounts | Official corporate accounts first; allow explicitly delegated department/brand accounts | Each platform's API eligibility, account ownership, scopes, review and rate limits must be verified |
| Iroka | Iroka is the owner's personal AI platform; it owns and governs specialized agents | Personal Iroka data is private and not exposed to ARNA |
| ARNA AI | ARNA AI is an Iroka-owned enterprise agent delegated to ARNA under a separately revocable enterprise grant | Agent gateway, identity, scopes and audit must pass before access to enterprise systems |
| External enterprises | Architect for future isolated deployments of Iroka agents; no cross-company data sharing | Any additional company deployment requires separate tenant, contract, keys, policy and authorization |
| Architecture style | Start with a modular Laravel application and explicit domain boundaries; extract services only for demonstrated scale, security, deployment or ownership reasons | No premature microservice decomposition |
| Localization | Amharic-first, Ethiopian calendar-first, Gregorian support, timezone Africa/Addis_Ababa as the target | Validate locale, calendar arithmetic, official translations and legal requirements per domain |

Any unresolved legal, accounting, tax, banking, privacy, data residency, payment, telecom or platform-policy question is a release gate—not an invitation to invent a rule.

---

## 1. Product vision and system principles

ARNA is the integrated Smart System of Maale Arna Share Company. It is an enterprise operating platform, not merely an admin dashboard, accounting package or collection of unrelated applications.

### 1.1 Product objectives

1. Give the company one coherent digital operating environment.
2. Connect governance, strategy, departments, people, projects, finance, shareholders and operations.
3. Maintain authoritative, traceable business records and decisions.
4. Provide Amharic-first and Ethiopian-calendar-first experiences without excluding English or Gregorian reporting.
5. Expose capabilities through role-appropriate web, mobile, public and partner experiences.
6. Integrate communication, social media, commerce and logistics through controlled adapters.
7. Use Iroka-governed ARNA AI to assist people and processes without bypassing corporate authority.
8. Support offline-aware field and mobile workflows where safe and technically appropriate.
9. Preserve security, privacy, auditability, recoverability and operational continuity.
10. Evolve through measured, evidence-backed releases rather than uncontrolled feature accumulation.

### 1.2 Non-negotiable principles

- One authoritative owner per business record and decision.
- No hidden business rules or invisible approvals.
- Least privilege, deny by default and separation of duties.
- Tenant and organizational boundaries enforced server-side.
- Human accountability for consequential decisions.
- AI proposes and assists; deterministic policy services authorize.
- Financial records use controlled double-entry accounting.
- Immutable or append-only evidence where legally and operationally required.
- Idempotent integration and transaction processing.
- Explicit lifecycle/state transitions for sensitive entities.
- Localization is a domain capability, not cosmetic string translation.
- Every capability has an owner, API contract, data classification, permission model, audit policy and acceptance tests.
- A capability is not production-ready until security, data, operational and user acceptance gates are satisfied.

---

## 2. Enterprise architecture overview

### 2.1 Logical layers

1. **Experience layer:** Workspace, Shareholders Portal, Admin, Finance, Public, mobile and partner interfaces.
2. **Application/domain layer:** modular business domains, use cases, policies, state machines and domain services.
3. **Integration layer:** API gateway, webhooks, provider adapters, message delivery, import/export and partner interfaces.
4. **Data layer:** transactional relational store, object/document storage, search, analytics and governed knowledge.
5. **Intelligence layer:** Iroka agent gateway, ARNA AI, model gateway, retrieval, evaluation and agent tools.
6. **Security/control layer:** identity, access policy, secrets, audit, security monitoring, configuration and release controls.
7. **Infrastructure/operations layer:** hosting, CDN/WAF, reverse proxy, application runtime, queues, backups, observability and disaster recovery.

### 2.2 Architecture style

Use a modular monolith for the current Laravel API unless measured requirements justify extracting a service. Domain modules must have explicit ownership and internal interfaces. Avoid cross-domain direct table writes. Use application services, domain events and stable API contracts. Background work runs through durable queues where available. A transactional outbox/inbox pattern is preferred for reliable event publication and idempotent consumption.

A service is eligible for extraction only when at least one documented reason exists: independent scaling, security isolation, distinct availability requirement, independent release cadence, specialized runtime, or organizational ownership. Extraction requires an ADR, operational cost model, data consistency plan and rollback strategy.

### 2.3 Core technical baseline

- Backend: existing Laravel/PHP ARNA API; verify exact deployed and repository versions before each change. The known project target is PHP 8.3 and Laravel 12 with a framework maintenance target of at least 12.74; reconcile actual lockfile and runtime before enforcing.
- Frontend: existing ARNA application repository using Vue/TypeScript; preserve established routes and compatibility contracts.
- Android: Kotlin/Jetpack Compose where native mobile capability is required.
- Database: existing MySQL 8 family; validate actual production engine/version, SQL modes, collation, isolation and grants.
- API: versioned REST/JSON with OpenAPI contracts; webhooks for approved asynchronous external exchange.
- Authentication: existing Laravel Sanctum where appropriate; do not assume a token is sufficient for high-risk service-to-service access.
- Files: private object/file storage by default; public delivery only through explicit publication rules and safe signed/controlled URLs.
- Queues/cache/search/analytics: select based on hosting capability, measured need, recoverability and cost; avoid unverified infrastructure dependencies.
- CI: GitHub Actions with exact-SHA verification, bounded jobs, test evidence and artifacts.
- Observability: structured logs, correlation IDs, metrics, traces where feasible, health/readiness checks and alerting.

The technology choices are implementation constraints to reconcile, not a mandate to introduce every possible infrastructure product.

---

## 3. Applications, platforms and navigation

### 3.1 Five primary experiences

**ARNA Workspace**
- Personal work dashboard, tasks, calendar, meetings, documents, approvals, projects, departmental work, collaboration, notifications and knowledge.
- Role-scoped launcher showing only authorized applications.
- Warm Welcome / updates and notification entry point followed by a standalone application launcher.
- Offline-aware reading and drafts where safe; sync conflicts must be explicit.

**Shareholders Portal**
- Verified shareholder profile, shareholding and transaction history, statements, dividend information, notices, meeting documents, voting/election workflows where legally approved, forms, service requests and secure communications.
- Eligibility and voting rules must be based on approved corporate records and resolutions.
- Shareholders see only their own records and explicitly authorized public/meeting material.

**Admin Console**
- Enterprise control plane for organization, users, roles, permission policies, app registry, configuration, integration registry, Iroka/ARNA AI connection, workflow definitions, audit, notifications, security settings and operational status.
- Admin console visibility does not itself confer authority to perform every action.

**Finance**
- Accounting, chart of accounts, journals, AP/AR, cash/bank, budgets, treasury, fixed assets, inventory valuation interfaces, project costing, tax, shareholder finance and reports.
- Enforce posting periods, approvals, reconciliation and audit evidence.
- Separate preparation, review, approval and posting roles.

**Public Platform**
- Corporate website, approved public information, product/service catalogue, announcements, public legal documents and permitted customer entry points.
- Public routes and legal content endpoints remain stable; preserve existing `/legal` and `/legal/:slug` behavior unless a separately approved change says otherwise.
- Public content must not expose internal tenant records or unpublished drafts.

### 3.2 Additional workspaces as modules

Executive Command Center; Strategy & Planning Studio; Performance Center; Organization Management; CRM; Procurement; Inventory/Warehouse; Commerce; Logistics; Social Media & Communications Console; Risk & Audit; Iroka/AI Operations; Security Operations; Developer/Integration Portal; Field Operations; Knowledge & Records.

These are capability workspaces within the platform, not necessarily separate deployable applications.

### 3.3 Navigation and design system

- One ARNA design language (NEXUS / Light Fusion direction), consistent tokens, typography, spacing, icons, responsive layouts and interaction patterns.
- Amharic is the default language experience; English is supported. Other languages require translation governance.
- Ethiopian calendar is the primary calendar display; Gregorian equivalent is available for interoperability and reporting.
- Every date/time value is stored and exchanged in an unambiguous canonical representation; locale formatting occurs at the presentation boundary.
- Role-aware launcher, accessible navigation, visible loading/error/empty states, keyboard support and mobile-first responsive behavior.
- No app or navigation item should appear as usable if access is denied; server authorization remains authoritative.
- Design-system changes must not silently alter legal, finance or approval semantics.

---

## 4. Enterprise domain catalogue and ownership

Each domain must publish: purpose, accountable business owner, data owner, system-of-record designation, key entities, lifecycle, APIs, events, permissions, audit requirements, integrations, KPIs, retention and acceptance tests.

### 4.1 Governance and enterprise management

1. **Corporate Governance:** Board, general assembly, committees, resolutions, policies, delegations, meeting cycles, attendance, minutes and action registers.
2. **Organization Management:** legal entity, branches, departments, units, positions, reporting lines, leaders, coordinators, employee assignments, transfers and organizational history.
3. **People & HR:** employee records, recruitment, onboarding, leave, attendance, performance, learning, payroll interface and separation.
4. **Strategy & Planning:** multi-year strategy, annual corporate plan, department plans, team plans, individual objectives, budgets, initiatives, dependencies and review cycles.
5. **Performance Management:** KPI/OKR/scorecard definitions, targets, actuals, evidence, variance, corrective actions and performance reviews.
6. **Project & Portfolio Management:** project proposals, prioritization, charters, plans, milestones, risks, dependencies, budgets, teams, change control and closure.
7. **Risk, Compliance & Internal Audit:** risk register, controls, assessments, findings, remediation, evidence, audit plans and regulatory obligations.
8. **Legal & Contract Management:** legal matters, contract lifecycle, approvals, obligations, renewals, disputes and controlled legal templates.
9. **Records & Knowledge Management:** document classification, versioning, retention, legal holds, registry, metadata, access, archival and disposal.
10. **Service & Workflow Management:** service catalogue, requests, incidents, changes, approvals, SLA and escalation.

### 4.2 Core business operations

11. **Finance & Accounting:** GL, AP, AR, journals, receipts, payments, bank/cash, budgets, treasury, fixed assets, cost centers, tax, close and reporting.
12. **Shareholder & Equity Management:** shareholder identity, KYC status, share register, share transactions, certificates/statements, eligibility, dividend and meeting rights.
13. **Procurement & Supplier Management:** requisitions, sourcing, quotations, evaluation, purchase orders, supplier onboarding, contracts, receiving and invoice matching.
14. **Inventory & Warehouse:** item master, units, locations, lots/serials, stock movements, counts, reservations, valuation and replenishment.
15. **Sales & CRM:** leads, contacts, accounts, opportunities, quotations, orders, customer service, complaints, consent and customer history.
16. **Commerce & Order Management:** catalogue, pricing, availability, cart, checkout, order, payment state, fulfillment, cancellation, returns and refunds.
17. **Logistics & Shipment:** carrier, shipment, parcel, dispatch, tracking events, delivery attempts, proof of delivery, exceptions and reverse logistics.
18. **Operations & Facilities:** assets, work orders, maintenance, facilities, utilities, operational checklists and service continuity.
19. **Communications & Social Media:** approved content, publishing calendar, channel connections, moderation, inbox, campaigns, listening and analytics.
20. **Customer & Partner Services:** customer portals, partner onboarding, support cases, service requests, notices and feedback.

### 4.3 Intelligence and digital ecosystem

21. **Iroka / ARNA AI integration:** delegated agent access, tool registry, knowledge boundaries, policy, execution approvals, evaluation and audit.
22. **Enterprise Data & Analytics:** governed metrics, semantic definitions, reporting, data quality, lineage, export and analytics access.
23. **Integration & Developer Platform:** API clients, webhooks, provider adapters, developer documentation, scopes, quotas, test environments and versioning.
24. **Security & Administration:** identity, authorization, configuration, secrets, session policy, audit, security monitoring, incident response and release governance.

The catalogue is a target domain map. It does not assert all domains are currently implemented.

---

## 5. Organization model and authority

### 5.1 Approved functional department catalogue

The organization model must support the twelve approved functional departments:

1. Board Secretariat
2. General Management
3. Finance
4. Human Resources
5. Procurement
6. Legal & Compliance
7. Operations
8. Sales & Marketing
9. Technology & Digital
10. Internal Audit & Risk
11. Records & Registry
12. Project Management Office (PMO)

Departments are configurable records, not hard-coded role names. Each department supports a leader, coordinator(s), members, effective dates, reporting relationships, cost center, mandate, objectives and delegated permissions. Changes to department structure are versioned and auditable.

### 5.2 Organization Management capabilities

- Create, update, deactivate and version departments and organizational units.
- Assign department leaders and coordinators with effective dates.
- Assign employees to positions, teams and cost centers.
- Transfer employees with source/destination approval and history.
- Create projects, project teams, project roles and scoped project permissions.
- Support matrix reporting without granting broad access.
- Preserve historical organization structure for reports and audit.
- Link departments to annual plans, budgets, KPIs, risks and projects.
- Enforce separation between HR record ownership and line-manager visibility.

### 5.3 Roles

Roles are templates for permissions, not a substitute for resource-level policy. The initial catalogue includes:

**Governance/executive:** super_admin, platform_admin, tenant_admin, Board Member, Board Chair/President, Board Secretariat, General Manager/CEO, COO, CFO, department head, committee chair, company secretary.

**Finance:** finance manager, accountant, senior accountant, AP officer, AR officer, cashier, treasury officer, budget officer, payroll officer, finance reviewer, finance approver, controller.

**Assurance/legal:** internal auditor, external auditor (time-limited read-only scope), risk officer, compliance officer, legal counsel, records officer.

**People/operations:** HR manager, HR officer, employee, operations manager, project manager, project coordinator, procurement manager, procurement officer, warehouse manager, warehouse operator, sales manager, sales representative, customer support agent, communications/social media manager, content editor.

**Technology:** security administrator, application administrator, developer, integration administrator, data steward, AI administrator (ARNA-scoped), support operator.

**External:** shareholder, customer, supplier, carrier/fulfillment partner, external reviewer, regulator portal user where applicable.

Role names and mappings must be reconciled with existing production accounts and existing roles before migration. Never rename or remove existing roles blindly.

### 5.4 Authorization model

Use hybrid RBAC + ABAC, with relationship checks (ReBAC) where useful.

- **RBAC:** role-based baseline capabilities.
- **ABAC:** tenant, department, branch, project, ownership, sensitivity, time, status, approval limit, employment state and contextual attributes.
- **ReBAC:** relationships such as shareholder-to-own-account, manager-to-team, project-member-to-project and auditor-to-assigned-audit.
- **Policy enforcement:** server-side policy service/middleware and domain authorization; never trust UI hiding.
- **Default:** deny if subject, tenant, resource, action or policy context is missing or ambiguous.
- **Scopes:** resource and action scoped, time-limited, purpose-bound where appropriate.
- **Delegation:** explicit, bounded, expiring, revocable and auditable.
- **Break-glass:** emergency access is time-limited, justified, alerted, reviewed and logged.

### 5.5 Segregation of duties

At minimum, enforce incompatible duties for:
- Supplier creation vs supplier payment approval.
- Requisition vs purchase approval and goods receipt where feasible.
- Journal preparation vs approval/posting.
- Payment preparation vs release.
- Bank reconciliation vs transaction creation.
- Payroll preparation vs payroll approval/payment.
- Share register change vs independent approval.
- Dividend calculation vs authorization and disbursement.
- User/role administration vs audit-log administration.
- Social content drafting vs final publication for high-risk channels.
- AI recommendation vs human authorization of consequential action.

Define approval limits, quorum, delegation, escalation and substitution in a separate approved authority matrix. Do not invent monetary thresholds.

---

## 6. Identity, KYC and privacy

### 6.1 Identity lifecycle

Registration/invitation → identity proofing → account activation → authentication → authorization → periodic review → suspension/reactivation → offboarding → retention/deletion under policy.

Support verified email/phone where appropriate, MFA for privileged and high-risk access, secure recovery, session revocation, device/session visibility, password hashing, rate limiting and suspicious-login controls.

### 6.2 KYC lifecycle

KYC is a governed workflow, not a single boolean field:

1. Collect minimum required identity data and purpose.
2. Present privacy notice and capture consent/legal basis where required.
3. Verify identity through approved evidence and approved verification methods.
4. Validate required fields, document quality and expiry.
5. Conduct duplicate/entity resolution with human review for ambiguous matches.
6. Apply risk assessment under an approved, explainable policy.
7. Route exceptions and enhanced due diligence to authorized reviewers.
8. Approve, reject, request information or suspend with reason and evidence.
9. Monitor refresh dates, changed circumstances and document expiry.
10. Retain, restrict, archive or dispose according to approved retention and legal-hold policy.

KYC subject types include shareholder, supplier, customer, employee and other counterparties, each with a distinct data schema and legal purpose. Do not collect every field for every subject. Do not implement sanctions/PEP screening or biometric verification until legal basis, provider legitimacy, data handling, false-positive process and approval are established.

### 6.3 Privacy and data classification

Classify data as public, internal, confidential, restricted or specially protected. Map every field/data set to purpose, owner, lawful basis, access group, retention, export restrictions, encryption and audit policy.

- Minimize collection and default to private.
- Encrypt in transit and at rest where supported.
- Mask sensitive identifiers in logs and screens.
- Separate identity documents from ordinary profile data.
- Prevent secrets, tokens, bank credentials and full identity documents from entering AI prompts or analytics by default.
- Support access/export/correction/deletion workflows subject to legal retention obligations.
- Record consent and its version where consent is the applicable basis.
- Apply retention schedules and legal holds; do not delete evidence under hold.

Legal counsel must validate applicable Ethiopian laws, regulations and sector-specific obligations before production use.

---

## 7. Finance and accounting architecture

### 7.1 Finance modules

- Chart of Accounts and account governance.
- General Ledger and journal lifecycle.
- Accounts Payable and supplier settlement.
- Accounts Receivable and customer receipts.
- Cash and bank management.
- Bank statement import and reconciliation.
- Budgeting, forecasts and budget controls.
- Treasury and cash-flow management.
- Fixed assets, depreciation and disposals.
- Inventory valuation integration.
- Project and department cost accounting.
- Tax configuration and statutory reporting.
- Period close, consolidation and management reporting.
- Share capital, shareholder transactions and dividends.
- Audit evidence and financial document attachments.

### 7.2 Accounting invariants

- Double-entry: every posted journal balances in functional currency.
- Posted journals are immutable; corrections use reversals/adjustments with references.
- Draft, submitted, reviewed, approved, posted, reversed and voided states are distinct.
- Period locks and reopening require explicit authority and audit.
- Currency, exchange rate source/date and rounding policy are explicit.
- Every transaction has source, actor, timestamps, tenant/entity, cost center/project where applicable and supporting evidence.
- Payment execution is separate from payment instruction approval.
- Idempotency keys prevent duplicate posting/settlement from retries.
- Reconciliation differences remain visible until resolved; no silent balancing entries.
- Financial reports must reconcile to underlying ledger balances and declared accounting basis.

### 7.3 Chart of Accounts and localization

Maintain the approved four-digit account coding convention and canonical 79-account register as the initial controlled baseline. Preserve existing account codes and historical references. Any additions, deactivations, hierarchy changes or mappings require finance governance and effective dates. Do not renumber accounts to make the schema convenient.

Support Ethiopian fiscal/calendar periods and Gregorian equivalents. Store transaction instants and accounting dates separately where necessary. Tax rules, statutory reports, currency and exchange-rate policy require finance/legal approval.

### 7.4 Shareholder financial lifecycle

- Shareholder identity and KYC status.
- Share subscription, payment, transfer, cancellation and adjustments.
- Share balance and transaction ledger.
- Historical transactions from September 2016 E.C. with source/evidence and provenance.
- Registration date rules must be approved; the proposed 20 September 2016 E.C. first-qualifying-transaction rule is not automatically applied without record-level validation.
- Service payment target of 5% of subscribed capital is a configurable policy candidate requiring corporate/legal confirmation.
- Dividend records: manually entered historical dividends for 2016–2018 E.C.; automatic per-share calculation from 2019 E.C. onward only after validating approved resolutions, source data and eligibility rules.
- Eligibility determined by the approved eligibility date and validated share register.
- Legal reserve target up to 20% of share capital must follow applicable law, audited balances and approved company resolutions; do not hard-code a universal accrual without validation.
- Dividend proposal, review, approval, payment instruction, settlement and shareholder statement are separate states.
- Shareholder portal must show only authorized, reconciled records.

No historical financial data should be fabricated or silently overwritten. Import requires reconciliation, exception report, source file provenance, maker-checker review and owner-approved cutover.

### 7.5 Finance acceptance

- Trial balance balances for each period.
- Journals cannot be posted unbalanced or to locked periods.
- Reversal and correction preserve original history.
- Duplicate API/job delivery does not duplicate a posting.
- Role/limit/SoD matrix is enforced at API level.
- Reconciliation reports identify unmatched items.
- Shareholder share balances reconcile to approved register.
- Dividend calculations reproduce approved resolutions and eligibility snapshots.
- Financial reports reconcile to the ledger and disclose filters, currency, period and basis.

---

## 8. Strategy, annual planning and performance management

### 8.1 Planning hierarchy

Company strategy → strategic objectives → multi-year outcomes → annual corporate plan → department plans → team plans → individual objectives → initiatives/projects/tasks → budget/resource commitments → KPI/OKR measures → periodic review and corrective action.

Each plan has owner, period, version, approval state, strategic alignment, assumptions, dependencies, risks, resource needs, baseline, target, actual, evidence, status and review history.

### 8.2 Planning cycles

- Strategic planning: multi-year horizon, approved by competent governance authority.
- Annual corporate planning: consolidated company objectives, targets, initiatives and budget.
- Department planning: departmental contributions, owners, resource plan and KPIs.
- Project/initiative planning: scope, benefits, deliverables, schedule, dependencies, risks and costs.
- Quarterly/monthly reviews: performance, variance, forecast and corrective actions.
- Individual performance: role-relevant objectives with documented review and appeal process.

Calendar periods must support Ethiopian fiscal/calendar rules and Gregorian reference dates.

### 8.3 KPI/OKR/Balanced Scorecard model

Every metric requires:
- Stable metric ID and name.
- Business definition and purpose.
- Formula and aggregation rule.
- Unit, polarity (higher/lower/target-range), precision and currency if relevant.
- Owner, data steward and source system.
- Baseline, target, thresholds and effective period.
- Frequency and expected latency.
- Segmentation dimensions.
- Data-quality rules and evidence.
- Restatement policy and version history.
- Access classification and publication audience.

Use Balanced Scorecard perspectives where appropriate: financial, customer/stakeholder, internal process, and learning/growth. Use OKRs for outcomes and initiatives; KPIs for ongoing performance. Do not conflate task completion with business outcome.

### 8.4 Performance logic

- Calculate from versioned metric definitions.
- Distinguish actual, forecast, target, baseline and manually adjusted values.
- Preserve numerator/denominator and source evidence.
- Flag missing/stale data rather than silently treating it as zero.
- Explain variance and confidence; avoid opaque employee ranking.
- Allow authorized correction with reason and audit.
- Do not let AI invent targets or rewrite approved plans.
- AI may summarize, detect patterns and propose corrective options; owners approve changes.

---

## 9. Commerce, customer service and logistics

### 9.1 Commerce scope

Initial scope is company-owned products and services. Model a future multi-vendor marketplace through extension points, but do not activate vendor tenancy, split settlements or marketplace commissions without a separate approved plan.

Capabilities:
- Product/service catalogue, categories, media, attributes and availability.
- Price lists, discounts, tax and effective dates.
- Customer accounts, consent and addresses.
- Cart, checkout, order confirmation and order lifecycle.
- Payment provider adapter; never store raw card credentials.
- Inventory reservation and fulfillment orchestration.
- Invoice/receipt and accounting integration.
- Cancellation, return, refund and dispute.
- Customer service case and notification.

### 9.2 Order state machine

Draft → submitted → awaiting payment/confirmation → confirmed → allocated → picking/packing → dispatched → in transit → delivered → closed. Exception branches include payment failed, cancelled, backordered, delivery failed, returned, refund pending, refunded and disputed. Every transition must validate preconditions, actor authority and idempotency.

### 9.3 Logistics

- Carrier/provider registry and credentials.
- Shipment and parcel records.
- Dispatch manifests and handoff.
- Tracking events with provider timestamp and ingestion timestamp.
- Delivery attempt, proof of delivery and exception reason.
- Reverse logistics and return-to-stock inspection.
- Carrier performance, cost and SLA analytics.
- Reconciliation between order, shipment, proof of delivery and settlement.

### 9.4 Payments and financial boundaries

Use licensed/approved payment providers and server-to-server verification. Treat client callbacks as untrusted. Verify webhook signatures, amount, currency, merchant reference and idempotency. Separate payment status from order status and ledger posting. Refunds require authorization and traceability. No payment provider may be enabled before commercial, legal, security and reconciliation acceptance.

---

## 10. Communications, Telegram and social media

### 10.1 Social Media Management Console

A central console should manage approved official company channels and explicitly delegated department/brand channels. Candidate platforms include Facebook, Instagram, WhatsApp Business, Telegram, YouTube, TikTok, LinkedIn, X, Pinterest and Google Business Profile. This list is a roadmap, not a guarantee that every platform offers equivalent API access.

Features:
- Channel/account registry and ownership verification.
- OAuth/token lifecycle and scopes.
- Content library, templates, media, translation and brand review.
- Campaign calendar and draft scheduling.
- Approval workflow and publication queue.
- Platform-specific publishing adapter.
- Inbox, comments and moderation where API terms permit.
- Social listening/mentions where API access permits.
- Analytics, campaign attribution and export.
- Failed post retry, duplicate prevention and takedown workflow.
- Audit of author, approver, channel, content version, API response and publication URL.

Platform policies, app review, commercial access, quotas, supported media and regional restrictions must be checked per channel before implementation. Do not scrape or bypass platform restrictions. Do not promise direct messages, listening or publishing where an official API does not support it.

### 10.2 Telegram bot

Telegram is an integration channel, not an authority system. Implement:
- Official bot identity and webhook endpoint.
- Webhook secret validation, TLS and request-size/rate limits.
- Telegram user/chat linking to an ARNA account through a secure one-time challenge.
- Revocable mapping, device/session management and audit.
- Command allowlist and role-aware response.
- Notifications, reminders, workflow status and low-risk requests.
- Deep links to authenticated ARNA pages for sensitive actions.
- No sensitive personal, shareholder, financial or identity document content in ordinary chat by default.
- No approval solely from a Telegram username or message text.
- High-risk action confirmation inside authenticated ARNA with MFA/step-up authentication.
- Idempotent update handling and replay protection.

Bot commands must call ARNA APIs under a linked identity and scoped authorization. The bot must not query the database directly.

### 10.3 Notification service

Unified notification preferences and templates for in-app, email, SMS and Telegram where configured. Record delivery state, provider message ID, retry count and failure reason. Respect consent, quiet hours, localization and sensitive-content minimization. Notifications are not the system of record for approvals.

---

## 11. Iroka and ARNA AI architecture

### 11.1 Ownership principle

Iroka is the owner's personal AI platform. Iroka owns and governs specialized intelligent agents. **ARNA AI is one enterprise intelligent agent owned and governed by Iroka and delegated to serve Maale Arna Share Company.** ARNA uses ARNA AI; ARNA does not own Iroka, its private runtime, personal memory or other personal agents.

ARNA remains authoritative for corporate records, users, decisions, approvals, accounting and transactions. Iroka governs ARNA AI's agent lifecycle and delegated capability boundary. ARNA's data is not automatically copied into Iroka personal memory.

### 11.2 Separation of identities

Every request distinguishes:
1. Human requester identity.
2. Agent identity (for example, `iroka.agent.arna-ai`).
3. Enterprise/tenant identity.
4. Tool/service identity when an action is executed.

The server derives and verifies these values from authenticated credentials and trusted mappings. A client-supplied JSON field is not proof of identity or permission.

### 11.3 Agent Gateway

All ARNA-to-Iroka traffic passes through a secure Agent Gateway:
- Authenticated service-to-service channel.
- Short-lived, audience-bound, scoped credentials.
- Tenant and agent binding.
- Delegated user context or explicit service identity.
- Request schema and payload validation.
- Policy evaluation, rate limiting and quota enforcement.
- Tool allowlist and capability routing.
- Correlation IDs, idempotency and audit.
- Timeout, retry, circuit breaker and safe failure.
- Credential rotation and immediate revocation.

ARNA AI must never receive unrestricted database access, root tokens, Iroka personal credentials or broad administrative scopes.

### 11.4 Delegation modes

**User-delegated:** agent actions are constrained by the initiating user's current ARNA permissions and relevant resource relationships.

**Agent-authorized service mode:** scheduled or event-driven tasks use a dedicated ARNA AI service identity with narrow, explicitly granted scopes, a purpose, owner, expiry/review date and monitoring.

A service identity does not impersonate a human. Actions requiring human authority remain pending until the required human approves them.

### 11.5 Agent capabilities and specialist skills

ARNA AI may expose domain skills for:
- Executive intelligence and briefings.
- Strategy and annual planning.
- Organization and workforce analysis.
- Finance analysis and reconciliation assistance.
- Shareholder information and dividend analysis.
- HR support.
- Procurement and supplier analysis.
- Operations and project monitoring.
- Legal/compliance document retrieval and obligation monitoring.
- Social content planning and analytics.
- Commerce/customer insights.
- Logistics/shipment exception analysis.
- Risk, audit and control monitoring.

These are capabilities/skills within ARNA AI initially, not a requirement to deploy a separate agent for every department. Iroka may orchestrate specialist agents later if isolation, quality or scale justifies it.

### 11.6 Tool and action policy

- Read-only tools first.
- Draft/propose mode next.
- Approval-gated write actions only after domain authorization and testing.
- Bounded autonomous actions only for low-risk, reversible, explicitly authorized workflows.
- Never let the model decide its own permission, approval, or policy exception.
- Never allow AI to approve its own financial, legal, shareholder, HR or governance action.
- Tool inputs are schema-validated and output is treated as untrusted.
- Human review for ambiguous identity matches, adverse KYC decisions, legal conclusions, high-impact personnel decisions and consequential financial operations.
- Prompt injection defenses: treat retrieved documents, emails, web pages and tool output as untrusted data; isolate instructions from content; constrain tools and destinations.
- AI outputs must identify uncertainty and cite internal source records where supported.

### 11.7 Memory and knowledge boundaries

Separate:
- Iroka personal memory (private; inaccessible to ARNA).
- ARNA enterprise knowledge (owned/governed by ARNA).
- ARNA AI task context (purpose-limited and retention-controlled).
- Conversation history (retention governed by policy).
- Model/provider telemetry (minimize and contractually govern).

Use retrieval with document-level access checks, metadata filters, source provenance, versioning and deletion propagation. Retrieval must enforce the requester's ARNA authorization before content is supplied to the model. No cross-tenant retrieval.

### 11.8 Autonomy levels

- L0: no execution; explanation only.
- L1: retrieve and summarize authorized information.
- L2: analyze and recommend.
- L3: prepare drafts and proposed workflow changes.
- L4: execute bounded reversible actions after explicit approval.
- L5: autonomous execution only for narrowly defined low-risk tasks with explicit owner authorization, monitoring, kill switch, rollback and periodic recertification.

No L4/L5 authority is enabled by this document alone. Each capability requires a specific approved policy and acceptance gate.

### 11.9 AI evaluation

Test factual grounding, retrieval authorization, prompt injection, tool misuse, data leakage, hallucination, refusal, fairness, localization, cost, latency, uptime and safe failure. Maintain golden datasets and red-team cases. Version prompts, models, tools, policies and evaluation results. A model upgrade is a controlled change.

---

## 12. API, integration and event architecture

### 12.1 API standards

- Version public and partner APIs; document with OpenAPI.
- Consistent error envelope, pagination, filtering, sorting and validation.
- Authentication and authorization on every protected endpoint.
- Tenant context derived from trusted host/token/session mapping, never caller-controlled tenant selectors.
- Rate limits, request size limits and abuse controls.
- Idempotency for writes and external callbacks.
- Stable identifiers and explicit lifecycle states.
- Backward compatibility and deprecation window.
- Contract tests for clients and providers.
- No internal model/table exposure as a public API contract.

### 12.2 Integration hub

Provider adapters must isolate external schemas from domain logic. Each integration records provider, purpose, owner, scopes, credential reference, environment, health, quota, webhook configuration, data classification and review date.

Capabilities:
- OAuth/token lifecycle and secret rotation.
- Webhook signature verification and replay protection.
- Inbox/outbox and dead-letter handling.
- Retries with bounded exponential backoff and jitter.
- Idempotency and deduplication.
- Correlation IDs and traceability.
- Provider status/health and quota monitoring.
- Manual replay with authorization and audit.
- Sandbox/test environment separation.
- Disable/revoke switch per provider.

### 12.3 Event envelope

Every internal integration event should include event ID, type/version, occurred-at time, producer, tenant/entity, aggregate ID/version, correlation ID, causation ID, schema version and minimal payload. Do not include secrets or unnecessary personal data.

Use transactional outbox for atomic persistence plus event publication. Consumers must be idempotent. Ordering requirements must be explicit per aggregate. Eventual consistency must be visible to users where it affects decisions.

---

## 13. Data architecture and canonical models

### 13.1 Canonical entity families

- Enterprise: Tenant, LegalEntity, Branch, Department, CostCenter, Position, Team.
- Identity: User, Person, Employee, Role, Permission, Delegation, Session, ExternalIdentity.
- Governance: Board, Committee, Meeting, Resolution, Policy, Approval, AuthorityDelegation.
- Planning: Strategy, Objective, AnnualPlan, DepartmentPlan, Initiative, Project, Milestone, Risk, KPI, MetricObservation.
- Finance: Account, Journal, JournalLine, FiscalPeriod, Budget, PaymentInstruction, Receipt, BankAccount, Reconciliation, Asset, TaxRecord.
- Shareholder: Shareholder, Shareholding, ShareTransaction, Certificate, EligibilitySnapshot, DividendResolution, DividendEntitlement, DividendPayment.
- KYC: KycCase, EvidenceDocument, Verification, RiskAssessment, ReviewDecision, ConsentRecord.
- Commerce: Product, Price, Customer, Cart, Order, OrderLine, Payment, Refund, Return.
- Logistics: Warehouse, InventoryItem, StockMovement, Shipment, Parcel, Carrier, TrackingEvent, DeliveryProof.
- Communications: ChannelAccount, ContentItem, Campaign, Publication, SocialInteraction, Notification, Conversation.
- AI: Agent, AgentVersion, AgentGrant, AgentTool, AgentRun, ToolInvocation, PolicyDecision, ApprovalRequest, EvaluationRun.
- Evidence: AuditEvent, Attachment, DocumentVersion, IntegrationEvent, WebhookDelivery, IdempotencyRecord.

### 13.2 Data rules

- Stable primary identifiers; do not rely on mutable names or email addresses as keys.
- Tenant and legal-entity scoping on all applicable records.
- Explicit effective dates for organization, policy, role, price, account and eligibility changes.
- Use decimal types for monetary amounts; define currency and rounding.
- Store instants in UTC where appropriate and retain business date/timezone context.
- Separate source document, extracted data and approved record.
- Preserve provenance for imports and AI-generated suggestions.
- Soft deletion is not an audit strategy; sensitive records require explicit lifecycle and retention.
- Use foreign keys, uniqueness, constraints and indexes to enforce invariants.
- Restrict database grants by runtime role; migration identity differs from application identity.
- Use append-only evidence tables for audit/policy history where required; verify immutability with DB controls and tests.

### 13.3 Data migration

No bulk migration begins without inventory, source mapping, quality profiling, legal basis, backup/restore rehearsal, dry-run, reconciliation report, exception workflow, owner approval and rollback/cutover plan. Historical data must preserve original dates, source evidence, imported-by identity and confidence. Never manufacture missing values.

---

## 14. Security architecture and controls

### 14.1 Perimeter and network

- Managed DNS and TLS.
- CDN and WAF where available.
- Reverse proxy with hardened headers and request limits.
- Application/API boundary with rate limiting and bot/abuse controls.
- Separate production, staging and CI credentials/environments.
- Database not publicly exposed; network/host restrictions and least-privilege grants.
- Private storage and signed access for confidential files.
- Egress restrictions for high-risk services and AI tool execution where feasible.
- Administrative endpoints protected by MFA and restricted access.

### 14.2 Application security

Use OWASP ASVS and OWASP API Security Top 10 as verification references. Apply secure coding, input validation, output encoding, CSRF protections where applicable, SSRF controls, safe file uploads, authorization tests, dependency scanning, secret scanning, SAST where feasible and secure headers.

### 14.3 Identity and secrets

- MFA for privileged roles and sensitive operations.
- Short-lived access tokens; refresh rotation/revocation.
- Secure password hashing and recovery.
- Secrets stored outside source code and logs.
- Per-integration credentials, environment separation and rotation.
- No shared administrator account.
- Service accounts are named, scoped, owned and periodically reviewed.
- Emergency access has expiry and mandatory post-event review.

### 14.4 Data and evidence security

- Encryption in transit and at rest where supported.
- Field-level encryption/tokenization for highly sensitive values where justified.
- Masking/redaction in logs and exports.
- Audit access to restricted records and bulk exports.
- Immutable/append-only logs with controlled retention and export.
- Backups encrypted, access-restricted and restore-tested.
- File malware scanning and content-type validation where supported.
- Legal hold and retention controls.

### 14.5 Security operations

- Centralized structured security events.
- Alerting for privileged role changes, repeated failures, unusual exports, anomalous finance actions, webhook abuse and agent tool misuse.
- Incident classification, triage, containment, eradication, recovery and lessons learned.
- Vulnerability intake, severity, remediation SLA and exception expiry.
- Regular access recertification and integration-secret review.
- Threat modeling for high-risk workflows.
- Disaster recovery and business continuity exercises.

Security targets must be set after measuring hosting capacity and business impact. Do not invent an RPO/RTO and claim it is achievable; approve targets and verify through restore/failover exercises.

---

## 15. Algorithms and decision logic

Algorithms are aids to controlled business processes. Each must have documented inputs, outputs, version, owner, validation, explainability, thresholds, override policy and monitoring.

| Capability | Suitable method | Guardrail |
|---|---|---|
| Authorization | RBAC + ABAC + relationship checks | Deterministic server-side policy; deny by default |
| Workflow | Explicit finite-state machines | Validate every transition and actor |
| Accounting | Double-entry posting and reconciliation | Balanced entries, immutable posted history |
| KPI | Versioned formula and aggregation | Preserve numerator, denominator and provenance |
| Forecasting | Baseline time-series/statistical models | Show assumptions, uncertainty and backtesting |
| Anomaly detection | Rules/statistical outlier detection | Alert for human review; never auto-accuse |
| KYC duplicate resolution | Deterministic matching plus assisted similarity | Human review for ambiguous matches |
| Risk scoring | Approved weighted/rule-based model | Explainable, tested for bias, appeal path |
| Inventory replenishment | Reorder-point/lead-time models | Approved parameters and stock validation |
| Routing/shipment | Constraint-based optimization | Respect carrier, cost and delivery constraints |
| Search | Full-text and permission-filtered retrieval | Enforce access before returning snippets |
| AI knowledge retrieval | Hybrid lexical/vector retrieval with reranking | Source citations, tenant and ACL filters |
| Social sentiment | NLP classification and trend analysis | Treat as uncertain aggregate insight |
| Fraud/control monitoring | Rules and anomaly signals | Human investigation; no automatic adverse decision |
| Planning optimization | Scenario/constraint analysis | Owner-approved assumptions and budgets |

Do not introduce opaque automated decisions for employment, KYC rejection, shareholder rights, credit, payments or legal outcomes without a separately approved legal, ethical and technical assessment.

---

## 16. Administration, configuration and audit

Admin Console capabilities:
- Tenant/legal entity and branch configuration.
- User lifecycle, role templates, grants and recertification.
- Department, position, team and project administration.
- Application registry and launcher configuration.
- Permission policy and delegation management.
- Workflow and approval matrix configuration.
- Integration/provider registry and secret references.
- Iroka/ARNA AI connection status, scopes and kill switch.
- Notification templates and delivery health.
- Data classification, retention and export controls.
- Audit search, evidence export and incident links.
- Feature flags and configuration history.
- Backup/restore status and operational health.
- Release/version status and compatibility notices.

Every configuration change records before/after state or safe diff, actor, timestamp, reason, approval, source and correlation ID. Audit administrators cannot silently rewrite or erase historical evidence.

---

## 17. Quality attributes and service operations

Define measurable targets before production launch for:
- Availability and maintenance windows.
- API latency and throughput.
- Queue delay and job success.
- Backup frequency, restore time and data loss tolerance.
- Recovery time and recovery point objectives.
- Security incident response.
- Accessibility and localization coverage.
- Offline sync conflict rate.
- Integration delivery success and retry age.
- AI quality, latency, cost and safe failure.

Operational readiness includes runbooks, health checks, structured logs, alert routes, on-call ownership, backup verification, dependency inventory, incident playbooks, capacity review and support escalation.

The system must degrade safely: if Iroka is unavailable, core ARNA operations continue; if a social provider is unavailable, queued content remains visible; if payment confirmation is delayed, orders remain in a pending state; if analytics are stale, dashboards disclose freshness.

---

## 18. Delivery roadmap and stage gates

The stages are sequential governance gates. Work may overlap only when dependencies are satisfied and no gate is bypassed.

### A0 — Charter and authority freeze
- Confirm owner, legal entity, product scope, principles, system boundaries and change control.
- Output: approved constitution and decision register.
- Gate: explicit owner approval.

### A1 — Discovery and read-only reconciliation
- Inventory repositories, branches, modules, routes, APIs, schemas, migrations, roles, permissions, jobs, integrations, tests and deployments.
- Reconcile existing code and accepted requirements against this plan.
- No production mutation.
- Output: architecture gap matrix, domain ownership map, data/API inventory, risk register.
- Gate: every critical existing capability has a known status and evidence.

### A2 — Domain specifications and contracts
- Produce domain specs, process catalogues, state machines, canonical data dictionary, OpenAPI contracts, event schemas and permission matrix.
- Define finance/authority rules with responsible business owners.
- Output: approved specifications and ADRs.
- Gate: owner/domain-owner approval for high-risk rules.

### A3.1 — Platform foundations
- Identity, tenant context, organization model, policy engine, audit, configuration, design system, API standards, observability and CI.
- Gate: security, tenant isolation, authorization and regression tests.

### A3.2 — Governance and organization
- Board/committee/resolution, organization management, employee assignment, department leadership, projects/teams and scoped access.
- Gate: governance and organizational acceptance.

### A3.3 — Finance and shareholder foundation
- CoA, GL, journals, AP/AR, cash/bank, budgets, shareholder register, transaction history and reporting.
- Gate: accounting invariants, reconciliations, SoD, historical data verification.

### A3.4 — Planning and performance
- Strategy, annual plan, department plans, KPI/OKR, project portfolio and reviews.
- Gate: formula provenance, approved target ownership and report reconciliation.

### A3.5 — Public, customer and communications
- Public content, legal content, CRM/customer service, notification framework and Telegram bot.
- Gate: public data isolation, consent, route compatibility and bot identity/security tests.

### A3.6 — Commerce and logistics
- Product catalogue, order, payment adapter, inventory integration, shipment and returns.
- Gate: payment verification, idempotency, accounting reconciliation, fulfillment acceptance.

### A3.7 — Social Media Console
- Account registry, OAuth scopes, content workflow, scheduler, publishing adapters, moderation and analytics.
- Gate: platform-specific approval, permission and policy verification. Begin with one approved official channel.

### A3.8 — Iroka/ARNA AI integration
- Agent registry contract, gateway, identities, delegated scopes, knowledge boundary, read-only skills, audit and evaluation.
- Gate: isolation, authorization, prompt-injection, data-leakage and revocation tests.

### A3.9 — Approval-gated automation
- Controlled tool execution, approval requests, bounded workflows, rollback and monitoring.
- Gate: each action has a named owner, risk classification, permission, approval and tested recovery.

### A4 — Exact-SHA verification and release candidate
- Full unit/feature/contract/integration/security tests.
- Database migration and rollback verification in isolated environments.
- Performance, accessibility, localization and regression evidence.
- JUnit/test artifacts, dependency/security reports and exact commit SHA.
- Independent review of high-risk areas.
- Gate: all mandatory checks pass; skips are explicitly approved and logged.

### A5 — Deployment readiness and handoff
- Release notes, deployment package, compatibility matrix, backup/restore evidence, operational runbook, monitoring and rollback plan.
- User/owner handles production/Plesk and production migrations.
- Gate: explicit deployment authorization; no automatic production deployment from this plan.

### A6 — Post-release governance
- Monitor, reconcile, review incidents, recertify access, evaluate AI and integration performance, and prioritize approved improvements.
- Gate: owner acceptance of operational evidence.

---

## 19. Verification and acceptance framework

Every requirement receives a stable ID, priority, domain, owner, implementation reference, test reference, evidence, status and approval state.

### 19.1 Test layers

- Unit tests for domain logic, calculations and state transitions.
- Feature/API tests for authorization, tenant boundaries and business workflows.
- Database integration tests for constraints, transactions, triggers and concurrency.
- Contract tests for OpenAPI clients and provider adapters.
- End-to-end tests for critical user journeys.
- Security tests for authentication, authorization, injection, upload, SSRF, secrets and rate limiting.
- AI evaluation/red-team tests for leakage, prompt injection, unauthorized tool calls and grounding.
- Performance/load tests for agreed targets.
- Localization/accessibility tests for Amharic, Ethiopian dates and responsive UX.
- Backup/restore and recovery tests.

### 19.2 Mandatory release gates

- No unresolved critical/high security finding without explicit risk acceptance.
- No tenant isolation or privilege escalation defect.
- No unbalanced or duplicate financial posting.
- No unauthorized approval or irreversible AI action.
- No unresolved data migration reconciliation discrepancy.
- No unexplained skipped test in a mandatory gate.
- No stale or mismatched SHA evidence.
- No unverified external API scope or secret.
- No production migration without reviewed rollback/restore plan.
- No release represented as complete without owner acceptance.

### 19.3 Evidence record

For every candidate release retain:
- Repository and branch.
- Exact source commit SHA.
- Workflow URL and run ID.
- Job status and test counts.
- Skips and reasons.
- JUnit and other artifacts with checksums where available.
- Dependency/security scan results.
- Review findings and dispositions.
- Migration/rollback evidence.
- Known limitations and owner decision.
- Release package identity.

---

## 20. Required architecture artefacts

Maintain these as linked, versioned documents under `docs/architecture/` or an approved adjacent structure:

1. Enterprise Product Charter and Constitution.
2. Domain Catalogue and Domain Ownership Matrix.
3. Application/Platform Blueprint.
4. Enterprise Process Catalogue and State Machines.
5. Canonical Data Model and Data Dictionary.
6. API, OpenAPI and Integration Blueprint.
7. Identity, Role, Permission and Segregation-of-Duties Matrix.
8. Security Architecture and Threat Model.
9. Finance and Accounting Blueprint.
10. Shareholder and Equity Lifecycle Specification.
11. Strategy, Annual Planning and Performance Blueprint.
12. KYC, Privacy and Compliance Blueprint.
13. Communications, Telegram and Social Media Blueprint.
14. Commerce, Payment and Logistics Blueprint.
15. Iroka/ARNA AI Architecture and Agent Policy.
16. UX, Localization and Design System.
17. Data Governance, Analytics and KPI Catalogue.
18. Deployment, Operations, Backup and DR Plan.
19. Migration, Compatibility and Cutover Strategy.
20. Acceptance, Traceability and Evidence Register.
21. ADR register and change log.
22. API threat model and external provider register.
23. Business continuity and incident response playbooks.
24. Cost, capacity and service-level model.

This master plan is the parent authority. Child documents may elaborate it but may not override it.

---

## 21. Initial risk register

| Risk | Consequence | Required treatment |
|---|---|---|
| Scope expansion before domain reconciliation | Delays, inconsistent modules | A1 inventory and prioritized releases |
| Unclear legal/accounting rules | Incorrect shareholder/financial outcomes | Domain-owner and legal/finance approval |
| Role explosion or privilege leakage | Unauthorized access | RBAC+ABAC, SoD, recertification and tests |
| Historical data quality gaps | Incorrect balances and eligibility | Provenance, dry-run, reconciliation and exceptions |
| External platform API restrictions | Unavailable publishing/analytics features | Verify official API and access before commitment |
| AI personal/enterprise boundary failure | Confidentiality breach | Separate identities, memory, keys and gateways |
| AI prompt injection/tool misuse | Unauthorized action or disclosure | Tool allowlist, deterministic policy and red-team tests |
| Payment/webhook replay | Duplicate settlement or orders | Signature verification, idempotency and reconciliation |
| Network/provider outage | Workflow disruption | Queues, retries, circuit breakers and manual fallback |
| Over-decomposition | Operational complexity and cost | Modular monolith until evidence justifies services |
| Weak backup/restore | Irrecoverable data loss | Encrypted backups and scheduled restore drills |
| Uncontrolled baseline edits | Governance drift | Protected main, owner approval and versioned amendments |

---

## 22. First implementation work package

The first authorized engineering work is **A1 read-only reconciliation**, not broad feature coding.

Required outputs:
1. Repository inventory for `arna-api` and `arna-app`.
2. Default branch and active branch/PR inventory.
3. Existing domain/module, route and API inventory.
4. Database table/migration/model inventory.
5. Existing role/permission and policy inventory.
6. Existing jobs, events, notifications and integrations inventory.
7. Test inventory with exact current pass/fail/skip evidence.
8. Deployment/configuration boundary inventory without changing production.
9. Requirement-to-code traceability matrix.
10. Gap, duplication, security and migration risk register.
11. Recommended A3 sequencing based on dependency and risk.
12. A1 completion report with exact SHAs and evidence.

Do not change code or production state during A1. Findings may propose changes, but implementation begins only after the relevant specification and gate are approved.

---

## 23. Definition of done for ARNA as an enterprise platform

ARNA is not complete merely because all screens exist. A domain is complete when its business owner, authoritative data, process lifecycle, authorization, audit, integrations, localization, accessibility, tests, operations, documentation and support ownership are all verified.

The enterprise platform is release-ready only when:
- Every active domain has a named owner and bounded responsibility.
- Every critical record has an authoritative source and lifecycle.
- Every consequential action has a permission and approval policy.
- Every integration is scoped, revocable, monitored and idempotent.
- Every AI action is attributable and policy-controlled.
- Finance and shareholder records reconcile to approved evidence.
- Strategy and KPI reports have reproducible definitions and provenance.
- Security, backup, restore and incident response are tested.
- Critical user journeys work in Amharic and supported English experiences.
- The exact candidate SHA passes all mandatory acceptance gates.
- The owner explicitly authorizes release.

---

## 24. Baseline approval and acknowledgement

This document is intended to be the single canonical implementation constitution for ARNA. Its placement on `main` records the requested repository baseline; it does not, by itself, constitute legal approval of company policies, finance rules, external provider contracts, production deployment, or every unresolved decision in Section 0.5.

**Owner direction record:** this v1.0.0 plan was created and committed to `main` at the owner's explicit request. The requested change-control rule applies to subsequent amendments. Domain-specific legal, accounting, provider, and production decisions remain subject to their stated approval gates.  
**Change rule:** no amendment without explicit owner authorization and a versioned decision record.  
**Implementation start:** A1 read-only reconciliation after baseline approval.  
**Production release:** prohibited until A4/A5 evidence and separate explicit authorization.

---

## Appendix A — Requirement traceability ID scheme

Use stable identifiers:
- `GOV-` governance
- `ORG-` organization
- `IAM-` identity/access
- `HR-` people
- `FIN-` finance
- `SHR-` shareholder
- `PLN-` planning/performance
- `KYC-` identity proofing/compliance
- `PRC-` procurement
- `INV-` inventory
- `CRM-` customer
- `COM-` commerce
- `LOG-` logistics
- `SOC-` social/communications
- `AI-` Iroka/ARNA AI
- `API-` API/integration
- `SEC-` security
- `OPS-` operations
- `DAT-` data/analytics
- `UX-` user experience/localization
- `REL-` release/operations

Every requirement should include a priority (P0–P4), source/decision, owner, acceptance statement, test ID, evidence link and status. Priority labels do not override safety or legal gates.

## Appendix B — Glossary

- **ARNA:** Maale Arna Smart System.
- **Iroka:** the owner's personal AI platform and governing environment for specialized agents.
- **ARNA AI:** an Iroka-owned enterprise intelligent agent delegated to serve ARNA.
- **Agent Gateway:** authenticated and policy-enforced boundary between ARNA and Iroka.
- **Tenant:** an isolated organizational data/security boundary.
- **Legal entity:** a legally recognized company/entity with its own records and accounting context.
- **RBAC:** role-based access control.
- **ABAC:** attribute-based access control.
- **ReBAC:** relationship-based access control.
- **SoD:** segregation of duties.
- **KPI:** key performance indicator.
- **OKR:** objectives and key results.
- **ADR:** architecture decision record.
- **A1 reconciliation:** read-only inspection of current repositories, schemas, APIs, roles and evidence before implementation.

---

**End of ARNA-EPMP-001 v1.0.0**
