# ARNA first-login password reset — Plesk runbook

This is a one-time, administrator-operated recovery procedure. It does not run during deployment and it does not change production data until the explicit `--apply` command is executed.

## Preconditions

1. Deploy the reviewed API and App changes together.
2. Confirm the API migration `2026_12_07_000001_add_must_change_password_to_users_table` is available.
3. Confirm Laravel's session driver is `database`, the session table is on the same database connection as `users`, and the Sanctum token and password-reset tables exist. The command checks these conditions and stops before changing any accounts if they are not met.
4. Notify account holders that they will receive a one-time temporary password and must replace it immediately after signing in.

## Plesk execution

Use the Plesk Laravel/Artisan interface if enabled. Otherwise create a one-time Plesk Scheduled Task using the PHP CLI binary configured for the domain, set its working directory to the Laravel project root (the directory containing `artisan`), and remove the task after completion. No SSH session is required.

1. In the API application's protected `.env`, temporarily add:

   ```dotenv
   ARNA_INITIAL_TEMP_PASSWORD="set-the-approved-temporary-value-here"
   ```

   The value is read through `config/arna_security.php`. Never place it in a public file, URL, query string, or application log.

2. Refresh Laravel's configuration cache through Plesk:

   ```sh
   php artisan config:clear
   php artisan config:cache
   ```

3. Run the pending API migrations through Plesk before resetting accounts:

   ```sh
   php artisan migrate --path=database/migrations/2026_12_07_000001_add_must_change_password_to_users_table.php --force
   ```

   Confirm that `2026_12_07_000001_add_must_change_password_to_users_table` appears as migrated.

4. Run the dry-run first. This reports the number of non-deleted accounts that will be affected and makes no changes:

   ```sh
   php artisan arna:users:reset-passwords-for-first-login
   ```

5. Verify the target application/database and the dry-run count. Then execute exactly once:

   ```sh
   php artisan arna:users:reset-passwords-for-first-login --apply --force
   ```

   `--apply` is required to mutate accounts. `--force` skips the interactive confirmation for a Plesk scheduled task. The command hashes the temporary password with Laravel's configured hasher, marks every non-deleted account as requiring a password change, clears the password-change timestamp, rotates remember tokens, deletes Sanctum tokens, deletes database browser sessions, and invalidates outstanding password-reset tokens. It prints counts only, never the password or hash.

6. Immediately remove `ARNA_INITIAL_TEMP_PASSWORD` from the Plesk environment and refresh configuration cache again:

   ```sh
   php artisan config:clear
   php artisan config:cache
   ```

7. Remove the one-time scheduled task if one was created. Do not rerun the bulk reset after users begin choosing their individual passwords.

## User login behavior

- Users sign in with their existing email/username and the temporary password communicated to them.
- The API permits only current-user bootstrap, logout, and the password-change endpoint while the flag is set. Other authenticated API routes return `AUTH_PASSWORD_CHANGE_REQUIRED`.
- The App directs users to the bilingual first-login password page.
- Each user must choose a new personal password of at least 12 characters and confirm it.
- Successful replacement revokes remaining tokens and database sessions. The user is returned to login and must sign in again using the new password.

## Safety and scope

- Soft-deleted accounts are excluded. Active and inactive non-deleted accounts are included.
- The command does not alter roles, permissions, tenant memberships, email-verification state, shareholder records, or profile data.
- The temporary password is shared by all accounts only during the recovery window. Treat it as compromised immediately, communicate it privately, and complete the forced replacement promptly.
- Do not execute this procedure until the exact-SHA API tests, App builds, browser checks, and independent review are complete.
