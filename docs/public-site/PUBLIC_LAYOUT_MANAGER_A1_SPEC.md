# ARNA Public Website Layout Manager — A1 Technical Specification

**Document:** ARNA-PUBLIC-LAYOUT-A1-001  
**Version:** 1.0.0  
**Status:** A1 specification complete; implementation authorized by the product owner  
**Scope:** Public corporate website presentation and its authenticated visual administration  
**Out of scope:** Workspace and shareholder portal shells, Admin Console shell, RBAC redesign, public-content editorial lifecycle replacement, production deployment, production database mutation, deployment automation.

## 1. Objectives

Provide an API-backed visual layout manager in the ARNA Admin Console. Authorized administrators configure the public website header, navigation, optional sidebar, footer, theme tokens, reusable components and page-level section composition. The public static Vue application renders only the currently published layout. Administrators can edit a draft, preview it, submit it for independent approval, publish an approved version and restore a previous published snapshot through a new reviewed version.

## 2. Existing architecture to preserve

- Public site is a separate static Vite build at `dist-public/`; Admin Console is a separate static build at `dist-admin/`.
- Existing public routes and published-only CorporateSitePage/CorporateSiteEntry APIs remain authoritative for corporate content.
- Existing CorporateSitePage section composer remains in place; the layout manager is a separate global shell/design configuration, not another page CMS.
- Reuse the existing `public-content.review` permission. Enforce it server-side with Sanctum and `auth.permission:public-content.review`; route metadata is a UI affordance only.
- Existing bilingual Amharic/English locale conventions, API response envelope, audit log and optimistic versioning are retained.
- Do not expose private inquiries, draft content, internal organization rows, scanner credentials, secrets or unpublished layout configuration to public routes.

## 3. Persistence model

Create `corporate_site_layouts`, singleton by `site_key='public'`:
- `draft_config` JSON — editable current draft.
- `published_config` JSON nullable — immutable public snapshot copied only on publish.
- `version` unsigned integer — incremented on every draft save.
- `approved_version` and `published_version` nullable unsigned integers.
- `status` constrained in application to draft/approved/published.
- `created_by`, `updated_by`, `reviewed_by`, `published_by` nullable user IDs.
- `published_at`, timestamps.
Unique index on site_key. No automatic default public content is seeded: when no published config exists, the public app uses its accessible built-in baseline layout.

Create `corporate_site_layout_revisions` as an immutable publication ledger with `layout_id`, unique `(layout_id, version)`, full published config snapshot, publisher and publication timestamp. Every successful publish inserts one revision. Restoring a revision copies its snapshot into a new draft version; it never overwrites the current published snapshot.

## 4. Configuration schema (schema_version 1)

All user-facing labels are localized objects `{am, en}`; missing translations fall back to the other locale and then a safe generic label.

- `header`: sticky, compact, brand visibility, locale switcher, search visibility and ordered navigation links.
- `sidebar`: enabled, logical start/end position, constrained width token and ordered navigation groups/links.
- `footer`: ordered columns and localized links, contact/social visibility and localized copyright label.
- `theme`: constrained content-width, density, corner-radius and approved design-token references. No arbitrary CSS.
- `components`: reusable component presets with stable IDs and an allow-listed type.
- `page_templates`: per-route ordered component references and visibility settings.

Allow-listed component types in v1: hero, rich_text, image, call_to_action and divider. Data-bound news feeds, publication lists, statistics and contact panels remain future component adapters and are not offered until their authoritative public data contracts are connected. No arbitrary HTML, JavaScript, CSS, iframe, external script or executable expressions. Links are same-origin paths or HTTPS URLs only. Media must use approved public media URLs; no private storage paths.

## 5. API contract

Public:
- `GET /api/public/site/layout?locale=am|en` returns published configuration only (or null when none exists), cacheable with a bounded public cache policy.

