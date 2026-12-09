# Temporary ARNA Account Recovery Page

This interface is a temporary recovery aid. It is not part of the permanent ARNA administration product.

## Safety model

- The initial recovery link is generated only for \`admin@maalearna.com.et\`.
- The Laravel password broker stores only a token hash and enforces configured expiry and single use.
- The page requires a valid broker token before rendering the recovery form.
- Recovery of other accounts is blocked until the administrator's \`password_changed_at\` is followed by a later successful normal login recorded in \`last_login_at\`.
- Each additional account gets an individual token. Generate it only after independently verifying the account holder.
- Passwords, reset tokens and password hashes must never be copied into tickets, chat, shared documents or logs.

## Generate a one-time recovery URL

After deploying the approved API revision and confirming \`APP_URL=https://api.maalearna.com.et\` in the production environment:

\`\`\`sh
php artisan config:clear
php artisan arna:request-admin-password-reset --show-link
\`\`\`

The command prints a secret URL. Open it privately. The page is served at:

\`\`\`
https://api.maalearna.com.et/temporary-account-recovery
\`\`\`

Do not publish the bare page URL as a public entry point; a valid broker token and account email are required.

## Recover other users

First complete the administrator recovery and sign in normally with the new administrator credentials. Only after that successful sign-in should a recovery link be generated for an individual account:

\`\`\`sh
php artisan arna:request-admin-password-reset --email=user@example.com --show-link
\`\`\`

Repeat per account, after independent identity verification. The command refuses to issue a non-administrator token until the administrator recovery/login gate is satisfied. Do not bulk-issue or share tokens.

## Remove the temporary interface

After the recovery operation is complete:

1. Remove the \`temporary-account-recovery\` route group and its controller import from \`routes/web.php\`.
2. Delete \`app/Http/Controllers/Auth/TemporaryAccountRecoveryController.php\`.
3. Delete \`resources/views/auth/temporary-account-recovery.blade.php\` and \`resources/views/auth/temporary-account-recovery-complete.blade.php\`.
4. In \`routes/console.php\`, remove the temporary \`--show-link\` option, the administrator-first token issuance gate, and the URL-generation branch. Preserve the existing neutral email-notification behavior of \`arna:request-admin-password-reset\` if that command is still wanted.
5. Restore the recovery-command test file to the permanent command behavior, removing tests specific to the temporary page and direct API-hosted link.
6. Keep the \`token\` entry in \`bootstrap/app.php\`'s \`dontFlash\` list. It prevents sensitive tokens from being copied into flashed form input.
7. Run the full exact-SHA verification and confirm \`/temporary-account-recovery\` returns 404 before considering cleanup complete.

No database migration or production data deletion is required for removing the page. Expired and consumed password-reset tokens remain subject to the configured Laravel broker cleanup policy.
