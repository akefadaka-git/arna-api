# ARNA NEXUS A3.3 — MFA and Session Security Contract

Date: 2026-12-13  
Scope: account-center MFA lifecycle and recognized device-session security.  
Status: implementation candidate; acceptance is determined by exact-SHA CI.

## Scope boundaries

A3.3 covers TOTP MFA status, enrollment, confirmation, disable, recovery-code rotation, and the user's own recognized device sessions. It reuses the existing TOTP and device-session services. It does not implement social-provider OAuth/account connections (A3.5), content sharing or protected file-sharing changes (A3.6), or production migrations.

## MFA API contract

All endpoints below require the existing authenticated account route group.

| Method | Endpoint | Contract |
|---|---|---|
| GET | `/api/mfa/totp/status` | Returns enabled state, enabled timestamp, pending-enrollment boolean and remaining unused recovery-code count. Never returns active/pending secrets or recovery codes. Response is private and no-store. |
| POST | `/api/mfa/totp/enroll` | Requires current password. Returns a one-time Base32 setup secret and `otpauth://` URI. Replacing an enabled authenticator also requires current MFA proof. |
| POST | `/api/mfa/totp/confirm` | Requires a current six-digit TOTP code. Activates enrollment and returns the recovery-code set once. |
| POST | `/api/mfa/totp/recovery-codes/rotate` | Requires a valid current TOTP or unused recovery code. Consumes the proof and replaces the entire recovery-code set; new plaintext codes are returned once. |
| POST | `/api/mfa/totp/disable` | Requires a valid, non-replayed current TOTP code. Clears active/pending secrets, recovery codes and unconsumed login MFA challenges. |

Security invariants:
- TOTP secrets remain encrypted at rest; pending enrollment secrets are not included in status or profile serialization.
- Recovery codes are stored only as password hashes and are shown only at enrollment confirmation or successful rotation.
- Rotation and disable lock the user row and reject replayed TOTP steps.
- Invalid proof does not replace recovery codes or disable MFA.
- Enrollment, confirmation, rotation and disable retain endpoint throttles.
- Secrets, OTPs, and recovery-code plaintext are never written to application logs.

## Recognized device-session contract

- `GET /api/auth/sessions` lists active, unexpired, non-revoked device sessions belonging to the authenticated user only.
- Each row exposes session UUID, platform, device label, app version, created/last-seen/expiry timestamps, and whether it matches the caller's current token.
- `DELETE /api/auth/sessions/{sessionId}` revokes only a session owned by the authenticated user.
- The current device session cannot be revoked through this endpoint; the current session must be ended through logout.
- The account UI describes this list as recognized device sessions. It does not claim to enumerate every browser login context.

## Client behavior

The shared Account Center Security tab in Workspace, Shareholders Portal, Administration and Finance:
- reads MFA status without exposing server-side secrets;
- requires password reauthentication to begin enrollment;
- displays the setup secret for manual entry into an authenticator app;
- requires a six-digit code to confirm enrollment;
- displays recovery codes once with an explicit acknowledgement control;
- supports one-time recovery-code rotation and TOTP disable with current proof;
- shows active recognized device sessions and prevents revoking the current one in the UI.

## Acceptance gates

1. API focused tests: `TotpMfaTest.php`, `AndroidDeviceSessionTest.php`, plus existing account profile/avatar/summary tests.
2. API exact-SHA full PHPUnit suite, designated MySQL migration/concurrency acceptance, and isolated exact-SHA MySQL TOTP/device-session acceptance.
3. App account-center contract tests, five independent builds and frontend verification.
4. Paired App/API workflow pins both full commit SHAs and checks out those exact commits.
5. Inspect full logs, test summaries, skipped tests/steps and pair artifact before declaring A4 passed.

No pull request merge or production deployment is authorized by this package.
