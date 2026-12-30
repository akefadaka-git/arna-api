# ARNA Shareholder A3.2 — Lifecycle and Cross-Domain Integration Contract

**Status:** historical A3.2 implementation contract baseline; superseded for current implementation validation by the accepted exact-SHA evidence recorded in the App repository.
**Historical API contract baseline:** `8d35c16a4f55bca118f1caad7df260915e67414b`
**Historical App contract baseline:** `34b0e7ba13eabe545aed52e5a329b7c0ba863d5e`

**Accepted current API implementation SHA:** `81e31ad9c15c22a5b0bed3cbd5d4c5293e0bfbb5`
**Accepted App PR head SHA:** `af69b937f09601d55879ec5ccbf55f0100a7bee4`
**Merged App mainline SHA:** `808c8babf2035ad5e64d723b809a123c54e56904`
**Evidence:** App exact-pair workflow run [#52807261873](https://github.com/akefadaka-git/arna-app/actions/runs/52807261873) passed on the App PR head and the API SHA above. After PR #289 merged, App mainline verification [#52812367478](https://github.com/akefadaka-git/arna-app/actions/runs/52812367478) passed on the merged App SHA. The post-merge run is App mainline validation, not a second combined App/API pair run.

## 1. Ownership and invariants

- Shareholder remains the sole writer for shareholder identity, tenant-scoped shareholder number, share-class reference, holdings projection, append-only holding ledger, certificates, and statutory-register evidence.
- Finance remains the sole writer for subscriptions, receivables, dividend entitlements, payables, payments, journals, tax and bank reconciliation.
- Governance remains the sole writer for meetings, attendance, appointments, proxies, election snapshots, voter eligibility decisions and election results.
- Administration owns tenant users, memberships, role/permission grants and platform operations. Administrative access is not corporate authority.
- Core owns authentication, tenant context, authorization, audit, documents, notifications and communication infrastructure.
- Cross-domain consumers receive immutable events and authorized read projections; they must not write Shareholder-owned state.

## 2. Registration and profile lifecycle

The API must provide one tenant-scoped registration path and one profile-amendment path. Both must use the existing `ShareholderService` and canonical number sequence; controllers, imports, Finance and Governance must not create shareholder rows directly.

Registration must:
- validate the six approved shareholder types and their bilingual name rules;
- enforce direct-user versus representative invariants and active tenant membership;
- reserve a unique, immutable shareholder number under transaction/row lock;
- reject duplicate active user links and cross-tenant user references;
- keep identity registration separate from share allocation, subscriptions, payments and certificate issuance;
- write audit evidence atomically with the identity mutation and emit its domain event only after commit.

Profile amendments must:
- preserve immutable shareholder type and shareholder number;
- validate all resulting name/link invariants, not only supplied fields;
- record a before/after change set, actor, tenant, timestamp and request/correlation ID through the existing AuditShareholderEvent listener and Core AuditService;
- preserve the existing append-only share ledger and certificate history;
- keep shareholder number and shareholder type immutable; any future controlled-field policy or maker-checker profile amendment requires its own approved field/access policy and acceptance gate;
- never mutate holdings, dividend amounts, Finance postings, governance memberships or frozen election snapshots as a side effect.

The current D12 KYC field matrix is not approved. Do not add national ID, passport, TIN, date of birth, gender, photo, bank-account or other sensitive/KYC fields to the shareholder table or profile API until a separately approved field matrix, access matrix, retention policy and document-reference contract exist. Documents remain in the governed Documents & Files domain; the Shareholder domain stores references and provenance only.

## 3. Cross-domain event contract

Shareholder registration and profile-update events are dispatched only after the owning transaction commits. The existing audit listener persists tenant, authenticated actor, before/after values and request/correlation ID. The notification outbox persists the event key, shareholder reference, audience, recipient, idempotency key, attempt/error state and delivery timestamp. Event and notification payloads must not include credentials, identity-document bytes, bank details or unnecessary personal data.

A3.2 delivers cross-domain inbox notifications for:
- `shareholder.registered`
- `shareholder.profile.updated`

Existing holding-change and certificate-issuance events continue through the Shareholder audit listener; expanding their notification audiences requires separate event-specific acceptance tests so high-volume ledger activity is not broadcast indiscriminately.

Consumers:
- **Governance:** receive identity/holding-change signals for authorized reconciliation. Governance remains responsible for record-date snapshots, proxy/meeting/election eligibility and legal decisions. No live event may rewrite a frozen snapshot.
- **Finance:** receive relevant shareholder/holding signals for authorized reconciliation and payable/statement display. Finance alone creates financial obligations, tax values, payments and journals.
- **Administration:** receives operational alerts for registration/profile exceptions, access-link changes and failed integration delivery. Admin access does not authorize corporate approvals.
- **Core/Audit:** retains actor, tenant, request correlation, immutable change evidence and event-delivery outcomes.
- **Documents:** resolves authorized document references and provenance; no duplicate file storage.
- **Communications/Notifications:** persists each localized, deduplicated, tenant-scoped inbox delivery in a durable outbox for explicit active recipients selected by the relevant permission audience. Delivery revalidates current tenant membership, inbox permission, domain permission and self-service shareholder linkage; revoked recipients are suppressed. Notification failure never rolls back an already committed shareholder transaction. Failed deliveries are observable and retried by `shareholder:retry-notification-deliveries`, scheduled every five minutes.

## 4. Communication and privacy rules

- Reuse the existing platform notification store and inbox; do not create a second inbox/notification table or bypass Communication Hub. The shareholder outbox stores delivery metadata and retry state only; it does not store a second user-facing notification feed.
- Recipient selection is server-side and tenant-scoped. Require active tenant membership and the relevant domain permission; include linked shareholder/representative recipients only when their relationship and active membership are verified.
- Separate Governance, Finance, Shareholder and Administration notification audiences. Do not broadcast every shareholder event to every tenant member.
- Notifications contain minimal localized text, event key, safe resource reference, route name and idempotency key. Do not expose full shareholder profiles in notification payloads.
- No email, SMS, WhatsApp, push transport, direct chat or public announcement is implied by this contract; those require separate channel, consent, delivery and retry controls.
- Every event and notification must be idempotent under retries. Failed delivery must be recorded and safely retryable without duplicate inbox messages.

## 5. App experience

Workspace registration and profile editing must:
- reuse the existing Shareholder routes, shell, API client, permission gates and bilingual labels;
- provide a guided type-specific form, clear required/optional indicators, inline validation, duplicate-link and tenant errors, loading/saving states, conflict handling and a success summary with the immutable shareholder number;
- replace raw user-ID text fields with a permission-gated, tenant-scoped account/representative picker when an authorized user-directory endpoint is available; never accept a client-selected tenant;
- show identity, access/representative relationships, holdings and certificates as separate sections; statutory evidence and audit/change records remain in their governed domain surfaces and are not duplicated in the profile form;
- distinguish editable identity fields from immutable identifiers;
- expose no KYC fields until the D12 field matrix is approved.

Portal self-service must show only the authenticated shareholder's own identity and authorized records. Governance, Finance and Admin surfaces must reuse their own APIs and policies; no duplicated shareholder write form or independent balance calculations.

## 6. A3.1 dividend blocker closure

The dividend implementation must additionally deliver:
1. Historical payment recording independent of entitlement creation, supporting multiple/partial payments, dates, payment references, evidence references, maker-checker confirmation, immutable payment history and reconciliation. Historical entitlement gross/net values remain unchanged.
2. Append-only historical entitlement adjustment events with reason, evidence, maker, independent approver, before/after values and explicit reconciliation. Original imported/manual source values remain preserved.
3. A documented and tested allocation rule for automatic per-share entitlements. Apply only the approved per-share rate and eligible share quantity at the approved record date; class weighting must not silently alter the meaning of the approved rate. Reconcile declared totals with explicit rounding/precision policy.
4. Explicit approval independence for rate, eligibility date, distribution and adjustment; no self-approval.
5. API, tenant-isolation, authorization, duplicate/retry, historical-boundary, MySQL migration, payment, accounting and regression tests.

## 7. Acceptance gates

- Exact-SHA API and App checks pass; changed code is covered by focused tests and full required regression suites.
- MySQL 8.0.32 clean-install/migration and lifecycle evidence is captured from the exact candidate SHA.
- No skipped test is treated as passing without an explicit accepted reason.
- Domain event consumers, notification audiences, tenant isolation, privacy filtering, deduplication and retry behavior are tested.
- Governance frozen snapshots and Finance ledger/payable/journal state are proven unchanged by shareholder identity-only events.
- PRs remain draft until independent review and all acceptance gates pass.
- No production migration, seeding, data repair, Plesk upload, merge to `main` or deployment is included in A3 implementation.
