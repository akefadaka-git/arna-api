# ARNA Corporate Publishing Platform — A1/A2 Reconciliation and A3 Delivery

**Status:** Corporate publishing foundation is present on `main`. This document records the A1/A2 decisions, A3 implementation boundaries and scanner-verification contract. Editorial baseline corrections are maintained separately on the current-main integration branch; A4 verification remains separate.

## A1 findings and reuse

- The existing `PublicContent` domain remains intact for contributor submissions, email verification and moderation. The corporate CMS does not replace it.
- Organization units and legal entities remain authoritative in their domains. The public site must not query tenant-private Organization rows directly or claim legal ownership without a reviewed public disclosure.
- The App public build is static Vite output; public content is fetched from the API. Public reads therefore remain API-driven and published-only.

## A2 architecture decisions

- `CorporateSitePage`: first-party corporate pages and homepage sections, Amharic/English slugs and translations, localized SEO, versioned draft/review/approved/scheduled/published/unpublished lifecycle.
- `CorporateSiteEntry`: moderated public records for news, announcements, publications, media, careers, opportunities, businesses, services, advertisements and marketplace listings.
- `CorporateSiteInquiry`: private contact/investor/partnership/media/career/advertising/marketplace inquiry records with consent timestamp, status, assignment, internal notes and version.
- Reuse the existing `public-content.review` permission for the platform-wide corporate publishing workspace; enforce it server-side as well as in the App route.
- No production migration, seed, scheduler activation, storage exposure or deployment is included.

## A3 implementation delivered

### Persistence and API
- Two migrations create `corporate_site_pages`, `corporate_site_entries` and `corporate_site_inquiries`.
- Eloquent models, bilingual published-only page/entry reads, homepage/page navigation, detail routes and dynamic sitemap generation.
- Page create/update/review/publish/schedule/unpublish endpoints with optimistic version checks, author/reviewer separation and audit events.
- Entry create/update/moderation endpoints with optimistic version checks and audit events.
- Contact inquiry intake with validation, rate limiting, honeypot, required consent and stored consent timestamp; protected queue/status updates with version checks and audit events.
- Media upload is protected by the admin permission, private local quarantine, MIME/size validation, upload audit and orphan-file cleanup. Scanner integration is fail-closed and requires a configured trusted HTTPS scanner before publication.
- Scheduled page publication command is registered every minute and audited.
- Public routes return only published content; inquiry payloads and private asset paths are not part of public resources.

### API surface
Public:
- `GET /api/public/site/home?locale=am|en`
- `GET /api/public/site/pages?locale=am|en`
- `GET /api/public/site/pages/{locale}/{slug}`
- `GET /api/public/site/content/{type}?locale=am|en`
- `GET /api/public/site/content/{type}/{slug}?locale=am|en`
- `GET /api/public/site/media/{publicId}/asset`
- `GET /api/public/site/sitemap.xml`
- `POST /api/public/site/inquiries`
- `POST /api/public/site/submissions/{type}`

Protected administration (Sanctum + `public-content.review`):
- `/api/admin/corporate-site/pages` — list/create/update/review/publish/schedule/unpublish.
- `/api/admin/corporate-site/entries` — list/create/update/review/publish/reject/unpublish.
- `POST /api/admin/corporate-site/media` — quarantined media upload.
- `POST /api/admin/corporate-site/entries/{id}/scan` — trusted scanner verdict.
- `/api/admin/corporate-site/inquiries` — private inquiry queue and versioned triage.

### Runtime configuration
- `CORPORATE_SITE_URL`: canonical public website origin used in sitemap URLs.
- `CORPORATE_MEDIA_SCANNER_URL`: trusted HTTPS malware-scanner endpoint accepting multipart `file` and `reference`, returning `status=clean|infected`.
- `CORPORATE_MEDIA_SCANNER_TOKEN`: scanner bearer credential. This authenticates the API request and is not a signing key.
- `CORPORATE_MEDIA_SCANNER_PUBLIC_KEY`: base64-encoded 32-byte Ed25519 public key pinned by the API to verify scanner verdicts. This is public verification material, not a secret.
- Missing or unavailable scanner, missing verification key, malformed signature, mismatched file/reference, or failed signature verification keeps media quarantined.

The scanner response must contain `status` (`clean` or `infected`) and a base64-encoded detached Ed25519 `signature`. The signature is verified over this exact UTF-8 message, using LF separators and no trailing newline:

```text
ARNA-CORPORATE-MEDIA-SCAN-V1
{status}
{reference}
{sha256}
```

`sha256` is the lowercase hexadecimal SHA-256 digest of the exact quarantined file bytes; `reference` is the scan request reference. The signature binds the verdict to both the reference and file content. The bearer token authenticates the request only and must never be reused as the response-signing key. The API verifies the signature against the configured Ed25519 public key and fails closed when verification is unavailable or invalid.

## Explicit A3 limitations (not to be reported as delivered)

- No direct public projection of OrganizationUnit/legal-entity records; public structure/business profiles must be curated in the CMS until a separately approved disclosure projection exists.
- No external email notification delivery, advertiser billing/payment, campaign analytics, marketplace checkout, application document upload or full applicant tracking workflow.
- Media scanner contract is implemented, but a production scanner endpoint and credentials must be supplied by the operator; until then no media can pass scanning.
- SEO metadata and sitemap are API-driven. Static hosting must be configured to expose/proxy the sitemap and use the public domain as canonical origin.
- No SSR/prerendering or third-party search-index integration is included.

## A4 acceptance

- Clean-install MySQL migration gate verifies all three corporate tables and migration count.
- Corporate publishing feature tests verify bilingual published-only reads, draft isolation and private inquiry intake/consent.
- App type-check, four application builds, public build smoke and route/locale checks.
- Scanner clean/infected/unavailable tests; authorization and private-data exposure review.
- Manual keyboard/screen-reader/WCAG 2.2 AA, contrast, reduced-motion and responsive mobile/tablet/desktop acceptance.
- Exact final SHA and run links must be recorded. Any unavailable gate is marked NOT RUN/UNRESOLVED, not PASS.
