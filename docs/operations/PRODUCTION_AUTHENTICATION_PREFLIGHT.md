# ARNA production authentication preflight

This is the production-side acceptance procedure for the ARNA browser login path. It separates source correctness from the production database and first-owner credential setup.

## Read-only check

From the API repository root in the Plesk server terminal, run:

```bash
php scripts/production-auth-preflight.php
```

The script is read-only. It checks database connectivity, required migrated tables and columns, pending migration status, the active `main` tenant, active user and tenant-membership counts, the first-party SPA CORS/Sanctum/session configuration, the public login routes, and whether a seeded bootstrap administrator has initialized a personal password. It never prints secrets or user identifiers and never changes production data.

A failure is a deployment blocker. Do not bypass it by disabling CSRF, removing tenant checks, turning off secure cookies, or searching identifiers globally.

## Fresh-install sequence

Only after the production database has an approved backup and the owner has authorized initialization:

1. Apply the separately approved Laravel migrations.
2. Run the approved first-install seeding process so the canonical `main` tenant, bootstrap administrator records, roles, permissions and tenant memberships exist.
3. Run the one-time interactive password initializer for the selected bootstrap account:

   ```bash
   php artisan arna:bootstrap-password superadmin
   ```

   Use `admin` instead if that is the selected bootstrap account. The command prompts for the password twice without echoing it. It accepts only the two seeded bootstrap administrators, only while the account has never logged in and has no recorded password change, and it requires a strong password. It does not send email, reveal the password, or write it to logs or source control.

4. Re-run the read-only preflight. It must report PASS before attempting browser login.

The password command changes only the selected bootstrap user's password hash, password-change timestamp, remember token, personal access tokens and that user's server-side sessions. It does not create users, seed records, migrate tables, or change another account.

## Browser login contract

The App obtains the canonical active `main` tenant ID from the public `GET /api/login/tenant` endpoint and includes it in password, OTP and MFA login requests. The API still resolves employee IDs, shareholder numbers and wallet numbers inside that explicit tenant and verifies the user's active membership before issuing credentials.

Email, username and mobile login continue to use the same authentication service. The tenant context endpoint exposes only the tenant ID, slug and bilingual display names; it does not expose tenant settings, domain configuration, users or membership records.

## Acceptance evidence

Record the API commit SHA, preflight output, migration status, and the browser login test result. Do not record passwords, tokens, cookies, reset links or other authentication secrets in evidence.
