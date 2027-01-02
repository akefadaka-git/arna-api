# ARNA Document Domain — Complete Implementation Specification

- **Specification:** ARNA-DOC-IMPL-SPEC-001
- **Version:** 1.0.0
- **Prepared:** 2027-01-02
- **Status:** Implementation baseline; business authority assignments remain source-evidence gated
- **API baseline inspected:** `main` — `cdbb52d56538409b0c022f87e3e524925bcb575f`
- **App baseline inspected:** `main` — `c6de3d1e83dce763bfd8458ba1fd191f6065effd`

## 1. Purpose and product outcome

Provide one tenant-scoped, bilingual, online document platform for creating, editing, registering, submitting, verifying, reviewing, approving, signing, issuing, distributing, searching, retaining and verifying formal organizational documents.

The Documents Domain owns formal document identity, templates, content revisions, workflow state, official numbering, immutable issued evidence, decision history and public verification status. It is not a second file store and is not an accounting ledger.

The system must support reusable generic document workflows and domain-specific source records. Finance, Governance, HR, Procurement and Administration retain ownership of their business facts and authority policies while using the shared Documents engine.

## 2. Non-negotiable architecture and trust boundaries

1. **Tenant and data scope:** every record and action is scoped by middleware-validated tenant context and, where applicable, legal entity, organization unit, owner, assigned workflow, recipient and confidentiality. Never trust client-supplied tenant or authority selectors.
2. **Server-side authorization:** UI visibility is not authorization. Each list/read/download/edit/submit/verify/review/approve/sign/issue/publish/archive/export action is independently authorized by API policy.
3. **Separation of duties:** author/preparer cannot approve their own document. A verifier is not an approver. Signing, approval, issuance and publication are distinct powers.
4. **Fail closed:** missing, expired, conflicting or untraceable authority evidence denies the action. A role title or UI button never establishes legal authority.
5. **Immutable decisions:** every transition records actor, action, prior/new state, exact content/file revision, reason, authority-rule reference, request/correlation ID and timestamp in append-only history.
6. **Concurrency:** transitions use a locked tenant-scoped aggregate, expected revision/optimistic concurrency, transactional state change and event append. Duplicate requests must be idempotent or return a conflict; no skipped states.
7. **Files:** File Management remains the canonical binary store, version service and file-access authority. Documents references a tenant-owned, non-deleted file and immutable file version; it never duplicates binary storage.
8. **Finance:** Finance owns financial source records, budgets, accounting dimensions, journals, payments and balances. Documents records the formal instrument and its lifecycle; it must not create a shadow ledger.
9. **Governance:** Governance authority grants are used only for actions and offices they explicitly cover. They must not be repurposed as generic Finance delegation.
10. **Release boundary:** repository work does not authorize production migrations, seeders, Plesk operations, deployment or production data changes.

## 3. Domain ownership and integrations

| Domain | Owns | Documents integration |
|---|---|---|
| Organization | Legal entities, departments/units, hierarchy, active assignments and EE/DD registries | Supplies issuer identity and organizational context |
| Documents | Document taxonomy, templates, structured content revisions, official number, lifecycle, approval evidence, signature evidence and verification | Canonical document record and workflow |
| File Management | Binary objects, file metadata, versions, hashes and file authorization | Stores drafts/attachments/final immutable PDF or DOCX; no duplicate bytes |
| Finance | Expense/purchase source transactions, budgets, cost dimensions, accounting, posting and payment | Links a document/workflow to its Finance source record |
| Governance | Bodies, offices, appointments, resolutions and valid governance authority grants | Supplies authority evidence for governance-controlled actions |
| People/Identity | Canonical users, people and active account identity | Resolves attributable actors and recipients |
| Notifications/Communications | Delivery preferences, channels and delivery receipts | Sends task/decision/deadline notifications; delivery is not approval evidence |
| Search/OCR | Extracted text and indexing | Indexes only records the requester may access |

No domain may create a parallel file store, duplicate the authoritative Finance balance, or infer approval authority from a department code.

## 4. Document taxonomy and categories

Preserve the current canonical 15 type codes. Do not renumber or reuse them.

