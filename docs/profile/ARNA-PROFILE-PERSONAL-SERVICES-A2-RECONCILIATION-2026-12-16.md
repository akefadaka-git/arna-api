# ARNA Profile & Personal Services — A2 API Reconciliation

**Assessment date:** 2026-12-16  
**Status:** Read-only source reconciliation; implementation not started  
**Repository baseline:** `main` `f1358f22efd16d7dd48c510af2802a1d632be6e4`  
**Related App baseline:** `main` `34b0e7ba13eabe545aed52e5a329b7c0ba863d5e`

## 1. Decision

Extend the existing ARNA Core identity, People, Shareholder, Authentication, Notifications, Documents and Communication capabilities. Do not create a second user identity, shareholder register, notification store, tenant file store, or authorization system.

The profile is a user-facing composition. Authoritative domain data remains owned by its domain:
- Core Auth owns login identity, credentials, sessions and account-level security.
- People owns the canonical natural-person identity and its tenant-scoped visibility/relationships.
- Shareholder owns shareholder registration, holdings, certificates and shareholder-register evidence.
- Governance owns approval authority and decision records.
- Notifications owns in-app notification delivery.
- File Management/Documents own tenant business files and formal document workflows.
- A future Personal Vault is a distinct private-storage boundary, not a folder in the tenant file manager.
- Communication owns messaging and membership/retention policy when its direct/group messaging API is implemented.

## 2. Exact source inventory

| Area | Existing source | Finding |
|---|---|---|
| Core account | `arna_core/src/Auth/Models/User.php` | Canonical cross-application account; has bilingual name components, email, phone, address, locale, tenant memberships and authentication state. |
| Account profile write | `app/Http/Controllers/Account/AccountProfileController.php` | PATCH currently writes supported name/address fields directly to Core User. It has no shareholder-change classification or approval staging. |
| Account preferences | `app/Http/Controllers/Account/AccountPreferencesController.php` | Existing account-scoped preference persistence. |
| People identity | `arna_core/src/Domains/People/Models/Person.php` | Canonical natural person, separate from credentials, tenant membership, employment, shareholder ownership and governance authority. |
| People identity service | `arna_core/src/Domains/People/Services/PersonIdentityService.php` | Transactional account linking/unlinking, tenant access, relationship controls and security-event audit. |
| Shareholder | `arna_core/src/Domains/Shareholder/Models/Shareholder.php` | Individual/legal-entity shareholder; has user and person relationships. Legal entities must not link directly to a login user. |
| Own shareholder endpoint | `arna_core/src/Domains/Shareholder/Http/Controllers/MyShareholderController.php`, `Routes/api.php` | GET `/api/shareholders/me` resolves only the caller's direct own shareholder record in the resolved tenant. |
| Shareholder changes | `ShareholderUpdated`, `ShareholderRegisterEvidenceService`, register-evidence decision models/services | Existing shareholder domain events and evidence decisions exist; profile-specific change-request workflow is not established by this audit. |
| Authentication | `DeviceSessionService`, `TotpMfaService`, `AuthController` | Recognized device sessions, device-bound PIN, step-up, TOTP and recovery controls exist. |
| PIN | `/api/auth/device-pin/enroll`, `AdaptiveStepUpPinFactorTest` | PIN is bound to a recognized Android device session and used as a step-up factor. It is not a generic account-wide web PIN. |
| Notifications | `arna_core/src/Notifications`, `NotificationController` | Central notification service and inbox endpoints already exist. |
| Tenant files | `app/Http/Controllers/FileController.php`, File Management domain | Tenant-scoped file upload/list/download uses tenant permissions; it is not private-by-default personal storage. |
| Formal documents | `arna_core/src/Domains/Documents` | Existing workflow authorization, lifecycle, immutable binary store and evidence contracts. |
| Communication | `CommunicationAnnouncementController.php` and platform notifications | Announcements and inbox are implemented. No direct/group chat or general attachment-sharing API was found in the inspected App contract. |

## 3. Material gaps and risks

