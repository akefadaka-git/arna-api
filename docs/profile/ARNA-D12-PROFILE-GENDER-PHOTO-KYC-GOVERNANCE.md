# ARNA D12 v0.1 — Profile, Gender, Photo and KYC Governance

**Status:** APPROVED IMPLEMENTATION BASELINE  
**Decision date:** 2026-12-31  
**Scope:** Repository implementation baseline only. This document does not authorize production activation, deployment, production database changes, or production migrations/seeders.

## 1. Approved decisions

1. Gender is optional, purpose-limited, and never inferred from a person's name, photograph, voice, appearance, or other proxy.
2. Gender is independent of avatar selection. A user may choose any available avatar style regardless of gender, and may use a neutral avatar. Changing gender must not change the avatar.
3. Profile photos are **public by default**. The profile owner may change photo visibility to **private** at any time. Private is an enforceable access-control state, not a display preference.
4. A public profile photo exposes only the photo and the minimum profile-photo representation explicitly approved for public display. It does not make other profile fields, gender, contact details, KYC documents, shareholder records, or private files public. Detailed profile information is visible only to the owner and people with explicit permission for the relevant fields and purpose.
5. Statutory KYC and identity-document retention remains subject to legal/compliance review. No statutory retention period is approved by this policy.
6. These decisions supersede any earlier D12 draft statement that profile photos default to private.

## 2. Domain ownership and separation

- **Core Identity** owns authentication identity and account linkage.
- **Core Profile** owns user-editable profile attributes, avatar selection, profile-photo visibility preference, and the opaque reference to the current photo.
- **Documents & Files** owns photo binary storage, encryption, malware inspection, versioning, authorized retrieval, deletion, and retention execution.
- **Shareholder** owns statutory shareholder identity, shareholder number/type, holdings, ledger, certificates, and statutory register.
- **Finance** owns financial obligations and postings.
- **Governance** owns meetings, appointments, proxies, elections, and frozen election snapshots.
- **Admin** owns tenant users, roles, assignments, and tenant configuration.
- **Core Audit** owns immutable security and change evidence.

Do not copy profile-photo binaries or KYC document contents into Shareholder tables. Shareholder may hold governed document references and provenance only where its approved contract requires them.

## 3. Field classification and purpose

| Field | Classification | Owner / rule |
|---|---|---|
| Display name and approved localized names | Personal | Core Profile; owner-managed subject to identity rules |
| Address and contact details | Personal / restricted | Core Profile; purpose and field-level access required |
| Gender | Sensitive demographic | Optional; Core Profile; collect only for a documented purpose; never inferred |
| Avatar selection | Personal presentation preference | Core Profile; independent of gender |
| Profile photo | Personal media | Documents & Files stores bytes; Core Profile stores opaque reference and visibility |
| Date of birth | Restricted identity attribute | Only where documented purpose and lawful basis are approved |
| National ID, passport, TIN | Restricted KYC | Governed KYC/document workflow; not ordinary profile fields |
| Bank details | Restricted financial | Finance-controlled workflow |
| Shareholder number/type and statutory identity | Statutory / authoritative | Shareholder domain; immutable through ordinary profile editing |

## 4. Profile-photo visibility and lifecycle

### 4.1 Default and user control

- On creation or first upload, a profile photo's visibility is **public**.
- The owner can explicitly switch visibility between **public** and **private** in profile settings.
- The owner can switch a photo to private without administrator approval. The change must take effect on all supported delivery paths, including cached and derived representations, within the documented invalidation window.
- The owner can switch a private photo back to public. Public re-publication must be an explicit owner action.
- The current visibility state must be visible to the owner in the UI; do not imply that a private photo is public or vice versa.
- If visibility metadata is missing or invalid for an existing record, do not silently expose it. Resolve the state through a controlled migration/backfill; until resolved, deny public delivery.
- Tenant policy may restrict public display further, but must not silently override an owner's private selection to make the photo public.

### 4.2 Meaning of public

- Public means the photo may be retrieved without an authenticated tenant session through the explicitly designated public profile-photo delivery route.
- Public delivery must expose only the approved photo rendition and non-sensitive cache metadata. Do not include internal document IDs, storage keys, original filenames, EXIF/geolocation metadata, or unrelated profile attributes.
- Public photo identifiers must be opaque and non-enumerable. Apply abuse controls, rate limits, content-type enforcement, and safe image processing.
- Public does not mean unrestricted access to the underlying Documents & Files object or to the owner's private vault.
- Search indexing, bulk scraping, external syndication, and reuse outside ARNA are not implied by public visibility and require separate policy and user notice.

