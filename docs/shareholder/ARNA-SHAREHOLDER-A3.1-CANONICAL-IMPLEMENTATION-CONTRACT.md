# ARNA Shareholder — A3.1 Canonical Implementation Contract

**Status:** implementation baseline for A3.1  
**API baseline:** `ab59ae732a3614d2c1eb31d37a7e012ee80f5259`  
**App baseline:** `4f90b4086dc41cc5dda364274a4b78ab83fd827f`

## 1. Domain ownership

The Shareholder domain owns holder identity, share classes, holdings, the append-only share ledger, certificates, and the source evidence used to reconcile the company's statutory shareholder register. Finance owns monetary postings and payable/receivable accounting. Governance owns meeting, appointment, proxy and election processes, including election-specific source snapshots.

The existing `shareholders`, `share_holdings`, and `share_holding_entries` tables remain the operational identity and holdings foundation. The holdings table is a projection; the append-only ledger remains the balance-change record. Existing Finance and Governance integrations are consumers and must not become alternate writers of Shareholder-owned data.

## 2. Statutory register evidence boundary

A statutory-register source is preserved as a provenance record, not silently treated as a canonical shareholder or balance. Evidence metadata records its type, issuer, source reference, optional document-system reference and SHA-256 digest, page reference, source-record date, receipt time, and submitting actor.

The application does not store uploaded source-file bytes in this feature. A document reference points to the separately governed Documents & Files system. When a document reference is supplied, its SHA-256 digest is mandatory. A digest proves byte-level identity only; it does not prove the issuer, authenticity, legal effect, ownership, or correctness of the source.

Evidence provenance fields and decision history are immutable. Verification is a separate, tenant-scoped, version-checked human decision. The submitter cannot verify their own evidence. Verification records who checked the referenced source and supplied digest; it does not make a legal determination and does not update shareholder identity, holdings, ledger balances, certificates, dividends, or election eligibility.

## 3. Lifecycle contract

- Submission creates `pending_verification` evidence at version 1.
- A distinct authorized verifier may transition pending evidence to `verified` or `rejected`.
- Every decision requires a non-empty note and appends an immutable decision row.
- State changes use a row lock and caller-supplied expected version; stale versions fail closed.
- A mandatory audit row is written in the same transaction. If audit persistence fails, the transition rolls back.
- Rejected evidence remains retained as historical provenance; no delete path is provided.
- Resubmission, correction, supersession, and appeal are deliberately outside A3.1 and require a later lifecycle contract.

## 4. Authorization and tenancy

The API uses tenant-scoped permissions:
- `shareholder.register_evidence.submit`
- `shareholder.register_evidence.verify`

An active user and active membership in the selected tenant are required. Submitter and verifier must be different actors. No role grant is implied by defining these permission slugs; grants remain subject to the existing Owner approval and RBAC process.

## 5. Non-goals and safety boundaries

A3.1 does not infer statutory compliance from available corporate files; declare a legal register complete; adjudicate competing source documents; backfill production shareholder data; change balances; issue or cancel certificates; execute imports; calculate dividends; determine voting rights or eligibility; or freeze a Governance voter register. The Governance election adapter remains read-only and retains its separate legal/election gates.

No production database migration, seed, data mutation, Plesk change, or deployment is part of A3.1.

## 6. API/App contract

The API is the authority for evidence submission, versioned verification state, tenant isolation, and immutable decision history. The App must present evidence provenance separately from shareholder identity and operational holdings, display the current verification state and decision history, and never present `verified` as a legal-validity badge. App actions are permission-gated and must show stale-version and authorization failures explicitly.

The first A3.1 delivery establishes the API persistence and decision foundation plus this shared contract. HTTP controllers/routes and App evidence-management screens are subsequent slices after this contract is reconciled against the existing route, document, and navigation architecture.

## 7. Acceptance criteria

- Fresh MySQL migration creates evidence and decision tables with tenant-scoped uniqueness and indexes.
- Submission validates required provenance fields and digest format.
- Document reference without SHA-256 is rejected.
- Evidence provenance cannot be edited or deleted through the model.
- A verifier cannot verify their own submission.
- Invalid decisions, missing notes, non-pending evidence, cross-tenant access, and stale expected versions fail closed.
- Decisions are append-only and uniquely sequenced.
- Mandatory audit and decision writes are atomic with the state transition.
- No shareholder, holding, ledger, certificate, Finance or Governance rows are changed by evidence submission or verification.
- API and App CI are run against exact candidate SHAs before integration; deployment remains a separate A5 action.
