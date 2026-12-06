# ARNA bulk account recovery and first-login completion

## Status

Implementation branch: `feat/admin-controlled-bulk-password-recovery-first-login-2026-12-06`

This work extends the existing administrator-assisted Laravel password broker flow. It does not assign a shared password to users and does not modify production accounts.

## Account scope

- Default selection: active, non-deleted accounts only; the administrator can preview all active accounts in one bounded batch (maximum 250).
- Exclude the acting administrator from a bulk operation.
- Preserve account IDs, login identifiers, roles, permissions, tenant memberships, shareholder records, employee records, governance links, and all populated profile values.
- Inactive and soft-deleted accounts are never included by default.
- A preview must report eligible, excluded, and already-pending counts before issuance.

## Credential issuance and distribution

- Generate a distinct Laravel password-broker token for every selected account.
- Use the existing broker's hashed-at-rest, expiring, single-use token semantics.
- Require a platform `super_admin`, a verified tenant context, and a target-set-bound single-use critical-action grant, issued after a verified email/SMS OTP plus the administrator's current password.
- Return each token once to the administrator over a `Cache-Control: no-store` response for controlled out-of-band delivery.
- Never log, persist in plaintext, export to a shared filesystem, or commit recovery tokens.
- Do not send tokens to email or SMS automatically. The administrator separately verifies the recipient and delivery channel.
- Batch requests are bounded and idempotency-aware; repeated requests must not silently invalidate credentials already distributed.

## First-login workflow

1. Administrator previews the eligible account set.
2. Administrator approves the exact target set with the existing critical-admin-action step-up policy.
3. API issues one unique recovery token per eligible account and returns the one-time distribution manifest.
4. Account holder opens the administrator-provided recovery flow and sets a private password (minimum 12 characters, confirmation required).
5. The account receives `onboarding_required=true`.
6. The user signs in and is restricted to identity/profile retrieval, profile completion, and logout until required fields are completed.
7. The user submits their own missing profile values. Existing values are read-only/preserved by default; the user may only fill blank fields in this workflow.
8. API validates and stores the changes, clears `onboarding_required`, and records an audit event.
9. Normal application access resumes. Existing roles, permissions and tenant access remain unchanged.

## Profile completeness contract

Use the existing User and People domain model. Do not invent personal data or overwrite existing values. Profile completeness must be based on explicit required fields and account type, not an assumption that every nullable database column is mandatory. The first version supports the existing six bilingual name components plus address, and requires at least one first-name value and one father-name value in a supported language. Phone is deliberately excluded from this form because it is a login identifier and must use the separately verified identity-change process. Grandfather-name and address fields are offered when blank but are not fabricated or made mandatory without an account-type policy. Any additional domain-specific requirements must be documented and tested before becoming mandatory.

## Safety and audit invariants

- Passwords, tokens, OTPs, hashes and recovery proofs never enter application logs or audit metadata.
- Session and device-token revocation occurs on successful password recovery.
- The batch operation cannot include the acting administrator.
- No account is activated, no role is granted, and no tenant membership is created by onboarding.
- All write operations are transactional per account and safe to retry.
- Dry-run/preview is read-only.
- No production execution, migrations, seeding, or deployment is part of this repository change.

## Acceptance gates

- API: migration upgrade/rollback; active/inactive/deleted account selection; duplicate IDs; actor exclusion; step-up target-set binding; token uniqueness, expiry and single use; batch limit; no secret logging; password reset session revocation; onboarding access restriction; profile blank-only writes; tenant isolation.
- App: admin preview and one-time distribution display; no token persistence; first-login password recovery; bilingual profile completion; inaccessible app routes while incomplete; SSO/session restoration; workspace, portal, admin and Finance build/test coverage.
- Release: exact-SHA CI evidence in both repositories, PR review, and separate manual Plesk deployment/migration by the owner.
