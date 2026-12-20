# ARNA Legal Content — A3.5 API Public Read Design

**Baseline:** API `62b5ee5e5af591fc4ef3e1ebdfb58bb44519d056`  
**Implementation branch:** `feat/legal-content-a3-5-public-read`  
**State:** API read surface implemented as a default-deny, non-publishable foundation. Exact-SHA tests are pending.

## 1. Baseline findings

The A3.3 API has tenant-scoped administrative draft/review endpoints only. The existing global tenant resolver gives `X-Tenant-ID` precedence over host resolution. That resolver is appropriate for authenticated tenant operations, but it is not a public-company identity authority and must never determine anonymous public content scope.

The publication table is append-only but originally has no approval-decision foreign key, effective timestamp or withdrawal event ledger. The existing approval and authority tables are not by themselves proof that a record is publicly releasable.

## 2. Public-site binding

A public site is mapped to a tenant only through a server-configured API host plus an evidence-backed site binding. The binding contains:
- an explicit canonical host and HTTPS origin row;
- an append-only binding event ledger;
- the latest event being `verified` by an actor distinct from the binding creator;
- a 64-character evidence SHA-256 on that verification event;
- an active, non-deleted tenant.

The public resolver selects the tenant only from a binding whose canonical API host exactly matches the server-configured `app.url` host. The caller cannot choose the tenant with `X-Tenant-ID`, `Origin`, query parameters, body fields, Referer, or tenant subdomain heuristics. If an HTTPS `Origin` is present, it must exactly match the binding's separately verified canonical public-site origin; Origin is a consistency check, never a tenant selector. Requests must reach the configured API host. In production, the API request must be HTTPS. There is no public endpoint to create, verify or reassign a binding. An authorized evidence-backed setup process is a prerequisite; no mapping is seeded by this change.

## 3. Immutable publication and withdrawal

The new migration:
- adds nullable `approval_decision_id` and `effective_at` to existing publication records;
- requires exact same-tenant approval decision binding at the database level;
- adds an append-only publication event ledger.

A public record is visible only when its latest publication event is `published`. A later `withdrawn` or `superseded` event makes it invisible without mutating the original publication. Existing historical publication rows without an approval decision, effective timestamp and publication event remain invisible.

The API does not create approval decisions, publications, publication events or host-verification events. It is GET-only.

## 4. Authorization and immutable evidence predicates

The public read query requires all of:
- active, non-deleted tenant resolved through a verified public-site binding;
- document slug and exact published version-set relationship;
- active published-version projection matching the immutable publication record;
- exact tenant/document/version/manifest approval decision with decision `approved`;
- approval authority binding for `legal.content.approve`;
- latest authority-binding event `verified`;
- matching Governance authority grant, not revoked, within effective dates;
- exact source Documents record/evidence tuple, still `issued`, not voided or revoked;
- publication event latest state `published`;
- publication and effective timestamps at or before current time;
- distinct author, grantor, authority verifier, approver and publisher actors; the approver account must be the verified authority grant's grantee Person account;
- explicit locale snapshot in `am` or `en` and structured `legal-sections-v1` body.

No public query falls back to draft, returned, submitted, rejected, unapproved, future-effective, withdrawn or malformed content. Query results are scoped to the one resolved tenant and locale.

## 5. Public payload allow-list

Only slug, locale, title, summary, immutable revision label, content SHA-256, manifest SHA-256, publication/effective timestamps, ordered section IDs/headings/paragraphs and related slugs are projected.

No tenant IDs, internal row IDs, actor identities, reviewer findings/comments, authority binding/grant IDs, evidence IDs, file IDs, storage locations, event metadata or draft fields are serialized.

The public renderer accepts only `legal-sections-v1` JSON bodies. Existing `plain-v1` API snapshots cannot be converted into semantic sections safely and are intentionally not public-readable. This is a content-parity gate, not a lossy conversion.

## 6. HTTP contract

- `GET /api/public/legal-content?locale=am|en`
- `GET /api/public/legal-content/{slug}?locale=am|en`

Both are anonymous, read-only, throttled GETs. Responses use an allow-listed JSON envelope, representation-complete ETag and a bounded 30-second shared-cache policy with mandatory revalidation. Missing detail is 404; unmapped origin produces an empty index or 404 detail. No tenant identifier is returned.

## 7. Explicit non-goals

No approval/signing/publication/unpublication mutation API, no public binding-management API, no tenant discovery, no public static-route cutover, no data migration, no seed or production mapping, no production database operation, and no public content publication is included.

## 8. Remaining acceptance gates

- Exact-SHA PHP lint, migration and API feature tests.
- Positive end-to-end fixture proving an evidence-backed verified binding and valid approved publication can be read.
- Negative tests for invalid/revoked source instrument, revoked/expired authority grant, missing or mismatched approval, missing locale, malformed body/hash, future effective date, withdrawn/superseded publication, inactive tenant, host/origin mismatch and caller-supplied tenant headers.
- MySQL 8.0.32 migration and query verification on isolated CI only.
- CORS allowlist and production public-site origin configuration review.
- Legal content fingerprints and bilingual source parity acceptance.
- Separate Owner authorization before any App route cutover.

Until then, public reads remain empty/default-deny in environments without explicit verified bindings and publication evidence.
