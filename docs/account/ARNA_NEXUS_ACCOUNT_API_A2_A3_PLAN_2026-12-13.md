# ARNA NEXUS Account API — A2 Reconciliation and A3 Contract Plan

Date: 2026-12-13
Status: Read-only A2 API reconciliation; A3 work packages planned, no runtime implementation.
Baseline: `main` at `57e8e16192fd1fa925ed94c3f0add1ac18b442fc`.
Companion App baseline: `229e397e8a82814d8198c9226108b90e66b159ab`.
Branch: `feat/account-nexus-a3-api-2026-12-13`.

## Existing API surfaces verified

- Authenticated `GET /api/profile` and `PATCH /api/profile`.
- Authenticated `GET/PATCH /api/preferences`; per-user `user_preferences` persistence and strict allowed keys.
- Authenticated `PATCH /api/auth/password/update`; validates current password, minimum six characters, and revokes user sessions/tokens.
- Authenticated `GET /api/auth/sessions` and `DELETE /api/auth/sessions/{sessionId}`.
- Identity-change challenge/verify/update endpoints exist separately from ordinary profile edits.
- Phone verification request/confirm endpoints exist.
- TOTP MFA enroll/confirm/disable endpoints exist.
- Public corporate layout API supports footer `show_social` and up to 12 `social_links`; HTTPS destinations are validated, and `CorporateSiteLayoutTest` covers serialization and rejection of non-HTTPS links.
- Existing secure public file-share routes are separate from account profile and social account connections.

## Important boundaries

- Profile PATCH allowlists bilingual personal-name and address fields; it does not permit changing email/login identifiers.
- Preferences are stored per user; preference booleans alone do not prove that email or push delivery is configured or functioning.
- Password changes require database-backed session revocation capability; do not weaken this safety check.
- Session revocation, MFA, identity changes and phone verification must remain server-authorized and rate-limited.
- Public CMS social links are organization-owned outbound URLs, not user-linked social accounts.
- No social-provider OAuth connection lifecycle was found in the audited API source search. The presence of a Slack bot token configuration is not an OAuth account-linking implementation.
- Do not store provider access/refresh tokens in the profile JSON or generic preferences JSON.

## API work required by A3

1. Profile/avatar: define private storage, image MIME/size/dimension checks, safe transformation, tenant ownership, replacement/deletion, signed access and audit.
2. Verified contacts: integrate existing identity-change and phone verification challenge flows; require step-up and verify old/new channels where applicable.
3. MFA: expose safe enrollment status and recovery state; protect secret provisioning and disable operations with step-up; one-time recovery codes must be hashed and shown once.
4. Sessions/security activity: normalize session/device inventory, current-session identity, revoke-other sessions, safe activity feed and audit event taxonomy.
5. Social profile URLs: dedicated table/resource, per-link visibility, URL validation, user ownership, optional verification; no tokens.
6. OAuth connected accounts: provider registry, encrypted credential storage, least-privilege scopes, state/nonce/PKCE where supported, strict callback allowlist, CSRF/replay defenses, token refresh/revocation and disconnect.
7. Sharing: authorize resource before link creation; short-lived opaque capability tokens stored hashed, optional password/expiry/download controls, revocation and access audit. Existing file-share flows remain canonical for protected files.

## Suggested API contract families (provisional; freeze after endpoint-level audit)

- `/api/account/avatar`
- `/api/account/contacts/*` or existing identity/phone routes reused
- `/api/account/mfa/*`
- `/api/account/sessions/*`
- `/api/account/social-links`
- `/api/account/connections/{provider}`
- `/api/shares` only where no existing domain share endpoint already satisfies the use case

Do not implement duplicate endpoints if existing APIs can safely support the required UX. Contract names above are proposals, not current endpoints.

## Security acceptance

- Tenant and user ownership enforced server-side.
- Step-up and rate limits for identity, MFA, OAuth and session operations.
- OAuth tokens encrypted at rest and excluded from API responses/logs.
- OAuth callback state, nonce, PKCE and redirect allowlists tested.
- Social URLs reject unsafe schemes, credentials, CRLF, open redirects and private-network callback destinations.
- Share links are unguessable, hashed at rest, expiring/revocable, scoped to a resource and auditable.
- Cross-tenant and unauthorized-share tests deny by default.
- No passwords or social provider credentials requested from users.

## Work sequencing

API A3.1 identity/avatar and verified contacts → A3.2 MFA/session/security activity → A3.3 preference delivery contracts → A3.4 social profile links and approved OAuth provider framework → A3.5 secure share contracts → API A4 exact-SHA tests and security review.

All API work is coordinated with the App A3.0–A3.7 sequence. No migration, merge, production migration or deployment without separate authorization.