### 4.3 Meaning of private

- Private means only the owner and separately authorized, purpose-bound recipients may retrieve the photo.
- Public endpoints must deny private-photo delivery, including cached, thumbnail, resized, CDN, and historical-version paths.
- Authorization must be checked at retrieval time; a previously issued public URL must not remain usable after a private transition beyond the defined invalidation window.
- Tenant administrators, platform administrators, HR, Finance, Governance, and other staff do not gain photo access merely by holding an administrative role.
- A tenant may display a private photo only when a separate authorization grant and documented purpose permit that specific use. Such access must be auditable and must not change the owner's visibility setting.

### 4.4 Upload, replace, remove

- Support upload, replace, and remove through the governed Documents & Files service.
- Validate file size, media type, dimensions, decode safety, and content; inspect uploads for malware and strip EXIF metadata from display renditions.
- Keep originals private in governed storage even when a derived rendition is public.
- Replacing or removing a photo must revoke access to superseded renditions and URLs according to the invalidation contract.
- Profile stores only an opaque document reference, visibility state, and necessary provenance; no binary or permanent storage URL in profile or Shareholder APIs.

## 5. Gender and avatar behavior

- Gender is optional and may be left unset.
- Do not infer, predict, auto-fill, or default gender based on names, images, voice, honorifics, or appearance.
- Do not use gender as an avatar-selection rule, avatar default, color rule, icon rule, or visibility rule.
- Avatar choice is user-controlled and independent; a neutral default is always available.
- Do not expose gender in shareholder directories, user menus, public profiles, or general-purpose search results.
- Any staff access to gender requires a separately approved role, purpose, data scope, and audit rule. No blanket administrative access.

## 6. Detailed profile access control and data scope

**Default rule:** detailed user information is visible to the profile owner and to other people only when they hold an explicit, currently effective permission for the specific information and an authorized purpose. Being a tenant member, manager, administrator, colleague, or platform operator does not by itself grant access to detailed profile data.

- **Profile owner:** may view and manage their own permitted profile details, avatar, photo, visibility setting, and optional attributes.
- **Explicitly authorized people:** may view only the fields and records covered by their permission, for the approved purpose, within the assigned tenant, department, unit, project, committee, mandate, or other defined data scope. Permissions must be field- and action-specific (view, edit, approve, export, or administer); a view grant does not imply edit or export.
- **Other ordinary users:** see only the minimum public or workflow-specific information explicitly approved for that surface. Public profile-photo visibility does not grant access to detailed profile information.
- **Tenant administrators / platform administrators:** may manage account, role, assignment, and configuration metadata within their authority. Administrative status does not automatically grant access to private profile details, gender, KYC evidence, or private files.
- **HR / registrar / KYC reviewer:** may access only the fields and evidence necessary for an assigned, documented task, within its approved data scope and effective period.
- **Finance / Governance:** have no default access to detailed profile information, gender, photo, or KYC evidence; a narrowly scoped permission is required where a specific approved workflow needs it.
- **Documents & Files:** enforces object-level ownership, tenant isolation, classification, photo visibility, recipient grants, lifecycle, and retrieval authorization.
- **Core Audit:** stores access and change metadata and evidence references, not photo bytes or KYC document contents.

Every access decision must validate the actor, target user, field/document, action, purpose, tenant, assignment or relationship, effective dates, and any approval/delegation boundary. Deny by default when a grant is absent, expired, revoked, ambiguous, or outside scope. Support explicit deny rules and prevent a broad role grant from bypassing a narrower data boundary. Cross-tenant access is denied unless a separately approved, explicit cross-tenant mandate authorizes the exact operation.

Users must be able to understand which profile details are visible to whom and manage their own allowed visibility preferences. Permission grants and revocations must take effect promptly and be auditable. Log actor, target, fields accessed, purpose, permission/grant, tenant, timestamp, and correlation/request ID; do not log sensitive values unnecessarily.

All role-platform pairs must define platform entry, page/feature/action permissions, data scope (own, assigned resource, department/unit, project, committee/mandate, tenant/legal entity, publication audience, or system), explicit allow/deny boundaries, ownership and recipient isolation, approval/delegation limits, and assignment/effective dates.

## 7. Document reference contract

A governed reference may include:
- opaque document and version identifiers;
- tenant identifier;
- owner type and owner identifier;
- document purpose;
- classification and visibility;
- lifecycle status;
- creator and creation timestamp;
- retention-policy reference;
- access-grant reference where applicable.