| TT | Code | Amharic | English | Category |
|---|---|---|---|---|
| 01 | LET | ደብዳቤ | Letter | Correspondence |
| 02 | MEM | ማስታወሻ | Memorandum | Correspondence |
| 03 | LEG | ሕጋዊ ሰነድ | Legal instrument | Legal |
| 04 | INV | የክፍያ መጠየቂያ | Invoice | Finance |
| 05 | CER | ማረጋገጫ ወረቀት | Certificate | Certificate |
| 06 | RES | ውሳኔ | Resolution | Governance |
| 07 | CIR | ሰርኩላር | Circular | Correspondence |
| 08 | RPT | ሪፖርት | Report | Reporting |
| 09 | CON | ውል | Contract | Legal |
| 10 | NOT | ማስታወቂያ | Notice | Correspondence |
| 11 | POL | ፖሊሲ | Policy | Governance |
| 12 | PUR | የግዢ ትዕዛዝ | Purchase order | Finance/Procurement |
| 13 | EXP | የወጪ ትዕዛዝ | Expense order | Finance |
| 14 | INC | የገቢ ትዕዛዝ | Income order | Finance |
| 15 | RCT | ደረሰኝ | Receipt | Finance |

Categories are navigational groupings; TT remains the stable numbering type. Subtypes (e.g. employee certificate, shareholder certificate, travel expense order) are metadata/template variants and do not receive a new TT unless formally versioned through taxonomy governance.

Each type has bilingual labels, owning domain, permitted confidentiality levels, required metadata schema, allowed templates, workflow policy, numbering policy, retention policy, allowed output formats and authority-rule references. Inactive types cannot be used for new drafts; historical records remain readable under authorization.

## 5. Templates and online editor

### 5.1 Template registry

Templates are tenant- and optionally legal-entity/department-scoped, versioned, and independently permissioned. Each version contains:
- immutable template ID/version and lifecycle (draft, published, retired);
- document type/subtype and bilingual name/description;
- page/layout definition, header/footer, logo and brand settings;
- validated field schema (key, type, label_am, label_en, required, validation, visibility);
- controlled merge tokens sourced from trusted server-side records;
- editor feature profile and permitted content blocks;
- default confidentiality, workflow policy and retention classification;
- creator, approver/publisher, effective dates and audit history.

Published template versions are immutable. Updating a template creates a new version; existing documents retain their original template-version snapshot.

### 5.2 Editor

Provide an Amharic-first and English-capable responsive editor with:
- rich text, paragraphs, headings, lists, tables, images, shapes and page breaks;
- A4/A3/A5/A6/Letter and custom page dimensions;
- headers, footers, page numbering, margins and orientation;
- Amharic Unicode fonts and correct Ethiopic shaping; LTR/RTL paragraph support;
- template fields and trusted data merge;
- comments, review annotations and tracked revisions;
- autosave, explicit save state, revision history and restore;
- preview, print, PDF and DOCX export;
- attachments from File Management and controlled access to embedded content.

Persist a validated structured document representation, not arbitrary unsanitized HTML. Sanitize imports and editor output. Every content save creates a revision; a submitted revision is frozen. A correction creates a new revision and invalidates any approval tied to the old revision. The final rendered binary is stored as an immutable File Management version.

## 6. Lifecycle and accountable actions

### 6.1 Canonical lifecycle

`draft → submitted → in_review → verified → approved → signing → issued`

Additional controlled paths:
- `in_review → returned → draft` after correction and resubmission;
- `in_review/verified → rejected` with reason;
- `submitted/in_review → withdrawn` with reason and authorized actor;
- `issued → revoked` with reason and authority;
- `issued → superseded` only when a replacement document is issued and linked.

The current aggregate implements draft, submitted, in_review, returned, rejected, approved, signing, issued, withdrawn, revoked and superseded states. The explicit `verified` state/action is a required extension; do not treat `start_review` as verification. Add it with migration-safe transition rules and focused tests.

### 6.2 Amharic accountability labels

| Label | English meaning | Required record |
|---|---|---|
| ያዘጋጀው | Prepared by | Author/preparer identity and creation attribution |
| ያስገባው | Submitted by | Submitter, exact submitted revision and time |
| ያረጋገጠው | Verified by | Verifier, verification checklist/result, evidence and time |
| የገመገመው | Reviewed by | Reviewer, comments/findings and time |
| የመከረው | Recommended by | Recommender and recommendation |
| ያጸደቀው | Approved by | Approver, authority rule, decision, amount/scope and time |
| የፈረመው | Signed by | Signatory, signing key/certificate reference, signed revision and verification result |
| ያወጣው | Issued by | Issuing officer, canonical number, final file version/hash and time |
| የተቀበለው | Received by | Recipient/receiving office, delivery or receipt evidence and time |

