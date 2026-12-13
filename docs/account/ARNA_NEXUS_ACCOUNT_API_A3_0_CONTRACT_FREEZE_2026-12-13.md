# ARNA NEXUS Account API — A3.0 Contract Freeze

Date: 2026-12-13
Status: API contract baseline frozen; no runtime routes, migrations or controllers added by this document.
Repository: ake fadaka-git/arna-api.
Branch: feat/account-nexus-a3-api-2026-12-13.
Companion App branch: feat/account-nexus-a3-2026-12-13.

## 1. Compatibility and authority

Existing authenticated account routes remain canonical where they satisfy the contract:
- GET/PATCH /api/profile — editable personal profile allowlist.
- GET/PATCH /api/preferences — per-user preference allowlist.
- PATCH /api/auth/password/update — current-password validation, six-character minimum, session/token revocation.
- GET /api/auth/sessions and DELETE /api/auth/sessions/{sessionId} — session inventory and single-session revoke.
- Existing identity-change challenge/verify/update, phone-verification and TOTP enrollment/confirmation/disable routes — reuse after mapping exact request/response and middleware.
- Existing /api/files/{id}/shares, POST /api/files/{id}/shares and DELETE /api/files/shares/{shareId} — canonical secure file-share lifecycle.

Do not introduce duplicate routes or change response envelopes without compatibility tests. Authenticated endpoints require principal ownership and tenant context as appropriate. API authorization is authoritative.

## 2. Canonical account identity read model

Proposed additive endpoint: GET /api/account/summary. If equivalent safe summary exists during implementation, reuse rather than duplicate.

Success envelope follows ARNA convention:
{
  "success": true,
  "data": {
    "identity": {
      "user_id": "opaque-id",
      "display_name": "locale-aware display name",
      "avatar": null,
      "email": {"masked": "a***@example.test", "verified": true},
      "phone": {"masked": "+251******123", "verified": false},
      "active_tenant": {"id": "opaque-tenant-id", "label": "Maale Arna"},
      "role_labels": ["Member"],
      "account_status": "active",
      "locale": "am"
    }
  }
}

Illustrative only; not an assertion about production data. Do not expose raw permission maps, credentials, hashes, internal risk fields or unrelated tenant data.

Preserve existing GET/PATCH /api/profile and current allowlist until additive schema tests are approved. Bilingual personal names and address may be edited. Email, username, phone, tenant, membership, role, permissions and verification flags are never writable through profile PATCH. Reject unknown fields and empty payloads; enforce bounded Unicode strings and authenticated-user ownership. Never store avatar bytes or social provider credentials in profile JSON.

## 3. Avatar resource contract

Proposed endpoints, subject to reuse of equivalent existing resource:
- POST /api/account/avatar — authenticated multipart upload.
- DELETE /api/account/avatar — remove avatar and restore initials fallback.
- Safe avatar descriptor appears in account summary; no public storage key.

Requirements: signature/MIME verification, raster allowlist, size/dimension/pixel bounds, safe decode/re-encode, EXIF/GPS stripping, private object storage, tenant/user ownership, atomic replacement, orphan cleanup and audit. Reject SVG and polyglot/executable content. Reads authenticated or short-lived signed URLs. Never fetch arbitrary remote image URLs server-side.

## 4. Verified-contact contract

Existing identity-change and phone-verification route families must be mapped and reused. State machine: unverified -> challenge_pending -> verified, with expired, locked and cancelled side states.

Start challenge: authenticated + recent step-up, destination validation/normalization, rate limits, opaque challenge ID, expiry, destination masked.
Verify: challenge bound to user + purpose + destination, one-time code/token, attempt cap, replay rejection and expiry.
Commit: update identifier only after verification; notify old/new channels where available; invalidate relevant sessions per risk policy; append security audit event.

Responses never reveal whether a destination belongs to another user. Verification booleans/timestamps are server-derived.

## 5. MFA contract

Reuse existing TOTP endpoints after exact route/controller audit.
- Read status: enabled, pending and recovery-code remaining count only; never return seed or recovery values.
- Begin enrollment: short-lived pending secret; provisioning URI/QR shown once over authenticated TLS, no browser persistence, redact logs.
- Confirm enrollment: valid TOTP required; only then enable.
- Disable: step-up/current factor and audit.
- Recovery codes: high entropy, shown once, stored hashed, one-time use; regenerate with step-up and invalidate old set.
- Verify: rate-limited, replay-window protection, bounded drift and lockout policy.
- Recovery cannot silently downgrade to password-only.
- Secret encryption uses managed application keys; no plaintext DB/log/client storage.

## 6. Session-management contract

Existing session routes remain canonical; add safe metadata only after compatibility review:
- List sessions owned by current user: opaque session ID, current flag, created/last-active timestamps, coarse device/browser and optional privacy-approved approximate IP.
- Never return cookie, bearer token, session payload or raw credential.
- Revoke one session idempotently; revoke-other-sessions is separate and step-up protected.
- Current-session revoke is explicit and signs out after success.
- Audit actor, target session, tenant context, outcome and request ID without secrets.
- Prevent IDOR by querying through authenticated-user ownership, not global session ID alone.
- No session from another user/tenant may be disclosed.

## 7. Social profile and OAuth contracts

### 7.1 User-owned profile links

Dedicated resource/table, not preferences JSON:
- GET/POST /api/account/social-links
- PATCH/DELETE /api/account/social-links/{id}
- Fields: opaque id, provider label, canonical HTTPS URL, visibility (private/public), ownership status, timestamps.
- Validate host against approved provider/domain policy; reject credentials in URL, non-HTTPS, unsafe ports, localhost/private IP, control characters and open redirects.
- Enforce owner scoping; optional verification token is hashed, expiring and single-use.
- Public links exposed only through explicit user consent and safe public profile endpoint.