Never expose storage keys, bucket paths, permanent private URLs, or internal filenames through ordinary profile APIs. Use authorization-checked endpoints or short-lived access tokens/URLs for private content. Public photo rendition delivery must be a separate controlled route and must not grant access to the source object.

## 8. Retention and deletion

- Profile photo: retain while current and permitted by the owner/account lifecycle; owner removal initiates revocation and governed deletion.
- Replaced/removed photo: revoke old delivery access promptly; temporary recovery retention may be configured only under an approved operational schedule and disclosed policy.
- Gender: retain only while a documented purpose and approved lawful basis remain valid; then delete or de-identify.
- Quarantined upload: retain only for the approved security-processing window, then purge.
- KYC and statutory identity evidence: **retention schedule pending legal/compliance review**. Do not encode a statutory period or activate automated statutory deletion until reviewed and approved.
- Security logs and profile audit: follow separately approved Core Security/Core Audit retention schedules.
- Legal hold suspends eligible deletion only with recorded authority, reason, scope, and review date.

This document intentionally does not establish a statutory KYC retention period or override applicable law, regulatory direction, or approved corporate records schedules.

## 9. Shareholder statutory boundary

- Shareholder number, shareholder type, holdings, ledger, certificates, and statutory register are not editable through ordinary Core Profile self-service.
- Statutory identity amendments require a controlled change request, evidence, independent CEO/authorized Governance approval, audit, and a controlled Shareholder-domain update.
- The requester cannot approve their own statutory amendment.
- Pending or rejected values never overwrite approved statutory records.
- Profile/photo/gender changes must not mutate holdings, dividends, Finance journals, Governance memberships, or frozen election snapshots.
- Keep sensitive KYC fields out of ShareholderResource and /api/shareholders/me unless a separately approved contract explicitly authorizes a minimal reference and access scope.

## 10. Proposed API boundaries

These are target contracts, not a claim that routes already exist:
- GET/PATCH /api/profile — approved ordinary profile fields and preferences.
- POST/DELETE /api/profile/photo — upload/remove through Documents & Files.
- PATCH /api/profile/photo/visibility — owner-controlled public or private state.
- GET /api/public/profile-photos/{opaque_id} — public rendition only; deny when current visibility is private.
- GET /api/profile/photo — authenticated owner/authorized retrieval.
- PATCH /api/profile/attributes — optional purpose-approved demographic attributes, including gender only if enabled by approved field matrix.
- Existing Shareholder endpoints remain governed by their separate contract.

## 11. Audit and security requirements

Record actor, tenant, subject, field/document reference, old/new visibility, reason where required, authorization/grant, timestamp, and correlation/request ID for upload, replacement, removal, visibility changes, private access, and administrative access. Never log credentials, tokens, raw document bytes, or unnecessary sensitive values.

Enforce encryption in transit and at rest, malware inspection, tenant isolation, object-level authorization, safe image transformation, content-type validation, rate limits, cache invalidation, and non-enumerable public identifiers.

## 12. Acceptance gates

1. Gender can remain unset; no inference from any proxy; avatar choice is independent.
2. A new photo defaults to public and is displayed only on explicitly approved public surfaces; this does not grant public access to detailed profile information.
3. Owner can switch public to private; all public routes, thumbnails, caches, and derived renditions deny access after the defined invalidation window.
4. Owner can explicitly switch private back to public.
5. Unauthorized-account and cross-tenant tests prove private-photo isolation.
6. Administrative roles do not receive automatic access to private photos, gender, or KYC evidence.
7. Photo upload/replace/remove and metadata stripping are tested.
8. Shareholder resource/API remains free of gender, photo bytes, and unapproved KYC fields.
9. Statutory KYC retention remains disabled/pending until legal review is recorded.
10. Exact-SHA API/App tests and security checks pass before readiness can be declared.
11. No production deployment, production migration, seeder, or activation is part of this work.

## 13. Approval record and change control

Approved implementation decisions as of 2026-12-31:
- D12 v0.1 is the implementation baseline.
- Gender: optional, purpose-limited, never inferred, independent of avatar.
- Profile photo: public by default; owner may make it private; private access requires a separate explicit authorization grant.
- Statutory KYC retention: subject to legal/compliance review and not approved by this decision.
- Production changes: not authorized.

This revision supersedes the earlier D12 draft's private-by-default photo setting. Any future change to visibility defaults, public delivery scope, demographic processing, or statutory retention requires a recorded policy revision and the relevant owner approvals.
