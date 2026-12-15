# ARNA NEXUS API — A2 Current-Main Reconciliation Addendum

Date: 2026-12-13

## Exact source and branch reconciliation

- Current API main: 539f8fd32c33399cb0b846bb9dfec55bd0b580fe.
- Previous A2 branch merge base: 57e8e16192fd1fa925ed94c3f0add1ac18b442fc.
- Previous account candidate was 131 commits behind current main and diverged; it is superseded for implementation.
- Current implementation branch is recreated from the exact current main SHA: feat/account-nexus-a3-api-2026-12-13-r2.
- No main ref was changed.

## Current-main account route and controller findings

1. GET /api/profile is AuthController::profile and returns user identity fields, account status, email_verified_at, activeTenants, roles and permissions. This is a broad compatibility response and must not be used as the dropdown's compact identity summary.
2. PATCH /api/profile is AccountProfileController::update. Its allowlist includes bilingual first/father/grandfather names and address. Login identifiers, phone, tenant membership, role, permissions and verification flags are excluded.
3. GET/PATCH /api/preferences persists per-user preferences with allowlisted keys. Preference flags alone do not establish notification delivery.
4. PATCH /api/auth/password/update requires current password and min:6; successful change revokes user sessions/tokens.
5. GET /api/auth/sessions and DELETE /api/auth/sessions/{sessionId} use DeviceSessionService and enforce authenticated-user ownership. Current App client expects session_id, platform, device_label, app_version, created_at, last_seen_at, expires_at, revoked_at and is_current. No revoke-other-sessions route was confirmed.
6. Identity change routes: POST /api/auth/identity-change/challenge, POST /api/auth/identity-change/verify, PATCH /api/auth/identity. Supported fields are email, username and mobile_number; AdaptiveStepUpService binds the proposed value hash and the final update consumes a single-use grant. Identity change revokes sessions. Email verification has GET /api/verify-email/{id}/{hash} and POST /api/verify-email/resend.
7. Phone verification routes: POST /api/phone/verification/request and POST /api/phone/verification/confirm.
8. TOTP routes: POST /api/mfa/totp/enroll, POST /api/mfa/totp/confirm and POST /api/mfa/totp/disable. Enrollment requires current password and may require current MFA proof when replacing an enabled authenticator. Confirmation returns recovery codes once. Disable requires current TOTP code. A safe MFA status/recovery-consumption endpoint was not confirmed in current route inventory.
9. Secure file share routes: GET/POST /api/files/{id}/shares, DELETE /api/files/shares/{shareId}, public resolve/access/download routes under /api/public/file-shares/{token}. These are canonical for file shares. No generic share API or social-provider OAuth account-linking lifecycle was found.
10. Corporate public social links remain separate CMS layout data and must not be conflated with user social accounts.

## CI and test evidence inventory

- Existing exact-sha-verification.yml accepts workflow_dispatch target_sha, asserts exact checkout, runs full PHPUnit on isolated SQLite, disposable MySQL 8.0.32 clean migrations and integration tests, plus shared brand-asset verification.
- Existing arna-totp-mfa.yml runs TotpMfaTest on its configured target branches; it is not a general account-candidate exact-SHA gate.
- AccountProfilePreferencesSecurityTest covers profile allowlist, per-user preference isolation, six-character password acceptance and session/token revocation. Full PHPUnit includes this test.
- The r2 candidate adds a focused exact-SHA account job and extends the full exact-SHA workflow to the account candidate branch pattern.

## Frozen decisions and open gaps

- Keep existing profile, identity-change, phone, MFA and file-share routes canonical; add only missing safe summary, avatar, MFA status/recovery, revoke-other-sessions, user social-link, OAuth and generic share resources after contract tests.
- The legacy profile GET response includes permissions and tenant/role collections; introduce a narrow summary for the dropdown and avoid leaking permission details.
- Social provider allowlist remains empty pending provider review; no provider credentials are collected from users.
- Generic sharing must not bypass file-share authorization and must deny sensitive HR, finance, shareholder, governance and identity resources by default.
- No production DB, merge or deployment operation is part of this work.

## Status

A2 current-main source reconciliation: complete for the profile, identity, phone, TOTP, session, preferences, secure file-share and CI paths above. A3.0 contract freeze remains separate from functional implementation. The superseded candidate branch is retained for traceability; use r2 for future work.