### 7.2 OAuth connected accounts

Provider registry is deny-by-default and initially empty pending review. Proposed lifecycle:
- GET /api/account/connected-accounts — safe metadata only.
- POST /api/account/connected-accounts/{provider}/authorization — one-time authorization transaction and official provider URL.
- GET /api/account/connected-accounts/{provider}/callback — validate state, nonce, PKCE, exact redirect URI, issuer/audience and user binding.
- DELETE /api/account/connected-accounts/{provider} — revoke where supported and delete local credentials.
- Refresh/token exchange is server-to-server only.

Security: least-privilege scopes and explicit consent; cryptographically random state; nonce where OIDC; PKCE S256 where supported; exact callback allowlist; one-time expiring transaction; replay defense; encrypted access/refresh tokens at rest; never return tokens to client, store in preferences/profile, or log. Provider subject ID uniqueness and collision resolution must be specified. Never request social passwords. Slack bot credentials are not user OAuth. No provider enabled until official API, purpose, terms, scope and sandbox tests are approved.

## 8. Secure sharing contracts

Existing file-share API remains source of truth for files. New generic share contracts must not bypass it.

Proposed generic routes only for approved resource types:
- POST /api/shares — create capability after server-side resource authorization.
- GET /api/shares — list caller-owned share grants.
- DELETE /api/shares/{shareId} — revoke owner-authorized grant.
- GET /api/public/shares/{token} — resolve capability under strict rate limits, only if public capability access is approved for resource kind.

Creation policy: typed resource kind + opaque resource ID, audience, expiry, optional password, view/download limits and intended permission. Server rejects unsupported/protected resource kinds by default.

Token: high-entropy opaque value returned once, only hash persisted, expiry, revocation, rate limits, no logs/analytics/referrer leakage. Password hash only; password attempt rate limits. Every resolve/download re-authorizes current resource and tenant policy. Access events audited. No IDOR or cross-tenant lookup.

Never allow generic sharing of identity, payroll, HR, finance, shareholder, governance or privileged administration records by default. Existing file-share permission rules remain intact.

## 9. Error and response semantics

Keep canonical ARNA JSON envelope and request ID/timestamp behavior. Use stable error codes for unauthenticated, forbidden, validation failure, rate-limited, expired challenge, replayed challenge, MFA required, invalid OAuth state, provider denied, share expired/revoked and resource not shareable. Do not return provider raw errors, secrets or account-enumeration signals.

Mutations require CSRF where cookie-authenticated. High-risk operations require step-up. Use idempotency keys where retries could duplicate upload replacement, provider callbacks or share grants.

## 10. API exact-SHA verification gates

Existing .github/workflows/exact-sha-verification.yml accepts manual target_sha, checks out exact SHA and asserts HEAD; it runs full PHPUnit on isolated SQLite plus MySQL 8.0.32 clean-install/migration and existing Finance concurrency/CoA integration. Preserve this baseline.

Before first runtime account feature:
- Add focused account contract job to exact-SHA workflow: AccountProfilePreferencesSecurityTest, identity/phone verification tests, TOTP tests, session ownership/revocation tests, avatar upload security tests, social profile/OAuth tests and share authorization tests as each lands.
- Full PHPUnit remains required; MySQL clean-install migration gate remains required for schema changes.
- Artifact target SHA, PHPUnit JUnit, focused logs, migration status and skipped-test/step manifest.
- Preflight rejects blank/non-40-hex target SHA and prints requested + checked-out SHA.
- Run exact SHA only; never silently resolve moving branch tip.
- GitHub-hosted free runners only; no production DB credentials.

Cross-repository integration: App and API candidates declare a mutually compatible exact SHA pair. Integration checks out both exact SHAs and asserts both HEAD values before browser/API tests. A green API run for one SHA does not certify a different App/API pair.

## 11. Contract acceptance matrix

| Area | Required tests |
|---|---|
| Identity/profile | allowlist, unknown-field rejection, ownership, tenant isolation, locale serialization |
| Avatar | signature spoofing, MIME, size/pixel limits, metadata stripping, owner checks, private reads, replacement cleanup |
| Verified contacts | challenge binding, step-up, rate limits, expiry, one-time use, replay, destination privacy, audit |
| MFA | pending/confirm, wrong code, replay, drift, disable step-up, one-use recovery, no secret leakage |
| Sessions | own-user list, cross-user denial, current flag, revoke one/others/current, idempotency, token secrecy |
| Social links | HTTPS/host policy, visibility, ownership, verification, XSS/open redirect, tenant isolation |
| OAuth | state/nonce/PKCE, callback allowlist, replay, scope minimization, encrypted token, refresh/revoke/disconnect, no logs |
| Sharing | source permission, resource denylist, tenant boundary, expiry, revoke, password/view limits, enumeration, audit |
| Integration | exact App/API SHA pair, browser flows, public/auth boundary, locale and responsive parity |

## 12. Freeze decision

Frozen: account summary fields and ownership; profile write allowlist; avatar lifecycle; verified-contact state machine; MFA/session requirements; social profile vs OAuth distinction; secure share authorization; exact-SHA gates.

Not implemented: additive routes, tables, controllers, avatar storage, OAuth adapters, generic share endpoints and UI. This is deliberate: contract and CI gates precede runtime implementation.

Known blockers: App PR #171 has 12-character recovery minimum conflicting with six-character contract; App exact-SHA wrapper is pinned to historical literal SHA; provider allowlist is empty pending review; avatar storage and generic share resource allowlist require implementation/security tests.