Protected (Sanctum + `public-content.review`):
- `GET /api/admin/corporate-site/layout` — draft and workflow metadata.
- `PUT /api/admin/corporate-site/layout` — save complete draft with `expected_version`; stale writes return 409 and every save resets approval.
- `POST /api/admin/corporate-site/layout/approve` — approve current version; author/latest editor cannot approve own version.
- `POST /api/admin/corporate-site/layout/publish` — publish only the exact approved current version; snapshot and immutable revision are written atomically.
- `GET /api/admin/corporate-site/layout/history` — list recent published versions without exposing their full config payloads.
- `POST /api/admin/corporate-site/layout/restore` — copy a selected published revision into a new versioned draft; previous public snapshot stays live until re-approved and published.
- `GET /api/admin/corporate-site/layout/preview` — authenticated preview of draft, never public cacheable.

All mutations run in transactions with row locks, optimistic version checks and append-only AuditLog events. Public reads use the last published snapshot regardless of whether a newer draft is currently being edited. Public response contains only `published_config`, published version and timestamp. Admin responses may contain draft/workflow metadata but never auth tokens or secrets.

## 6. Admin visual editor

Add a dedicated Public Website Layout Manager route under the existing Admin Console and permission. Three-pane editor:
1. Component library with allow-listed reusable blocks and shell regions.
2. Canvas preview with desktop/tablet/mobile breakpoints, reorder controls and selected-component focus.
3. Properties inspector for localized labels, visibility, spacing tokens, widths, navigation and footer properties.

Provide save draft, preview, approval and publish actions. Approval/publish controls are enabled only for eligible lifecycle states. Display optimistic-conflict errors and reload rather than silently overwriting another editor's work. Keyboard-accessible move up/down controls are required; drag-and-drop is optional enhancement and cannot be the only reorder mechanism.

## 7. Public rendering

- PublicSiteLayout fetches the published layout through the public API; null/error falls back to current accessible baseline shell.
- Render header navigation, optional sidebar, footer and constrained theme tokens from the published configuration.
- Existing route navigation, locale switching, skip link, focus visibility, theme preference and corporate application links remain available.
- Never render draft or preview configuration on the public hostname.
- Render only allow-listed component types and escaped text; external links use safe target/rel policy.
- Preserve mobile reflow, reduced-motion, forced-colors and keyboard operation.

## 8. Security and governance

- Public reads are published-only.
- Draft, preview and all mutations require Sanctum and the existing permission.
- Separate author/reviewer; reviewer cannot approve their own current draft.
- Publish requires approved_version == version.
- Every save/approve/publish records actor, version and transition in AuditLog.
- Config validation rejects unknown component types, unsafe URLs, executable markup, unbounded payloads and unknown top-level keys.
- No tenant-scoped/private Organization data is queried or projected by the layout service.
- No production migrations, seeds or deployment operations in this work.

## 9. A3 implementation sequence

API migration/model/controller/routes and feature tests first; App API client and Admin visual editor next; public layout renderer and responsive tests after. Existing corporate page and editorial workflows remain unchanged.

## 10. A4 acceptance evidence

- API PHPUnit feature tests for published-only reads, unauthenticated/unauthorized access, version conflicts, author/reviewer separation, approval-before-publish, audit events, invalid configuration rejection and atomic publication.
- MySQL clean-install migration and rollback checks.
- App type-check, all four builds, public build smoke, admin route permission contract, public layout rendering contract and Playwright desktop/tablet/mobile checks.
- Keyboard navigation, focus order, contrast, reduced-motion, forced-colors and bilingual fallback review.
- Exact API and App main SHAs, workflow run IDs, test results and artifacts recorded. Unrun evidence remains NOT RUN, not PASS.

## 11. Deployment boundary

A3 code changes and A4 verification do not deploy the public site, migrate production data, alter Plesk configuration, or trigger deployment automation. Production backup, migration, runtime acceptance and release remain a separate operator-owned phase.