Do not display a person in one of these fields merely because they own a role. Populate each attribution from the immutable action/event that actually occurred. A stage not required by a policy is displayed as not applicable, not falsely attributed.

### 6.3 Expense-order example

Illustrative policy path:
1. CFO prepares the expense order, entering purpose, payee, amount/currency, legal entity, department/cost centre, budget line, supporting evidence and Finance source reference.
2. An independently assigned Finance verifier checks arithmetic, budget availability, evidence, duplicate claims and policy compliance, then records `ያረጋገጠው`.
3. Where policy requires it, the responsible business owner recommends.
4. The President or another currently authorized authority approves/rejects/returns within the exact entity, document type, amount band and effective delegation. Record `ያጸደቀው`.
5. An authorized signatory signs if required; an issuing officer numbers and issues the final instrument.
6. Finance performs any subsequent posting/payment under its own controls. Document issuance alone must never post a journal or execute a payment.

This is an example workflow, not a grant of authority to every CFO or President. Actual approvers, limits, sequence, acting authority, dual signatures and reserved matters must come from verified bylaws, Board/General Assembly resolutions, approved policies or explicit delegations. Until those instruments are evidenced and approved, the system may save drafts and route to an unresolved-authority queue but must deny approval/signature/issuance.

### 6.4 Authority evaluation

For every governed action evaluate: tenant; legal entity; document type/subtype; source domain; department/cost centre; amount and currency where applicable; active role/office assignment; exact permission; exact authority grant; delegation scope and effective dates; reserved matters; quorum/dual-control where required; conflict of interest; separation of duties; and submitted revision hash. Missing/ambiguous data denies. Never infer monetary thresholds.

Finance authority requires a Finance-specific source-backed authority rule. GovernanceAuthorityGrant remains limited to the actions it is designed to authorize.

## 7. Expense and other domain-specific source records

Finance must own the expense-order source object and financial facts. The Documents workflow links to it through a stable tenant/entity-bound source reference. Required expense fields include request ID, payee, purpose, amount/currency, tax/withholding fields where applicable, cost centre, budget reference, supporting evidence, due date, creator and current Finance status. Field requirements and accounting treatment belong to Finance policy, not a generic document template.

A workflow action must not mutate the Finance ledger. Approval may update the Finance source object's approval status only through an explicit transactional integration contract; posting and payment remain separate Finance permissions and state transitions. The current `finance_document_links` integration links an already-issued document to a Finance source record; it is not a substitute for an expense-order aggregate or pre-issuance workflow link.

## 8. Numbering, issuance and evidence

Preserve the current numbering standard: `ማዓ/EE/DD/TT/YYYY/NNNN`.
- EE is the approved legal-entity code; DD is the approved issuing department/office code; TT is the immutable document type; YYYY is the full Ethiopian Calendar year; NNNN is the annual sequence.
- Organization owns EE/DD registries; Documents owns TT and allocation.
- Allocate only inside the issuance transaction, never at draft creation. DB uniqueness/locking is authoritative; fail closed on exhausted sequence. Codes are immutable and never reused.
- Issued documents bind the exact immutable file version and SHA-256 digest. Replacements are new documents with new numbers and a supersedes relation; never overwrite issued evidence.
- Signing and verification use the existing cryptographic evidence design; key onboarding/revocation and production trust anchors remain release gates.
- QR verification exposes only approved public metadata and status. It never reveals private file paths, storage credentials, personal data or confidential contents. QR possession is not proof; server validates current status and evidence digest.
- Public publication is a separate permission and state transition after approval/issuance as policy requires. Confidentiality is independent of workflow status.

## 9. API contract target