1. **Direct profile mutation:** the current account profile controller saves name and address changes immediately. A shareholder-linked identity must not silently overwrite a shareholder/person authoritative name. Introduce a change classification and pending request before expanding editable fields.
2. **Identity ownership:** Core User and People Person are separate by design. Reconcile the current account-to-person link and domain links; do not treat a user account as proof of legal identity.
3. **Shareholder self-service:** `/api/shareholders/me` is read-only identity resolution. It is not an update endpoint and deliberately collapses unlinked/representative/cross-tenant cases.
4. **CEO approval:** no profile-change request workflow with CEO notification, approval/rejection and atomic Shareholder/Person update was confirmed. Governance authority must be resolved from the active delegation/permission matrix; route to CEO by default only where the CEO is the authorized approver. Do not hard-code role-name authorization in place of the Governance authority contract.
5. **Demographics/address:** User currently has a single free-form address and bilingual name fields. The inspected canonical Person model stores bilingual name components, not a complete demographic, structured address or social-link profile. Sensitive demographic fields require purpose, retention and access rules before collection.
6. **Avatar:** the App has a reusable BaseAvatar component, but the inspected account profile contract has no avatar URL or upload lifecycle. No authoritative avatar storage contract was confirmed.
7. **PIN:** existing PIN is device-session-bound. Do not relabel it as a universal account PIN. A web/account PIN would require a separately threat-modelled credential lifecycle and recovery policy.
8. **Vault:** generic tenant File Management is unsuitable for a user-only vault. No private vault service, per-user encryption key hierarchy or zero-knowledge access boundary was confirmed.
9. **Communication:** announcements and notifications exist; direct/group messaging, invitations, membership management and private file sharing need separately authorized domain contracts.
10. **Social links:** no account-owned social-link API/schema was identified in this inventory.

## 4. Target data and API contracts

### 4.1 Profile read model

Provide a single authenticated profile composition endpoint, e.g. GET `/api/account/profile`, returning only fields the caller may view:
- Core account display identity and verified contact state.
- linked Person public ID and approved natural-person fields.
- structured address and approved demographic fields, if separately authorized and collected.
- avatar metadata/URL through a controlled media endpoint.
- own shareholder link status and ShareholderResource projection from `/api/shareholders/me`.
- pending profile-change request status and decision history visible to the requester.
- user preferences, social links and privacy settings.
- no role/permission escalation or hidden sensitive fields.

Do not expose raw shareholder IDs, another user's identifiers, private documents, credentials, MFA secrets, PIN hashes or recovery codes in the profile read model.

### 4.2 Profile change request

Create an append-only request lifecycle with at minimum:
- request UUID, tenant, requester, linked Person and optional shareholder reference resolved server-side;
- field-level before/after snapshots with sensitive values encrypted or redacted in logs;
- change classification, reason, submitted evidence references and content digest;
- states: draft, submitted, under_review, approved, rejected, withdrawn, superseded;
- actor, authority reference, timestamps, decision note and version;
- separate immutable decision rows and mandatory audit event;
- idempotency and optimistic version checks.

Ordinary account preferences and non-authoritative contact/display fields can update directly under their own validation and verification rules. Fields that affect the canonical Person or legal shareholder register must create a pending request. Pending/rejected values must never be returned as approved authoritative values.

### 4.3 Approval and propagation

1. User submits a proposed change and supporting evidence.
2. Server resolves linked Person/shareholder records; client cannot choose another person's record or tenant.
3. Classification policy determines whether the request affects shareholder register data.
4. For register-affecting changes, notify the Governance-resolved authorized approver (CEO where delegation says so).
5. Reviewer sees field-level diff, provenance, evidence and conflict warnings.
6. Approval is performed by an authorized actor distinct from requester, with step-up authentication where risk policy requires.
7. In one transaction, persist the immutable decision, apply the approved domain mutation through the Shareholder/People service, write mandatory audit/outbox event and update request state.
8. Rejection preserves all authoritative values and records a reason.
9. Consumers receive versioned domain events; Finance receives only events relevant to its own records and must not independently rewrite shareholder identity.
10. Requester receives a notification; the profile reflects the new approved value only after the domain transaction commits.

Never assume that CEO title alone grants authority. Resolve approver eligibility through Governance's active authority/delegation and permission contracts. Enforce separation of duties.

### 4.4 Vault isolation

