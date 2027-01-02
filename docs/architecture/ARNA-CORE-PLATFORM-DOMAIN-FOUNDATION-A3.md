# ARNA Core Platform and D01-D30 Domain Foundation — A3.1

Authority: ARNA-ESPPM-A1-SPEC-002 v1.2.0. Baseline: main at 5b00c3ab30152fa4212edf6cd86bc2fadafbdc4e.

## Boundaries
- Business-domain catalogue is exactly D01-D30. No D31+ is introduced.
- Platform capabilities are cross-cutting infrastructure, not numbered business domains.
- Registering a domain does not activate routes, grant permissions or imply its business processes are implemented.
- Each domain owns its records, migrations, models, services, policies, API resources, events and tests.
- Shared platform services provide identity, authentication, tenant context/isolation, authorization, audit, security, localization, file storage, notifications, workflow, integration, event delivery, observability and administration.
- Domain-to-domain communication uses versioned contracts and explicit adapters; direct cross-domain writes are prohibited.

## Source-of-truth boundaries
- D11 Finance owns accounting ledger and posted journal authority.
- D12 Treasury owns cash, bank and liquidity operations.
- D13 Loan owns loan lifecycle and loan subledger records.
- D14 Wallet owns wallet accounts and payment transaction records.
- D25 Investment owns investment proposals and decisions.
- D30 owns investment asset holdings and portfolio records; D19 owns operational assets/facilities.
- D03 owns Governance bodies, board/committee decisions and election records.
- D08 owns organization structure; D09 owns people/employment lifecycle; neither creates a second canonical user identity registry.
- D20 owns document/record lifecycle; platform file storage owns binary storage and access enforcement.

## Persistent catalogue
The additive schema introduces two separate platform registry tables:
- business_domains: D-code, immutable slug, English label, catalogue version, implementation state and metadata.
- platform_capabilities: capability key, label, implementation state and platform ownership metadata.

These tables describe architecture and implementation state. They are not generic business-record tables or substitutes for domain-owned schemas. The idempotent DomainCatalogueSeeder registers thirty business domains and fifteen platform capabilities; it does not create users, roles, permissions, tenant grants or business transactions.

## Implementation-state semantics
- planned: no accepted domain implementation is represented by this catalogue.
- partial: some domain-owned API/schema/services exist, but the domain is not accepted as complete.
- implemented: reserved for a domain whose approved scope, API, persistence, authorization, audit, events, localization and acceptance tests have passed.
- suspended: domain capability is intentionally unavailable; this state does not delete records.

Initial inventory marks ten domains partial based on existing source modules and twenty planned. No domain is marked implemented by this foundation change.

## API
Platform administrators with app.admin.access and platform.domains.read can read:
GET /api/admin/platform/business-domains

The endpoint is read-only, platform-scoped, paginated and non-cacheable. It returns the frozen catalogue, implementation states, separate platform capability inventory and aggregate counts. It does not expose tenant business records or enable lifecycle mutations.

## Required contract for every domain A3 package
1. Stable D-code, slug, owner and semantic version.
2. Domain-owned schema/migrations with foreign-key and index strategy.
3. Aggregate roots, repositories/services and bounded API resources.
4. Tenant-scoped authorization and explicit application-entry rules.
5. Actor-attributed audit and immutable evidence where required.
6. Versioned events, transactional outbox/idempotency and retry semantics for cross-domain delivery.
7. Locale-aware labels, Ethiopian/Gregorian date handling where applicable, explicit timezone semantics.
8. Domain unit/feature tests, clean-install MySQL, tenant-isolation and concurrency tests where applicable.
9. App/API contract and compatibility evidence before integration.

## Explicit non-goals
This foundation does not claim to implement all thirty business workflows. It establishes the authoritative catalogue, database registration, separate platform capability inventory and read-only platform API. Domain business schemas and workflows must be delivered as domain-owned A3 packages, reusing existing Governance, Organization, People, Shareholder, Finance, Loan, Wallet, Documents, Calendar, Task and Public Content implementations without duplication.


## Transactional domain-event outbox

The \`domain_event_outbox\` table is the shared durable publication boundary. Domain services append an event in the same database transaction as the owning aggregate mutation. A worker claims due events with a lease token, acknowledges successful delivery, or releases failed delivery for bounded retry. Stale processing leases are reclaimable; a previous worker cannot acknowledge or release an event after another worker has acquired a new lease. Event payloads remain owned and minimized by the emitting domain.

## Tenant-scoped API idempotency

The \`api_idempotency_records\` table scopes a request key by tenant, actor and operation, stores a canonical SHA-256 request hash, and retains the completed HTTP status/body for replay. Reusing a key with a different payload or while the original request is processing returns a conflict. Domain handlers must reserve and complete the idempotency record in the same outer transaction as their business mutation; the service does not infer or bypass tenant authorization.

These are reusable core primitives. Existing domain endpoints still require explicit integration and domain-specific acceptance before being described as idempotent or event-published.