All endpoints use the standard ARNA JSON envelope, authenticated tenant context, pagination, request IDs and typed validation/conflict/authorization errors.

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/api/documents/categories` | Active taxonomy and category metadata |
| GET | `/api/documents/templates` | Templates visible to caller |
| POST | `/api/documents/templates` | Create template draft (admin permission) |
| PATCH | `/api/documents/templates/{id}` | Versioned template update |
| POST | `/api/documents/templates/{id}/publish` | Publish authorized immutable template version |
| GET | `/api/documents` | Authorized paginated document/workflow inbox |
| POST | `/api/documents/workflows` | Create draft from template or blank |
| GET | `/api/documents/workflows/{id}` | Read authorized draft/workflow |
| PATCH | `/api/documents/workflows/{id}` | Edit draft only, expected revision required |
| POST | `/api/documents/workflows/{id}/submit` | Freeze exact revision and submit |
| POST | `/api/documents/workflows/{id}/start-review` | Claim/start review |
| POST | `/api/documents/workflows/{id}/verify` | Record independent verification |
| POST | `/api/documents/workflows/{id}/recommend` | Record recommendation when configured |
| POST | `/api/documents/workflows/{id}/approve` | Approve under exact active authority rule |
| POST | `/api/documents/workflows/{id}/return` | Return with reason |
| POST | `/api/documents/workflows/{id}/reject` | Reject with reason |
| POST | `/api/documents/workflows/{id}/sign` | Sign exact approved revision |
| POST | `/api/documents/workflows/{id}/issue` | Allocate number and issue atomically |
| GET | `/api/documents/workflows/{id}/history` | Authorized immutable action history |
| GET | `/api/documents/{id}/verify` | Privacy-safe public verification where enabled |

Every mutation requires expected revision and idempotency/request key. Never accept client actor IDs, approver IDs, authority IDs, issuer codes, official numbers, signature validity, tenant IDs or file hashes as authoritative. The server derives or validates them. Workflow assignment is resolved from a versioned server-side policy and active authority records.

## 10. Permission and authority catalogue

Extend the existing `documents.*` catalogue with separate capabilities where missing:
- `documents.view`, `documents.create`, `documents.update`, `documents.submit`;
- `documents.review`, `documents.verify`, `documents.recommend`, `documents.return`, `documents.reject`;
- `documents.approve`, `documents.sign`, `documents.issue`, `documents.withdraw`, `documents.revoke`, `documents.supersede`;
- `documents.publish`, `documents.archive`, `documents.export`, `documents.history.view`;
- `documents.templates.view/manage/publish`, `documents.authority-rules.view/manage`.

These permissions are necessary, not sufficient. Add a source-backed authority-rule evaluator with exact type, tenant/entity, amount/currency, office, action, delegation, effective period and separation-of-duties checks. Avoid broad wildcard grants for financial approval. Role assignment does not itself constitute an authority instrument.

## 11. Frontend experience

Create a dedicated Documents workspace, accessible only with the relevant permissions:
- Home dashboard: My drafts, Assigned to me, Awaiting verification, Awaiting approval, Returned, Rejected, Issued, Archived and overdue.
- Category/template browser with Amharic/English labels, search and filters.
- Online editor, autosave indicator, preview and attachments.
- Submission review page with exact revision and evidence manifest.
- Reviewer/verifier/approver inboxes showing only assigned tasks and permitted actions.
- Decision panel with separate Verify, Recommend, Approve, Reject and Return actions; reason/comment required where policy demands.
- Accountability panel displaying the Amharic action labels and actor/timestamp/evidence.
- Issued-document viewer, download/export, QR verification and history.
- Responsive mobile experience and accessible keyboard operation.

The client must render server-derived action availability and never calculate authority from role-name strings. Keep the existing Finance document-links panel for source-document association; extend it only through the approved Finance integration contract.

## 12. Notifications, search, retention and reporting

Notify assigned actors on task creation, reassignment, return, decision, deadline and escalation. Respect tenant preferences and channel consent; notification delivery never changes workflow state.

Index title, type, category, official number, authorized metadata and OCR text. Search results must enforce the same record-level authorization as direct reads; never leak existence, snippets, counts or metadata from inaccessible records.

Retention policy is type- and jurisdiction-specific, versioned and source-backed. Support archive, legal hold, retention expiry review and authorized disposition. Do not hard-delete issued/approved records through normal operations. Record all exports, public verification requests and sensitive downloads in audit evidence.

## 13. Reconciliation against inspected repository baselines

### API current main — `cdbb52d56538409b0c022f87e3e524925bcb575f`

**Reusable and present:**
- `DocumentTypeRegistry`: 15 stable types including PUR/EXP/INC/RCT.
- Ethiopian Calendar year resolver, formatter and transactional `DocumentNumberAllocator`.
- `DocumentWorkflowAggregate`, `DocumentWorkflowEvent`, `DocumentWorkflowAggregateService` with revision-checked transitions and append-only events.
- Tenant RBAC plus explicit Governance authority adapter; self-approval guard for approval.
- Immutable file-version capture, signature evidence verification, signing-key revocation design.
- Central File Management binary/version service and tenant file authorization.
- `FinanceDocumentLinkService` for issued-document linkage to Finance sources.
- Unit/feature/MySQL workflow, numbering, authorization, immutability and Finance-link tests.
- A3.2 taxonomy/numbering standard, Documents manual, file-management boundary and approval authority matrix.

**Gaps / required reconciliation:**
- No Documents HTTP controller or dedicated Documents route module was found in the current-main recursive tree; workflow services are not yet a complete usable API surface.
- Workflow has `start_review` then `approve`, but no distinct `verify` action/state or verifier permission/attribution.
- Existing authority adapter requires Governance body/position for governed actions; Finance approval requires a distinct Finance authority source and must not be forced through Governance grants.
- Current role grants include secretary/board/president/CEO examples but do not constitute verified legal authority. CFO/Finance preparer/verifier rules and approval limits are not established by those grants.
- Existing `finance_document_links` handles issued documents; no canonical Finance expense-order source aggregate was identified in the inspected Finance tree.
- Approval authority matrix is intentionally fail-closed and contains unresolved business assignments. Preserve that disposition until source instruments are verified.
- Existing evidence-capture documentation records a filesystem/database rollback-orphan risk; an audited, race-safe orphan reconciler remains required before claiming complete evidence-storage safety.

### App current main — `c6de3d1e83dce763bfd8458ba1fd191f6065effd`

**Reusable and present:**
- Vue/TypeScript application shell, auth store, permission-aware routes and API conventions.
- Finance dimensions and Finance document-links panel/API client.
- Existing File Management integration foundations and public certificate verification experience.
- Certificate template assets and document-title utility.

**Gaps / required reconciliation:**
- No dedicated Documents workspace, category/template browser, editor, workflow inbox, verification/approval UI or action-attribution panel was found in the current-main source tree.
- App PR #30 (OCR workspace) is open/draft on an older base; review and rebase its useful OCR capabilities rather than merging its stale branch.
- The Finance panel is a linked-document view, not a document authoring system.

### Existing branches and PRs — do not merge blindly

- API PR #53 (`feat/documents-transactional-numbering-lifecycle`) remains an older open branch based on the historical Organization/File Management integration branch, not current main. Its A2 counter migration pair is explicitly excluded by the current A3.2 standard. Reuse only independently verified non-conflicting logic; do not merge the branch wholesale.
- API PR #49 is a historical Organization registry dependency and is not a replacement for current-main Organization code.
- API PRs #169/#187 cover an older public-evidence/rollback-orphan remediation lineage. Reconcile against current-main evidence and PR #193 before porting; do not duplicate already-landed public-evidence guards.
- App PR #30 is a draft OCR workspace on an older base and is not the Documents editor/workflow implementation.
- Keep all unrelated open PRs untouched and draft/open/unmerged.

## 14. Phased implementation and acceptance gates

### P0 — Architecture, authority and security foundation
- Preserve this specification and reconcile existing contracts/manuals to it.
- Inventory all existing Documents, File Management, Finance, Governance and App surfaces before changes.
- Define source-backed authority-rule schema and fail-closed evaluator; do not activate unsupported CFO/President mappings.
- Define tenant/entity/department/data-scope rules, permission catalogue and immutable action contract.
- Produce endpoint/OpenAPI contract and migration/rollback plan.
- **Acceptance:** architecture and API/App contract tests; every sensitive action has a server-side policy; no guessed authority; no duplicate storage or ledger.

### P1 — Usable document workspace
- Expose current Documents services through tenant-scoped controllers/routes and resources.
- Add category/template read APIs and versioned template management.
- Add structured content revisions, draft create/edit, autosave and preview.
- Build App category/template browser, editor, draft list and detail view.
- Integrate existing File Management for attachments and final binaries.
- **Acceptance:** Amharic/English draft creation/editing, tenant isolation, template version immutability, safe content validation, exact revision handling and API/App browser tests.

### P2 — Verification, review and approval
- Add explicit `verify` state/action, permission and event; distinguish it from review and approval.
- Add policy-driven sequential/parallel steps, assignment, reassignment, delegation and escalation.
- Add Finance-specific authority rules and a source-backed Expense Order vertical slice.
- Implement maker-checker, amount/entity/type limits, conflicts, dual control and separation of duties.
- Build verifier/reviewer/approver inboxes and Amharic accountability display.
- **Acceptance:** CFO-prepared draft can be independently verified; only an evidenced, currently authorized approver can approve; self-approval and out-of-scope authority are denied; decisions are revision-bound and auditable.

### P3 — Signing, issuance and distribution
- Complete signing key lifecycle/trust-anchor operations and signing UI.
- Allocate canonical number only on issuance; bind final immutable file/hash.
- Add PDF/DOCX generation, official headers, signature blocks, QR verification and secure delivery.
- Add replacement, revocation and supersession workflows.
- **Acceptance:** concurrent issuance has no duplicate numbers; issued content is immutable; public verification reveals only approved data; signature and evidence checks pass.

### P4 — Records, discovery and operational controls
- Add authorized full-text/OCR search, filters and saved views.
- Add archive, retention, legal hold, disposition, audit exports and records reports.
- Complete filesystem/database orphan reconciliation with reference checks, grace period, concurrency safety and tamper-evident deletion records.
- Add dashboards, reminders, overdue escalation and notification receipts.
- **Acceptance:** search does not leak inaccessible records; retention/legal hold is enforced; orphan reconciliation is auditable; all exports and sensitive actions are logged.

### P5 — Advanced collaboration and integrations
- Add comments, tracked changes, collaborative editing and bulk generation.
- Integrate HR, Procurement, Governance, Communications and other domains through typed contracts.
- Add advanced workflow analytics and policy simulation.
- **Acceptance:** cross-domain integration tests, tenant boundary tests, load/concurrency tests and accessible mobile acceptance.

## 15. Mandatory test matrix

- Tenant A cannot list/read/edit/transition/download/export/verify private Tenant B records.
- Missing/inactive tenant context and foreign-tenant files fail closed.
- Draft editing is optimistic-concurrency guarded; submitted revision is frozen.
- Author cannot approve own document; verifier cannot silently approve; role name alone cannot authorize.
- Expired/revoked delegation, wrong entity/type/amount/action, unresolved source instrument, conflict of interest and missing quorum deny.
- Verify/review/recommend/approve/sign/issue/publish are independently permissioned and evented.
- Every event captures actor, action, revision, reason, authority reference and server timestamp; event update/delete is denied.
- Duplicate/replayed and concurrent actions cannot duplicate approvals or skip states.
- Expense approval cannot itself post a journal or execute payment.
- Official number allocation is tenant/entity/department/type/full-EC-year scoped, concurrent-safe and rollback-safe.
- Issued file version/hash and signature evidence are immutable; replacement creates a new record.
- Public verification never discloses confidential metadata or private file content.
- Template version changes do not mutate existing documents; unsafe HTML/imports are rejected.
- Amharic/English rendering, Ethiopic fonts, page layout, PDF/DOCX output, keyboard and mobile tests pass.
- MySQL clean-install, migration idempotency/rollback safety and all affected tests run against the exact candidate SHA.

## 16. Definition of done and release controls

A phase is complete only when implementation, API contract, frontend behavior, authorization, tenant isolation, migrations, unit/feature/MySQL tests, browser/accessibility tests and exact-SHA CI evidence meet its acceptance criteria. Report pass/fail counts with denominators and list skips separately.

No production migrations/seeders, Plesk deployment, production data operations, merge or release are performed by this implementation work. PRs remain draft/open/unmerged until separately authorized. Use free GitHub Actions only; inventory queued/running jobs before triggering, avoid duplicate or unrelated jobs, and rerun only failed/affected jobs after repair.

---

**Controlling decision:** This specification defines system behavior and implementation scope. It does not invent or approve corporate financial/signing authority. The Expense Order workflow is implemented only with source-backed, effective authority rules; until then, approval/signing/issuance must deny by default.