Treat Personal Vault as a separate security product:
- owner principal is the authenticated account; all queries are owner-scoped server-side;
- private object namespace and metadata are not enumerable through tenant file APIs;
- encryption at rest plus per-user envelope/key isolation; evaluate client-side encryption if zero-knowledge is a product requirement;
- no broad administrator read capability; break-glass access, if legally required, must be separately authorized, time-bound, notified and audited without silently decrypting user content;
- explicit user action required to copy a file into a formal Documents or approval workflow;
- malware scanning, content limits, retention/deletion and recovery semantics defined before implementation.

### 4.5 Communication contracts

Keep the existing notification inbox and announcements. Design direct/group chat separately with conversation membership, participant-level authorization, invitation state, message lifecycle, retention/deletion, attachment grants and audit boundaries. A group role or organization membership must not grant access to Finance, shareholder records or personal Vault content.

## 5. Security and privacy requirements

- tenant context always comes from trusted middleware, never a client-supplied tenant selector;
- object-level authorization for Person, Shareholder, evidence, file and conversation records;
- verified contact channels for sensitive identity/contact changes;
- step-up authentication for credential, security, identity and register-sensitive operations;
- PIN remains recognized-device-bound unless a distinct account PIN is approved;
- TOTP secrets and recovery codes remain outside profile serialization;
- social links have explicit visibility controls and never grant ARNA access;
- data minimization for date of birth, gender, nationality, government identifiers and emergency contacts;
- encrypt sensitive fields, redact audit values and set retention/deletion rules;
- rate limits, replay protection, idempotency, CSRF/token protections and security-event monitoring;
- no production data migration or backfill in this work package.

## 6. API A3 work packages

| Package | Scope | Acceptance |
|---|---|---|
| API-A3.1 | Profile read model, avatar media contract, structured address/profile fields | Authenticated self-only reads, field validation, no secrets, tests |
| API-A3.2 | Profile change request and field classification | Immediate changes separated from pending authoritative changes |
| API-A3.3 | Governance approval integration and notifications | Authority resolution, distinct actors, append-only decisions, transactional mutation |
| API-A3.4 | Social links and visibility preferences | Ownership, URL validation, visibility enforcement |
| API-A3.5 | Personal Vault isolation | Owner-only access, encryption design, cross-user denial, storage lifecycle |
| API-A3.6 | Communication API foundation | 1:1/group membership, invitations, message authorization, attachments |
| API-A4 | Exact-SHA CI and independent security/integration review | Disposable MySQL, feature tests, JUnit, checked-out SHA, security and negative tests |

## 7. Required API tests

- account not linked to Person; linked account; duplicate/cross-tenant account link denial;
- individual shareholder direct link; representative-only link; legal-entity shareholder protection;
- direct profile changes versus register-sensitive pending changes;
- no authoritative data mutation before approval;
- unauthorized/non-CEO/non-delegated approver denial;
- requester cannot approve own request;
- duplicate submission, stale version, replay and concurrent approval conflicts;
- transaction rollback if audit/outbox persistence fails;
- rejected request preserves old approved record;
- user can read only their own pending requests and own shareholder projection;
- vault cross-user, cross-tenant, administrator and generic file endpoint denial;
- chat participant/nonparticipant and attachment grant denial;
- PIN/TOTP/session regressions and secret redaction.

## 8. A2 disposition

**PARTIAL / A3 register-sensitive approval and Vault entry blocked.** The inspected Governance document-approval authority matrix explicitly says business approver assignments remain blocked without verified source instruments; it also says the narrow implemented Governance authority-grant mechanism is not a generic approval delegation engine. Therefore, do not assume the CEO has legal approval authority until the applicable bylaw/resolution and delegation are verified. The NotificationService can publish only to explicit active tenant members; the exact CEO/authorized-approver recipient resolver is not yet established. ShareholderService provides a transactional write path and dispatches domain events after commit, which is the required mutation boundary for an approved change request. FileService enforces tenant membership and tenant permissions, not private per-user Vault isolation; PersonDocumentLink links formal files to People records and is not a personal vault. A3 may proceed with non-sensitive profile read/UI contracts and an approval-request shell, but register mutation must remain fail-closed until the authority instrument is verified, and Vault implementation must wait for a dedicated owner-only storage/security design. The missing capabilities listed above are new work, not existing features.

No application source, migration, production configuration, production database or deployment was changed by this assessment.
