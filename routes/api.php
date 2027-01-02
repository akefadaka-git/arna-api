<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| ARNA API Routes
|--------------------------------------------------------------------------
|
| This file defines every HTTP route served by the ARNA central API.
| Routes are grouped into four tiers, each with a distinct trust model:
|
|   1. Public routes        – no authentication required.
|   2. Authenticated routes – require a valid Sanctum token.
|   3. Diagnostic routes   – authenticated, but explicitly NOT tenant-enforced
|                             (reports the tenant context for debugging).
|   4. Tenant-scoped routes – require authentication AND tenant membership.
|
| Every response follows the ARNA standard JSON envelope:
|
|     Success:  { "success": true,  "data": ... }
|     Failure:  { "success": false, "error": { "code": ..., "message": ... } }
|
| Middleware aliases used below:
|   - auth:sanctum         – Laravel Sanctum bearer-token authentication.
|   - tenant.membership    – verifies the authenticated user belongs to the
|                            resolved tenant (see TenantMembershipMiddleware).
|   - auth.permission:*    – requires a specific permission slug.
|   - auth.role:*          – requires a specific role slug.
|   - auth.application:*   – requires application access.
|
| -----------------------------------------------------------------------------
| Fallback behaviour
| -----------------------------------------------------------------------------
| The fallback route throws `NotFoundHttpException` instead of returning its
| own JSON envelope. This ensures that the canonical error renderer in
| `bootstrap/app.php` produces the response, so every 404 carries the exact
| same shape as every other error — including `request_id` and `timestamp`.
|
| -----------------------------------------------------------------------------
| Debug mode
| -----------------------------------------------------------------------------
| This file does not control debug mode. Debug mode is controlled by the
| `APP_DEBUG` environment variable in api.maalearna.com.et/.env:
|
|     APP_DEBUG=true    — full stack traces in responses and logs
|     APP_DEBUG=false   — sanitized errors, no stack traces
|
| The ARNA error renderer (bootstrap/app.php) reads APP_DEBUG and shapes
| the error envelope accordingly. The `request_id` and `timestamp` fields
| are present in both modes; only the stack trace and internal detail
| differ. In development, keep APP_DEBUG=true so failed requests produce
| actionable diagnostics in storage/logs/laravel.log. In production, set
| it to false.
|
| This file preserves the diagnostic routes (/health and /tenant-context)
| in both modes — they are safe to leave in production and are the first
| tools to reach for when a request behaves unexpectedly.
|
| -----------------------------------------------------------------------------
| Change Request CR-003a
| -----------------------------------------------------------------------------
| The `/health` and `/user` endpoints were previously returning their payload
| at the top level, violating the envelope contract declared above. Both
| responses are now wrapped in `{ "success": true, "data": { ... } }`, so
| consumers can rely on a single, consistent shape across every endpoint.
|
| -----------------------------------------------------------------------------
 * Historical changes are recorded in Git.
*/

use Illuminate\Support\Facades\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\FirstLoginPasswordController;
use App\Http\Controllers\Auth\AccountPasswordController;
use App\Http\Controllers\Account\AccountProfileController;
use App\Http\Controllers\Account\AccountPreferencesController;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\TenantAccessActiveAccount;
use App\Http\Controllers\Admin\TenantAccessManagementController;
use App\Http\Controllers\Auth\PhoneVerificationController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\TenantContextController;
use App\Http\Controllers\PublicCertificateVerificationController;
use App\Http\Controllers\PersonController;
use App\Http\Controllers\PublicContentController;
use App\Http\Controllers\CorporateSiteController;
use App\Http\Controllers\CorporateSiteLayoutController;
use App\Http\Controllers\CorporateSiteEntryController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\LocalePreferenceController;
use App\Http\Controllers\CommunicationAnnouncementController;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\Governance\Http\Controllers\GovernanceElectionOnlineVotingSimulationController;
use MaaleArna\Arna\Core\Domains\Governance\Services\Simulation\GovernanceElectionOnlineVotingSimulation;


// Synthetic online-voting API surface. It is registered only in Laravel's
// testing environment and accepts synthetic voter references exclusively.
// It is never part of the production route table.
if (app()->environment('testing') && filter_var(env('SYNTHETIC_VOTING_HTTP_ENABLED', false), FILTER_VALIDATE_BOOLEAN)) {
    app()->singleton(GovernanceElectionOnlineVotingSimulation::class);

    Route::prefix('testing/governance/elections')
        ->middleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class])
        ->name('api.testing.governance.elections.')
        ->group(static function (): void {
            Route::post('/', [GovernanceElectionOnlineVotingSimulationController::class, 'create'])->name('create');
            Route::post('/{election}/credentials', [GovernanceElectionOnlineVotingSimulationController::class, 'issueCredential'])->whereNumber('election')->name('credentials.issue');
            Route::post('/{election}/ballots', [GovernanceElectionOnlineVotingSimulationController::class, 'cast'])->whereNumber('election')->name('ballots.cast');
            Route::post('/{election}/close', [GovernanceElectionOnlineVotingSimulationController::class, 'close'])->whereNumber('election')->name('close');
            Route::get('/{election}/tally', [GovernanceElectionOnlineVotingSimulationController::class, 'tally'])->whereNumber('election')->name('tally');
        });
}

// =============================================================================
// 1. Public Routes – No authentication required
// =============================================================================

/**
 * Health Check
 *
 * Used by monitoring tools, load balancers, and readiness probes.
 * Deliberately unauthenticated and tenant-independent.
 *
 * Response follows the ARNA envelope:
 *   { "success": true, "data": { status, timestamp, version, environment } }
 */
Route::get('/health', static function (): JsonResponse {
    return response()->json([
        'success' => true,
        'data'    => [
            'status'      => 'ok',
            'timestamp'   => now()->toIso8601String(),
            'version'     => '1.2.0',
            'environment' => app()->environment(),
        ],
    ]);
})->name('api.health');


// -----------------------------------------------------------------------------
// Public corporate site pages: published locale-specific pages only.
// -----------------------------------------------------------------------------
Route::get('/public/site/layout', [CorporateSiteLayoutController::class, 'publicShow'])->middleware('throttle:60,1')->name('api.public.site.layout');
Route::get('/public/site/home', [CorporateSiteController::class, 'home'])->middleware('throttle:60,1')->name('api.public.site.home');
Route::get('/public/site/pages', [CorporateSiteController::class, 'pages'])->middleware('throttle:60,1')->name('api.public.site.pages.index');
Route::get('/public/site/pages/{locale}/{slug}', [CorporateSiteController::class, 'page'])->whereIn('locale', ['am', 'en'])->middleware('throttle:60,1')->name('api.public.site.pages.show');
Route::get('/public/site/sitemap.xml', [CorporateSiteEntryController::class, 'sitemap'])->middleware('throttle:30,1')->name('api.public.site.sitemap');
Route::post('/public/site/inquiries', [CorporateSiteEntryController::class, 'submitInquiry'])->middleware('throttle:5,10')->name('api.public.site.inquiries.store');
Route::get('/public/site/content/{type}', [CorporateSiteEntryController::class, 'index'])->whereIn('type', ['news', 'announcement', 'blog', 'publication', 'media', 'career', 'opportunity', 'business', 'service', 'advertisement', 'marketplace'])->middleware('throttle:60,1')->name('api.public.site.content.index');
Route::get('/public/site/content/{type}/{slug}', [CorporateSiteEntryController::class, 'show'])->whereIn('type', ['news', 'announcement', 'publication', 'media', 'career', 'opportunity', 'business', 'service', 'advertisement', 'marketplace'])->middleware('throttle:60,1')->name('api.public.site.content.show');
Route::post('/public/site/submissions/{type}', [CorporateSiteEntryController::class, 'submit'])->whereIn('type', ['career', 'opportunity', 'advertisement', 'marketplace', 'business', 'service'])->middleware('throttle:5,10')->name('api.public.site.submissions.store');
Route::get('/public/site/media/{publicId}/asset', [CorporateSiteEntryController::class, 'asset'])->whereUuid('publicId')->middleware('throttle:60,1')->name('api.public.site.media.asset');


// -----------------------------------------------------------------------------
// Public corporate content: only approved and published records are readable.
// Submissions are always created in pending_review state by the server.
// -----------------------------------------------------------------------------
Route::get('/public/content', [PublicContentController::class, 'publicIndex'])
    ->middleware('throttle:60,1')
    ->name('api.public.content.index');
Route::get('/public/content/{publicId}', [PublicContentController::class, 'publicShow'])
    ->whereUuid('publicId')
    ->middleware('throttle:60,1')
    ->name('api.public.content.show');
Route::post('/public/content/verification-challenges', [PublicContentController::class, 'requestContributorVerification'])
    ->middleware('throttle:3,15')
    ->name('api.public.content.verification.request');
Route::post('/public/content/verification-challenges/verify', [PublicContentController::class, 'verifyContributorEmail'])
    ->middleware('throttle:5,10')
    ->name('api.public.content.verification.verify');
Route::post('/public/content/submissions', [PublicContentController::class, 'submit'])
    ->middleware('throttle:5,10')
    ->name('api.public.content.submit');

// -----------------------------------------------------------------------------
// Public document verification
// -----------------------------------------------------------------------------

/**
 * Verify a public share-certificate reference without exposing shareholder
 * identity or tenant-scoped data. Rate limited to reduce reference guessing.
 */
Route::post(
    '/public/document-verifications/verify',
    [PublicCertificateVerificationController::class, 'verify']
)->middleware('throttle:10,1')
 ->name('api.public.document-verifications.verify');

// -----------------------------------------------------------------------------
// Authentication
// -----------------------------------------------------------------------------

/**
 * Login
 *
 * Authenticates a user with email/password. If `tenant_id` is provided,
 * membership is validated before the token is issued.
 */
Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1')
    ->name('api.auth.login');

// Recognized-device PIN login is a separate path and never bootstraps a
// new device. First-time authentication remains password-only.
Route::post('/login/pin', [AuthController::class, 'loginWithPin'])
    ->middleware('throttle:5,1')
    ->name('api.auth.login.pin');

Route::post('/login/otp/challenge', [AuthController::class, 'requestLoginOtp'])
    ->middleware('throttle:3,10')
    ->name('api.auth.login.otp.challenge');

Route::post('/login/authenticator', [AuthController::class, 'loginWithAuthenticator'])
    ->middleware('throttle:5,1')
    ->name('api.auth.login.authenticator');

/**
 * Register
 *
 * Creates a new user account, optionally attaches it to a tenant, and
 * returns a token for automatic login. Email uniqueness is enforced.
 */
Route::post('/register', [AuthController::class, 'register'])
    ->middleware('throttle:5,1')
    ->name('api.auth.register');

// -----------------------------------------------------------------------------
// Password Reset
// -----------------------------------------------------------------------------

/**
 * Request Password Reset Link
 *
 * Sends a password reset link to the given email address. Always returns
 * a neutral response to avoid leaking whether the email exists.
 */
Route::post('/password/email', [AuthController::class, 'sendPasswordResetLink'])
    ->middleware('throttle:3,1')
    ->name('api.auth.password.email');

/**
 * Reset Password
 *
 * Validates the reset token and updates the user's password.
 */
Route::post('/password/reset', [AuthController::class, 'resetPassword'])
    ->middleware('throttle:5,1')
    ->name('api.auth.password.reset');

// Administrator-assisted password recovery redemption is public by design:
// possession of the expiring, single-use broker token is the proof.
Route::post('/password/admin-recovery', [AuthController::class, 'completeAdministratorRecovery'])
    ->middleware('throttle:5,10')
    ->name('api.auth.admin.password-recovery.complete');

// -----------------------------------------------------------------------------
// Email Verification
// -----------------------------------------------------------------------------

/**
 * Verify Email Address
 *
 * Confirms a user's email using the SHA1 hash of the email address,
 * which is included in the verification link sent to the user.
 */
Route::get('/verify-email/{id}/{hash}', [AuthController::class, 'verifyEmail'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('api.auth.verify-email');

/**
 * Resend Verification Email
 *
 * Sends a fresh verification link to an unverified user.
 */
Route::post('/verify-email/resend', [AuthController::class, 'resendVerificationEmail'])
    ->middleware('throttle:3,1')
    ->name('api.auth.verify-email.resend');

// Secure file shares are bearer-token capabilities; raw tokens are never stored.
Route::get('/public/file-shares/{token}', [\App\Http\Controllers\FileWorkspaceController::class, 'publicShare'])
    ->middleware('throttle:20,1')->name('api.public.file-shares.show');
Route::post('/public/file-shares/{token}', [\App\Http\Controllers\FileWorkspaceController::class, 'publicShare'])
    ->middleware('throttle:20,1')->name('api.public.file-shares.access');
Route::post('/public/file-shares/{token}/download', [\App\Http\Controllers\FileWorkspaceController::class, 'publicShareDownload'])
    ->middleware('throttle:10,1')->name('api.public.file-shares.download-password');
Route::get('/public/file-shares/{token}/download', [\App\Http\Controllers\FileWorkspaceController::class, 'publicShareDownload'])
    ->middleware('throttle:10,1')->name('api.public.file-shares.download');

// =============================================================================
// 2 & 3. Authenticated Routes – Require a valid Sanctum token
// =============================================================================
//
// This group contains:
//   - Authentication management (logout, profile, token refresh).
//   - The current-user summary endpoint.
//   - The tenant-context diagnostic endpoint, which is deliberately NOT
//     protected by `tenant.membership`. It reports the resolved tenant
//     and whether the user is a member, so callers can debug "why can't I
//     access tenant X?" without ever leaking data from other tenants.
//
// Membership enforcement happens on the tenant-scoped group (§4) via the
// `tenant.membership` middleware, NOT here.
// =============================================================================

Route::middleware(['auth:sanctum', RequirePasswordChange::class])->group(static function (): void {

    Route::post('/auth/password/change', [FirstLoginPasswordController::class, 'change'])
        ->middleware('throttle:5,1')
        ->name('api.auth.password.change');

    Route::patch('/auth/password/update', [AccountPasswordController::class, 'update'])
        ->middleware('throttle:5,1')
        ->name('api.auth.password.update');

    Route::patch('/profile', [AccountProfileController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('api.auth.profile.update');

    Route::get('/preferences', [AccountPreferencesController::class, 'show'])
        ->name('api.preferences.show');

    Route::patch('/preferences', [AccountPreferencesController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('api.preferences.update');

    Route::get('/auth/sessions', [AuthController::class, 'deviceSessions'])
        ->name('api.auth.sessions.index');

    Route::delete('/auth/sessions/{sessionId}', [AuthController::class, 'revokeDeviceSession'])
        ->whereUuid('sessionId')
        ->middleware('throttle:10,1')
        ->name('api.auth.sessions.revoke');

    Route::post('/auth/step-up/challenges', [AuthController::class, 'requestStepUpChallenge'])
        ->middleware('throttle:3,10')
        ->name('api.auth.step-up.challenges');

    Route::post('/auth/step-up/verify', [AuthController::class, 'verifyStepUpChallenge'])
        ->middleware('throttle:5,1')
        ->name('api.auth.step-up.verify');

    // Administrator-assisted recovery is limited to platform super-admins.
    // The controller consumes a target-bound, single-use critical-action grant.
    Route::post('/admin/users/{userId}/password-recovery-token', [AuthController::class, 'issueAdministratorRecoveryToken'])
        ->whereNumber('userId')
        ->middleware(['auth.role:super_admin', 'throttle:3,10'])
        ->name('api.auth.admin.password-recovery.issue');

    Route::post('/auth/device-pin/enroll', [AuthController::class, 'enrollDevicePin'])
        ->middleware('auth.step_up:identity_change')
        ->name('api.auth.device-pin.enroll');

    Route::post('/auth/identity-change/challenge', [AuthController::class, 'requestIdentityChangeChallenge'])
        ->middleware('throttle:3,10')
        ->name('api.auth.identity-change.challenge');

    Route::post('/auth/identity-change/verify', [AuthController::class, 'verifyIdentityChangeChallenge'])
        ->middleware('throttle:5,1')
        ->name('api.auth.identity-change.verify');

    Route::patch('/auth/identity', [AuthController::class, 'changeIdentity'])
        ->middleware('throttle:5,1')
        ->name('api.auth.identity.update');

    // Account-level locale preference; intentionally independent of tenant context.
    Route::post('/locale', [LocalePreferenceController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('api.locale.update');

    // -------------------------------------------------------------------------
    // Multi-factor Authentication
    // -------------------------------------------------------------------------

    Route::post('/mfa/totp/enroll', [AuthController::class, 'beginTotpEnrollment'])
        ->middleware('throttle:3,1')
        ->name('api.auth.mfa.totp.enroll');

    Route::post('/mfa/totp/confirm', [AuthController::class, 'confirmTotpEnrollment'])
        ->middleware('throttle:5,1')
        ->name('api.auth.mfa.totp.confirm');

    Route::post('/mfa/totp/disable', [AuthController::class, 'disableTotp'])
        ->middleware('throttle:5,1')
        ->name('api.auth.mfa.totp.disable');

    Route::post('/phone/verification/request', [PhoneVerificationController::class, 'requestCode'])
        ->middleware('throttle:3,10')
        ->name('api.auth.phone-verification.request');

    Route::post('/phone/verification/confirm', [PhoneVerificationController::class, 'confirmCode'])
        ->middleware('throttle:5,1')
        ->name('api.auth.phone-verification.confirm');

    // -------------------------------------------------------------------------
    // Authentication Management
    // -------------------------------------------------------------------------

    /**
     * Logout
     *
     * Revokes all tokens belonging to the authenticated user.
     */
    Route::post('/logout', [AuthController::class, 'logout'])
        ->name('api.auth.logout');

    /**
     * Profile
     *
     * Returns the full user profile: identity, tenants, roles, permissions.
     */
    Route::get('/profile', [AuthController::class, 'profile'])
        ->name('api.auth.profile');

    /**
     * Refresh Token
     *
     * Revokes the current token and issues a new one.
     */
    Route::post('/token/refresh', [AuthController::class, 'refreshToken'])
        ->name('api.auth.token.refresh');

    // -------------------------------------------------------------------------
    // Current User Summary
    // -------------------------------------------------------------------------

    /**
     * Authenticated User Summary
     *
     * Lightweight endpoint returning basic identity plus tenant / role /
     * permission slugs. Useful for frontend authorisation heuristics.
     *
     * Response follows the ARNA envelope:
     *   {
     *     "success": true,
     *     "data": {
     *       id, name, email, locale, default_tenant_id,
     *       tenants, roles, permissions
     *     }
     *   }
     *
     * The `name` attribute is provided by the `getNameAttribute()` accessor
     * added in Phase 1 Amendment A4, which projects the composed Ethiopian
     * full name (Amharic-first, English fallback) from the six underlying
     * name columns.
     *
     * -----------------------------------------------------------------------------
     * PERMISSIONS — Revision 1.3.1
     * -----------------------------------------------------------------------------
     * The `permissions` field is the union of:
     *
     *   1. Permissions granted directly to the user
     *      (`user_has_permissions`, exposed via `$user->permissions`).
     *
     *   2. Permissions granted to any role the user holds
     *      (`user_has_roles` → `role_has_permissions`, exposed via
     *      `$user->roles[*]->permissions`).
     *
     * Both paths are needed. In the current ARNA deployment, path (1) is
     * always empty — the platform grants permissions exclusively through
     * roles — but path (1) remains in the merge so that a future direct
     * grant (an executive override, an emergency elevation) is reflected
     * without a code change.
     *
     * The result is deduplicated and re-indexed so the JSON output is a
     * plain array of unique slug strings with no gaps.
     *
     * WHY THIS IS DONE HERE AND NOT IN THE MODEL:
     * The User model's `permissions()` relation is documented as "directly
     * assigned" and is used correctly elsewhere (the AuthorizationService
     * tests it explicitly as part of `hasPermission()`, falling through to
     * the roles path on miss). Changing the relation to merge both paths
     * would break that explicit fall-through. The union is a presentation
     * concern of this endpoint, so it lives at the endpoint.
     *
     * The roles' permissions are eager-loaded via `loadMissing` before the
     * merge, so the endpoint is two queries rather than one-plus-N.
     */
    Route::get('/user', static function (Request $request): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        /*
         * Eager-load tenants, roles-with-permissions, and direct
         * permissions in one call. `loadMissing` is a no-op for relations
         * a route middleware has already loaded; otherwise it adds a
         * single query per relation and one for the nested roles.
         * permissions. This replaces the implicit lazy loading that the
         * previous version triggered on `$user->tenants` and
         * `$user->roles`, and adds `roles.permissions` (the new
         * dependency introduced by revision 1.3.1).
         */
        $user->loadMissing(['activeTenants', 'roles.permissions', 'permissions']);

        /*
         * Merge direct grants with role-derived grants, deduplicate by
         * slug, and re-index. `pluck('slug')` returns a Collection;
         * `merge(...)` concatenates; `unique()` drops duplicates;
         * `values()` re-indexes so the JSON output has no gaps.
         *
         * The nesting `$user->roles->flatMap->permissions->pluck('slug')`
         * is Laravel Collection higher-order syntax equivalent to:
         *
         *     $user->roles
         *         ->flatMap(fn ($role) => $role->permissions)
         *         ->pluck('slug')
         *
         * It works because `roles.permissions` was eager-loaded above,
         * so no lazy loading fires inside the closure.
         */
        $permissionSlugs = $user->permissions
            ->pluck('slug')
            ->merge($user->roles->flatMap->permissions->pluck('slug'))
            ->unique()
            ->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'id'                => $user->id,
                'name'              => $user->name,
                'email'             => $user->email,
                'locale'            => $user->locale,
                'default_tenant_id' => $user->default_tenant_id,
                'must_change_password' => (bool) $user->must_change_password,
                'tenants'           => $user->activeTenants->map(static fn ($tenant): array => [
                    'id'        => $tenant->id,
                    'slug'      => $tenant->slug,
                    'name'      => $tenant->display_name,
                    'is_active' => (bool) $tenant->is_active,
                ])->values(),
                'roles'             => $user->roles->pluck('slug'),
                'permissions'       => $permissionSlugs,
            ],
        ]);
    })->name('api.user');

    // -------------------------------------------------------------------------
    // Diagnostic: Tenant Context
    // -------------------------------------------------------------------------
    //
    // Intentionally OUTSIDE the `tenant.membership` group.
    //
    // Why:
    //   - `tenant.membership` returns 403 for non-members, which would make
    //     the diagnostic endpoint useless for debugging membership issues.
    //   - `tenant.membership` also returns 400 when no tenant is resolved,
    //     but this endpoint must return 200 with `tenant_id: null` in that
    //     case so clients can distinguish "no tenant" from "forbidden".
    //
    // Security:
    //   - Still requires `auth:sanctum`, so only authenticated users can
    //     inspect their own tenant context.
    //   - Never exposes data from other tenants; only reports the tenant
    //     resolved for the current request and the caller's own membership.
    //
    // The controller (`TenantContextController`) encapsulates the resolution
    // logic, the `is_member` computation, and the `resolution_source`
    // detection. See its class documentation for the full contract.
    // -------------------------------------------------------------------------

    Route::get('/tenant-context', [TenantContextController::class, 'show'])
        ->name('api.tenant.context');
});

// =============================================================================
// Corporate Site CMS Administration — platform-wide, permission-gated
// =============================================================================
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'auth.permission:public-content.review'])
    ->prefix('admin/corporate-site/pages')
    ->name('api.admin.corporate-site.pages.')
    ->group(static function (): void {
        Route::get('/', [CorporateSiteController::class, 'adminIndex'])->name('index');
        Route::post('/', [CorporateSiteController::class, 'adminStore'])->name('store');
        Route::put('/{id}', [CorporateSiteController::class, 'adminUpdate'])->whereNumber('id')->name('update');
        Route::post('/{id}/lifecycle', [CorporateSiteController::class, 'lifecycle'])->whereNumber('id')->name('lifecycle');
        Route::post('/{id}/{decision}', [CorporateSiteController::class, 'adminReview'])
            ->whereNumber('id')
            ->whereIn('decision', ['approve', 'publish', 'schedule', 'unpublish'])
            ->name('review');
    });


// Public website layout manager — authenticated, permission-gated.
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'auth.permission:public-content.review'])
    ->prefix('admin/corporate-site/layout')
    ->name('api.admin.corporate-site.layout.')
    ->group(static function (): void {
        Route::get('/', [CorporateSiteLayoutController::class, 'adminShow'])->name('show');
        Route::put('/', [CorporateSiteLayoutController::class, 'save'])->name('save');
        Route::post('/approve', [CorporateSiteLayoutController::class, 'approve'])->name('approve');
        Route::post('/publish', [CorporateSiteLayoutController::class, 'publish'])->name('publish');
        Route::get('/history', [CorporateSiteLayoutController::class, 'history'])->name('history');
        Route::post('/restore', [CorporateSiteLayoutController::class, 'restore'])->name('restore');
        Route::get('/preview', [CorporateSiteLayoutController::class, 'preview'])->name('preview');
    });

// Corporate editorial entries and contact-inquiry administration.
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'auth.permission:public-content.review'])
    ->prefix('admin/corporate-site')
    ->name('api.admin.corporate-site.')
    ->group(static function (): void {
        Route::post('/media', [CorporateSiteEntryController::class, 'uploadMedia'])->middleware('throttle:5,10')->name('media.store');
        Route::get('/entries', [CorporateSiteEntryController::class, 'adminEntries'])->name('entries.index');
        Route::post('/entries', [CorporateSiteEntryController::class, 'adminStore'])->name('entries.store');
        Route::put('/entries/{id}', [CorporateSiteEntryController::class, 'adminUpdate'])->whereNumber('id')->name('entries.update');
        Route::post('/entries/{id}/lifecycle', [CorporateSiteEntryController::class, 'lifecycle'])->whereNumber('id')->name('entries.lifecycle');
        Route::post('/entries/{id}/scan', [CorporateSiteEntryController::class, 'scanMedia'])->whereNumber('id')->name('entries.scan');
        Route::post('/entries/{id}/{decision}', [CorporateSiteEntryController::class, 'review'])
            ->whereNumber('id')->whereIn('decision', ['approve', 'publish', 'reject', 'unpublish'])->name('entries.review');
        Route::get('/inquiries', [CorporateSiteEntryController::class, 'adminInquiries'])->name('inquiries.index');
        Route::put('/inquiries/{id}', [CorporateSiteEntryController::class, 'updateInquiry'])->whereNumber('id')->name('inquiries.update');
    });

// =============================================================================
// Public Content Administration — platform-wide, permission-gated
// =============================================================================
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'auth.permission:public-content.review'])
    ->prefix('admin/public-content')
    ->name('api.admin.public-content.')
    ->group(static function (): void {
        Route::get('/', [PublicContentController::class, 'adminIndex'])->name('index');
        Route::put('/{id}', [PublicContentController::class, 'update'])->whereNumber('id')->name('update');
        Route::post('/{id}/{decision}', [PublicContentController::class, 'review'])
            ->whereNumber('id')
            ->whereIn('decision', ['approve', 'reject', 'request-changes', 'publish', 'unpublish'])
            ->name('review');
    });

// =============================================================================
// 4. Tenant-Scoped Routes – Require authentication AND tenant membership
// =============================================================================
//
// Every route in this group is protected by two middlewares:
//   - `auth:sanctum`      – establishes the authenticated user.
//   - `tenant.membership` – verifies that the user belongs to the tenant
//                            resolved by the global TenantContextMiddleware.
//
// Failure modes:
//   - No tenant resolved             → 400 TENANT_REQUIRED.
//   - Tenant resolved, user is not   → 403 TENANT_ACCESS_DENIED.
//     a member
//   - Permission check fails         → 403 AUTH_PERMISSION_DENIED.
//   - Role check fails               → 403 AUTH_ROLE_DENIED.
//   - Application access fails       → 403 AUTH_APPLICATION_DENIED.
//
// All denials are additionally persisted as `security_events` rows via the
// `AuthorizationFailureEvent` pipeline (see LogAuthorizationFailureListener).
// =============================================================================

Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'tenant.membership'])->group(static function (): void {

    // Read-only Executive Overview; the controller enforces the frozen role audience
    // and independently authorizes each Finance widget against the current tenant.
    Route::get('/dashboard/v1/overview', [\App\Http\Controllers\ExecutiveOverviewController::class, 'show'])
        ->middleware(['auth.permission:dashboard.executive.view', 'throttle:60,1'])
        ->name('api.dashboard.executive-overview');

    // -------------------------------------------------------------------------
    // Launcher — the caller's launchable application catalog
    // -------------------------------------------------------------------------
    //
    // Returns the applications from the platform_applications registry
    // that are (a) active, (b) frontend-ready, and (c) reachable by the
    // authenticated user — i.e. the caller holds the matching
    // `app.{slug}.access` permission (granted directly or via a role).
    //
    // The permission filter runs in the controller, not as route
    // middleware, because the required permission varies per row. See
    // ApplicationController's class docblock for the filter semantics
    // and the reasoning behind the PHP-side check.
    //
    // No additional middleware is applied. Application-level
    // authorization is enforced inside the controller.
    //
    // Route name: api.launcher. The frontend's launcher feature
    // (src/features/launcher/service.ts) fetches this endpoint after
    // login and after the shell mounts.
    //
    // Added in revision 1.3.2 — see the file header for the full
    // diagnosis of the missing route.
    // -------------------------------------------------------------------------

    Route::get('/launcher', [ApplicationController::class, 'index'])
        ->name('api.launcher');

    // Central notification inbox: active tenant membership is enforced by
    // this enclosing group; the service additionally scopes every record
    // to the authenticated recipient and resolved tenant.
    Route::prefix('/notifications')->name('api.notifications.')
        ->middleware('auth.permission:notifications.view')
        ->group(static function (): void {
            Route::get('/', [NotificationController::class, 'index'])->name('index');
            Route::get('/unread-count', [NotificationController::class, 'unreadCount'])->name('unread-count');
            Route::post('/{id}/read', [NotificationController::class, 'markRead'])
                ->whereUuid('id')
                ->name('read');
            Route::post('/read-all', [NotificationController::class, 'markAllRead'])->name('read-all');
        });

    // Official announcements remain tenant-scoped. The controller applies
    // distinct manage, approve and publish permissions and prevents self-approval.
    Route::prefix('/announcements')->name('api.announcements.')->group(static function (): void {
        Route::get('/', [CommunicationAnnouncementController::class, 'index'])->name('index');
        Route::post('/', [CommunicationAnnouncementController::class, 'store'])->name('store');
        Route::post('/{id}/submit', [CommunicationAnnouncementController::class, 'submit'])->whereUuid('id')->name('submit');
        Route::post('/{id}/approve', [CommunicationAnnouncementController::class, 'approve'])->whereUuid('id')->name('approve');
        Route::post('/{id}/publish', [CommunicationAnnouncementController::class, 'publish'])->whereUuid('id')->name('publish');
        Route::post('/{id}/acknowledge', [CommunicationAnnouncementController::class, 'acknowledge'])->whereUuid('id')->name('acknowledge');
    });

    // -------------------------------------------------------------------------
    // -------------------------------------------------------------------------
    // People Profile — explicit tenant visibility and tenant-scoped mutations
    // -------------------------------------------------------------------------

    Route::prefix('/people')->name('api.people.')->group(static function (): void {
        Route::get('/', [PersonController::class, 'index'])->name('index');
        Route::post('/', [PersonController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('store');
        Route::get('/{publicId}', [PersonController::class, 'show'])
            ->whereUuid('publicId')
            ->name('show');
        Route::get('/{publicId}/documents', [PersonController::class, 'documents'])
            ->whereUuid('publicId')
            ->middleware('auth.permission:people.manage')
            ->name('documents.index');
        Route::post('/{publicId}/documents', [PersonController::class, 'linkDocument'])
            ->whereUuid('publicId')
            ->middleware('auth.permission:people.manage')
            ->name('documents.link');
        Route::delete('/{publicId}/documents/{fileId}', [PersonController::class, 'unlinkDocument'])
            ->whereUuid('publicId')
            ->whereNumber('fileId')
            ->middleware('auth.permission:people.manage')
            ->name('documents.unlink');
        Route::post('/{publicId}/documents/{fileId}/unlink', [PersonController::class, 'unlinkDocument'])
            ->whereUuid('publicId')
            ->whereNumber('fileId')
            ->middleware('auth.permission:people.manage')
            ->name('documents.unlink-command');
        Route::get('/{publicId}/relationships', [PersonController::class, 'relationships'])
            ->whereUuid('publicId')
            ->middleware('auth.permission:people.manage')
            ->name('relationships');
        Route::get('/{publicId}/relationships/{domain}/options', [PersonController::class, 'relationshipOptions'])
            ->whereUuid('publicId')
            ->whereIn('domain', ['employees', 'shareholders', 'governance-memberships'])
            ->middleware('auth.permission:people.manage')
            ->name('relationships.options');
        Route::post('/{publicId}/relationships/{domain}/{recordId}', [PersonController::class, 'linkDomain'])
            ->whereUuid('publicId')
            ->whereIn('domain', ['employees', 'shareholders', 'governance-memberships'])
            ->whereNumber('recordId')
            ->middleware('auth.permission:people.manage')
            ->name('relationships.link');
        Route::post('/{publicId}/relationships/{domain}/{recordId}/unlink', [PersonController::class, 'unlinkDomain'])
            ->whereUuid('publicId')
            ->whereIn('domain', ['employees', 'shareholders', 'governance-memberships'])
            ->whereNumber('recordId')
            ->middleware('auth.permission:people.manage')
            ->name('relationships.unlink-command');
        Route::delete('/{publicId}/relationships/{domain}/{recordId}', [PersonController::class, 'unlinkDomain'])
            ->whereUuid('publicId')
            ->whereIn('domain', ['employees', 'shareholders', 'governance-memberships'])
            ->whereNumber('recordId')
            ->middleware('auth.permission:people.manage')
            ->name('relationships.unlink');
        // Global account-link permission is enforced by PersonIdentityService.
        Route::post('/{publicId}/account', [PersonController::class, 'linkAccount'])
            ->whereUuid('publicId')
            ->name('account.link');
        Route::delete('/{publicId}/account', [PersonController::class, 'unlinkAccount'])
            ->whereUuid('publicId')
            ->name('account.unlink');
        Route::put('/{publicId}', [PersonController::class, 'update'])
            ->whereUuid('publicId')
            ->middleware('auth.permission:people.manage')
            ->name('update');
    });

    // Formal Documents workspace. Every route inherits authenticated tenant membership;
    // each operation has a separate server-side permission and author/data-scope check.
    $documents = \\App\\Http\\Controllers\\DocumentWorkspaceController::class;
    Route::prefix('/documents')->name('api.documents.')->group(static function () use ($documents): void {
        Route::get('/categories', [$documents, 'categories'])->middleware('auth.permission:documents.view')->name('categories');
        Route::get('/issuers', [$documents, 'issuers'])->middleware('auth.permission:documents.create')->name('issuers');
        Route::get('/templates', [$documents, 'templates'])->middleware('auth.permission:documents.view')->name('templates.index');
        Route::post('/templates', [$documents, 'createTemplate'])->middleware('auth.permission:documents.templates.manage')->name('templates.store');
        Route::post('/templates/{templateId}/publish', [$documents, 'publishTemplate'])->whereNumber('templateId')->middleware('auth.permission:documents.templates.manage')->name('templates.publish');
        Route::get('/workflows', [$documents, 'index'])->middleware('auth.permission:documents.view')->name('workflows.index');
        Route::post('/workflows', [$documents, 'store'])->middleware('auth.permission:documents.create')->name('workflows.store');
        Route::get('/workflows/{workflowId}', [$documents, 'show'])->whereNumber('workflowId')->middleware('auth.permission:documents.view')->name('workflows.show');
        Route::put('/workflows/{workflowId}/content', [$documents, 'updateContent'])->whereNumber('workflowId')->middleware('auth.permission:documents.update')->name('workflows.content.update');
        Route::get('/workflows/{workflowId}/preview', [$documents, 'preview'])->whereNumber('workflowId')->middleware('auth.permission:documents.view')->name('workflows.preview');
        Route::post('/workflows/{workflowId}/submit', [$documents, 'submit'])->whereNumber('workflowId')->middleware('auth.permission:documents.submit')->name('workflows.submit');
    });

    // File Management
    // -------------------------------------------------------------------------

    Route::prefix('/files')->name('api.files.')->group(static function (): void {

        /** Upload a file (multipart/form-data). */
        Route::post('/upload', [FileController::class, 'upload'])
            ->name('upload');

        /** List files for the current tenant (paginated, filterable). */
        Route::get('/', [FileController::class, 'index'])
            ->name('index');

        /** List recoverable files in the tenant recycle bin. */
        Route::get('/trash', [FileController::class, 'trash'])
            ->name('trash');

        /** Tenant storage usage summary. */
        Route::get('/storage', [FileController::class, 'storageSummary'])
            ->name('storage');

        /** Get file metadata (no content). */
        Route::get('/{id}', [FileController::class, 'show'])
            ->whereNumber('id')
            ->name('show');

        /** Download file content (streamed). */
        Route::get('/{id}/download', [FileController::class, 'download'])
            ->name('download');

        /** Update file metadata or replace content (creates a new version). */
        Route::put('/{id}', [FileController::class, 'update'])
            ->name('update');

        /** Upload a replacement binary as a new immutable version. */
        Route::post('/{id}/versions', [FileController::class, 'createVersion'])
            ->name('versions.create');

        /** Soft delete a file (recoverable). */
        Route::delete('/{id}', [FileController::class, 'destroy'])
            ->name('destroy');

        /** Permanently delete a file (hard delete). */
        Route::delete('/{id}/force', [FileController::class, 'forceDestroy'])
            ->name('force-destroy');

        /** Restore a soft-deleted file. */
        Route::post('/{id}/restore', [FileController::class, 'restore'])
            ->name('restore');

        /** Get version history of a file. */
        Route::get('/{id}/versions', [FileController::class, 'versions'])
            ->name('versions');

        // Tenant workspace organization, metadata and capability sharing.
        $workspace = \App\Http\Controllers\FileWorkspaceController::class;
        Route::get('/folders', [$workspace, 'folders'])->name('folders.index');
        Route::post('/folders', [$workspace, 'createFolder'])->name('folders.store');
        Route::put('/folders/{id}/permissions', [$workspace, 'setFolderPermission'])->whereNumber('id')->name('folders.permissions');
        Route::put('/folders/{id}/move', [$workspace, 'moveFolder'])->whereNumber('id')->name('folders.move');
        Route::delete('/folders/{id}', [$workspace, 'deleteFolder'])->whereNumber('id')->name('folders.destroy');
        Route::put('/{id}/folder', [$workspace, 'moveFile'])->whereNumber('id')->name('folder.update');
        Route::get('/tags', [$workspace, 'tags'])->name('tags.index');
        Route::post('/tags', [$workspace, 'createTag'])->name('tags.store');
        Route::put('/{id}/tags', [$workspace, 'assignTags'])->whereNumber('id')->name('tags.assign');
        Route::get('/favorites', [$workspace, 'favorites'])->name('favorites.index');
        Route::put('/{id}/favorite', [$workspace, 'toggleFavorite'])->whereNumber('id')->name('favorites.toggle');
        Route::get('/{id}/shares', [$workspace, 'shares'])->whereNumber('id')->name('shares.index');
        Route::post('/{id}/shares', [$workspace, 'createShare'])->whereNumber('id')->name('shares.store');
        Route::delete('/shares/{shareId}', [$workspace, 'revokeShare'])->whereNumber('shareId')->name('shares.revoke');

        /** Get the latest version of a file. */
        Route::get('/{id}/latest', [FileController::class, 'latestVersion'])
            ->name('latest');
    });
});


/**
 * Organization domain — tenant membership is necessary but not sufficient;
 * each operation also checks an explicit domain permission and tenant boundary.
 */
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'tenant.membership'])
    ->prefix('organization')
    ->name('api.organization.')
    ->group(static function (): void {
        $controller = \MaaleArna\Arna\Core\Domains\Organization\Http\Controllers\OrganizationController::class;

        Route::get('/units', [$controller, 'index'])->name('units.index');
        Route::post('/units', [$controller, 'store'])->name('units.store');
        Route::get('/units/{id}', [$controller, 'show'])->whereNumber('id')->name('units.show');
        Route::put('/units/{id}', [$controller, 'update'])->whereNumber('id')->name('units.update');
        Route::delete('/units/{id}', [$controller, 'archive'])->whereNumber('id')->name('units.archive');
        Route::get('/units/{id}/assignments', [$controller, 'assignments'])->whereNumber('id')->name('units.assignments.index');
        Route::post('/units/{id}/assignments', [$controller, 'assign'])->whereNumber('id')->name('units.assignments.store');
        Route::patch('/assignments/{id}', [$controller, 'updateAssignment'])->whereNumber('id')->name('assignments.update');
    });




// =============================================================================
// 5. Fallback – Delegate to the canonical error renderer
// =============================================================================
//
// The fallback does NOT return its own JSON envelope. Instead, it throws a
// `NotFoundHttpException` that is caught by the unified renderable callback
// in `bootstrap/app.php`. This guarantees the response shape is identical to
// every other error path:
//
//     {
//       "success": false,
//       "error": {
//         "code":       "ROUTE_NOT_FOUND",
//         "message":    "The requested endpoint does not exist.",
//         "request_id": "<from header or generated>",
//         "timestamp":  "<ISO 8601>"
//       }
//     }
//
// Previously, this route returned a hand-rolled envelope which was missing
// `request_id` and `timestamp`. Delegating to the shared renderer removes
// the divergence and is covered by `ApiErrorContractTest`.
// =============================================================================

// Admin audit and security investigation — read-only audit trail plus
// explicitly audited security-event resolution. All reads and writes are tenant-bound.
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'auth.permission:app.admin.access', 'tenant.membership'])
    ->prefix('admin')
    ->name('api.admin.audit-security.')
    ->group(static function (): void {
        Route::get('/audit-logs', [\App\Http\Controllers\Admin\AdminAuditSecurityController::class, 'auditLogs'])
            ->middleware('auth.permission:audit.view')
            ->name('audit.index');
        Route::get('/audit-logs/{id}', [\App\Http\Controllers\Admin\AdminAuditSecurityController::class, 'auditLog'])
            ->whereNumber('id')
            ->middleware('auth.permission:audit.view')
            ->name('audit.show');
        Route::get('/security-events', [\App\Http\Controllers\Admin\AdminAuditSecurityController::class, 'securityEvents'])
            ->middleware('auth.permission:security-event.view')
            ->name('security.index');
        Route::get('/security-events/{id}', [\App\Http\Controllers\Admin\AdminAuditSecurityController::class, 'securityEvent'])
            ->whereNumber('id')
            ->middleware('auth.permission:security-event.view')
            ->name('security.show');
        Route::post('/security-events/{id}/resolve', [\App\Http\Controllers\Admin\AdminAuditSecurityController::class, 'resolveSecurityEvent'])
            ->whereNumber('id')
            ->middleware('auth.permission:security-event.resolve')
            ->name('security.resolve');
    });



// D08 Task & Work Management — the authoritative task lifecycle owner.
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'tenant.membership'])->prefix('/tasks')->name('api.tasks.')->group(static function (): void {
    $controller = \MaaleArna\Arna\Core\Domains\Task\Http\Controllers\TaskController::class;

    Route::get('/', [$controller, 'index'])->middleware('auth.permission:task.view')->name('index');
    Route::get('/deadlines', [$controller, 'deadlines'])->middleware('auth.permission:task.view')->name('deadlines');
    Route::post('/', [$controller, 'store'])->middleware('auth.permission:task.create')->name('store');
    Route::get('/{id}', [$controller, 'show'])->whereUuid('id')->middleware('auth.permission:task.view')->name('show');
    Route::patch('/{id}', [$controller, 'update'])->whereUuid('id')->middleware('auth.permission:task.update')->name('update');
    Route::post('/{id}/assign', [$controller, 'assign'])->whereUuid('id')->middleware('auth.permission:task.assign')->name('assign');
    Route::post('/{id}/dependencies', [$controller, 'addDependency'])->whereUuid('id')->middleware('auth.permission:task.update')->name('dependencies.add');
    Route::delete('/{id}/dependencies/{dependsOnId}', [$controller, 'removeDependency'])
        ->whereUuid('id')->whereUuid('dependsOnId')
        ->middleware('auth.permission:task.update')->name('dependencies.remove');
});

// Calendar — authenticated tenant members with explicit Calendar capabilities.
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'tenant.membership'])->group(static function (): void {
    // Calendar — tenant membership plus explicit Calendar capability checks.
    Route::prefix('/calendar')->name('api.calendar.')->group(static function (): void {
        $controller = \MaaleArna\Arna\Core\Calendar\Http\Controllers\CalendarController::class;

        Route::get('/dashboard', [$controller, 'dashboard'])
            ->middleware('auth.permission:calendar.view')->name('dashboard');
        Route::get('/calendars', [$controller, 'calendars'])
            ->middleware('auth.permission:calendar.view')->name('calendars.index');
        Route::post('/calendars', [$controller, 'storeCalendar'])
            ->middleware('auth.permission:calendar.create')->name('calendars.store');
        Route::patch('/calendars/{id}', [$controller, 'updateCalendar'])
            ->whereUuid('id')->middleware('auth.permission:calendar.update')->name('calendars.update');
        Route::get('/events', [$controller, 'events'])
            ->middleware('auth.permission:calendar.view')->name('events.index');
        Route::post('/events', [$controller, 'storeEvent'])
            ->middleware('auth.permission:calendar.create')->name('events.store');
        Route::patch('/events/{id}', [$controller, 'updateEvent'])
            ->whereUuid('id')->middleware('auth.permission:calendar.update')->name('events.update');
        Route::post('/events/{eventId}/response', [$controller, 'respond'])
            ->whereUuid('eventId')->middleware('auth.permission:calendar.view')->name('events.respond');
        Route::get('/events/{eventId}/occurrences', [$controller, 'occurrences'])
            ->whereUuid('eventId')->middleware('auth.permission:calendar.view')->name('events.occurrences');
        Route::post('/events/{eventId}/occurrences/cancel', [$controller, 'cancelOccurrence'])
            ->whereUuid('eventId')->middleware('auth.permission:calendar.update')->name('events.occurrences.cancel');
        Route::post('/events/{eventId}/occurrences/move', [$controller, 'moveOccurrence'])
            ->whereUuid('eventId')->middleware('auth.permission:calendar.update')->name('events.occurrences.move');
        Route::get('/appointments', [$controller, 'appointments'])
            ->middleware('auth.permission:calendar.view')->name('appointments.index');
        Route::post('/appointments/availability', [$controller, 'appointmentAvailability'])
            ->middleware('auth.permission:calendar.view')->name('appointments.availability');
        Route::post('/appointments', [$controller, 'bookAppointment'])
            ->middleware('auth.permission:calendar.create')->name('appointments.store');
        Route::post('/appointments/{id}/confirm', [$controller, 'confirmAppointment'])
            ->whereUuid('id')->middleware('auth.permission:calendar.update')->name('appointments.confirm');
        Route::post('/appointments/{id}/decline', [$controller, 'declineAppointment'])
            ->whereUuid('id')->middleware('auth.permission:calendar.update')->name('appointments.decline');
        Route::post('/appointments/{id}/cancel', [$controller, 'cancelAppointment'])
            ->whereUuid('id')->middleware('auth.permission:calendar.update')->name('appointments.cancel');
        Route::get('/appointments/{id}/reschedule-proposals', [$controller, 'rescheduleProposals'])
            ->whereUuid('id')->middleware('auth.permission:calendar.view')->name('appointments.reschedule-proposals.index');
        Route::post('/appointments/{id}/reschedule-proposals', [$controller, 'createRescheduleProposal'])
            ->whereUuid('id')->middleware('auth.permission:calendar.update')->name('appointments.reschedule-proposals.store');
        Route::post('/appointments/{id}/reschedule-proposals/{proposalId}/accept', [$controller, 'acceptRescheduleProposal'])
            ->whereUuid('id')->whereUuid('proposalId')->middleware('auth.permission:calendar.update')->name('appointments.reschedule-proposals.accept');
        Route::post('/appointments/{id}/reschedule-proposals/{proposalId}/decline', [$controller, 'declineRescheduleProposal'])
            ->whereUuid('id')->whereUuid('proposalId')->middleware('auth.permission:calendar.update')->name('appointments.reschedule-proposals.decline');
        Route::post('/appointments/{id}/reschedule-proposals/{proposalId}/withdraw', [$controller, 'withdrawRescheduleProposal'])
            ->whereUuid('id')->whereUuid('proposalId')->middleware('auth.permission:calendar.update')->name('appointments.reschedule-proposals.withdraw');

        Route::get('/resources', [$controller, 'resources'])
            ->middleware('auth.permission:calendar.view')->name('resources.index');
        Route::post('/resources', [$controller, 'storeResource'])
            ->middleware('auth.permission:calendar.create')->name('resources.store');
        Route::patch('/resources/{id}', [$controller, 'updateResource'])
            ->whereUuid('id')->middleware('auth.permission:calendar.update')->name('resources.update');
        Route::post('/reservations', [$controller, 'reserve'])
            ->middleware('auth.permission:calendar.reserve')->name('reservations.store');
    });
});

// ARNA platform administration — read-only foundation.
// These endpoints are platform-scoped: they intentionally do not require a
// tenant membership header and expose only aggregate/registry metadata.
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'auth.permission:app.admin.access'])
    ->prefix('admin/platform')
    ->name('api.admin.platform.')
    ->group(static function (): void {
        Route::get('/overview', \App\Http\Controllers\Admin\PlatformOverviewController::class)
            ->middleware('auth.permission:platform.overview.read')
            ->name('overview');

        Route::get('/applications', [\App\Http\Controllers\Admin\PlatformApplicationsController::class, 'index'])
            ->middleware('auth.permission:platform.applications.read')
            ->name('applications.index');

        Route::get('/domains', [\App\Http\Controllers\Admin\PlatformDomainInventoryController::class, 'index'])
            ->middleware('auth.permission:platform.domains.read')
            ->name('domains.index');

        Route::get('/integrations', [\App\Http\Controllers\Admin\PlatformIntegrationInventoryController::class, 'index'])
            ->middleware('auth.permission:platform.integrations.read')
            ->name('integrations.index');

        Route::get('/integrations/registry', [\App\Http\Controllers\Admin\PlatformIntegrationRegistryController::class, 'index'])
            ->middleware('auth.permission:platform.integrations.read')
            ->name('integrations.registry.index');

        Route::post('/integrations/registry', [\App\Http\Controllers\Admin\PlatformIntegrationRegistryController::class, 'store'])
            ->middleware('auth.permission:platform.integrations.manage')
            ->name('integrations.registry.store');

        Route::patch('/integrations/registry/{id}', [\App\Http\Controllers\Admin\PlatformIntegrationRegistryController::class, 'update'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.manage')
            ->name('integrations.registry.update');

        Route::post('/integrations/registry/{id}/approve', [\App\Http\Controllers\Admin\PlatformIntegrationRegistryController::class, 'approve'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.approve')
            ->name('integrations.registry.approve');

        Route::post('/integrations/registry/{id}/suspend', [\App\Http\Controllers\Admin\PlatformIntegrationRegistryController::class, 'suspend'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.manage')
            ->name('integrations.registry.suspend');

        Route::post('/integrations/registry/{id}/retire', [\App\Http\Controllers\Admin\PlatformIntegrationRegistryController::class, 'retire'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.manage')
            ->name('integrations.registry.retire');

        Route::get('/integrations/adapters', [\App\Http\Controllers\Admin\PlatformProviderAdapterController::class, 'index'])
            ->middleware('auth.permission:platform.integrations.read')
            ->name('integrations.adapters.index');

        Route::post('/integrations/adapters', [\App\Http\Controllers\Admin\PlatformProviderAdapterController::class, 'store'])
            ->middleware('auth.permission:platform.integrations.manage')
            ->name('integrations.adapters.store');

        Route::post('/integrations/adapters/{id}/approve', [\App\Http\Controllers\Admin\PlatformProviderAdapterController::class, 'approve'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.approve')
            ->name('integrations.adapters.approve');

        Route::post('/integrations/registry/{id}/adapter', [\App\Http\Controllers\Admin\PlatformProviderAdapterController::class, 'attach'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.manage')
            ->name('integrations.registry.adapter.attach');

        Route::post('/integrations/registry/{id}/health-checks', [\App\Http\Controllers\Admin\PlatformProviderAdapterController::class, 'runHealthCheck'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.health_check')
            ->name('integrations.registry.health-checks.run');

        Route::get('/integrations/registry/{id}/health-checks', [\App\Http\Controllers\Admin\PlatformProviderAdapterController::class, 'checks'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.read')
            ->name('integrations.registry.health-checks.index');
        
        // Webhook catalogue and lifecycle. Signing secret references are never serialized.
        Route::get('/integrations/webhooks', [\App\Http\Controllers\Admin\PlatformIntegrationOperationsController::class, 'webhooks'])
            ->middleware('auth.permission:platform.integrations.read')->name('integrations.webhooks.index');
        Route::get('/integrations/webhooks/{id}', [\App\Http\Controllers\Admin\PlatformIntegrationOperationsController::class, 'webhook'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.read')->name('integrations.webhooks.show');

        Route::post('/integrations/webhooks', [\App\Http\Controllers\Admin\PlatformIntegrationOperationsController::class, 'createWebhook'])
            ->middleware('auth.permission:platform.integrations.webhooks.manage')->name('integrations.webhooks.store');
        Route::post('/integrations/webhooks/{id}/approve', [\App\Http\Controllers\Admin\PlatformIntegrationOperationsController::class, 'approveWebhook'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.approve')->name('integrations.webhooks.approve');
        Route::post('/integrations/webhooks/{id}/suspend', [\App\Http\Controllers\Admin\PlatformIntegrationOperationsController::class, 'suspendWebhook'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.webhooks.manage')->name('integrations.webhooks.suspend');

        // Delivery records contain digests and sanitized attempt evidence only.
        Route::get('/integrations/deliveries', [\App\Http\Controllers\Admin\PlatformIntegrationOperationsController::class, 'deliveries'])
            ->middleware('auth.permission:platform.integrations.deliveries.read')->name('integrations.deliveries.index');
        Route::get('/integrations/deliveries/{id}', [\App\Http\Controllers\Admin\PlatformIntegrationOperationsController::class, 'delivery'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.deliveries.read')->name('integrations.deliveries.show');
        Route::post('/integrations/deliveries/{id}/retry', [\App\Http\Controllers\Admin\PlatformIntegrationOperationsController::class, 'retryDelivery'])
            ->whereNumber('id')->middleware('auth.permission:platform.integrations.deliveries.retry')->name('integrations.deliveries.retry');
    });

// Tenant-scoped Administration monitoring and notification delivery operations.
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'tenant.membership', 'auth.permission:app.admin.access'])
    ->prefix('admin/monitoring')
    ->name('api.admin.monitoring.')
    ->group(static function (): void {
        $controller = \App\Http\Controllers\Admin\MonitoringOperationsController::class;
        Route::get('/', [$controller, 'overview'])->middleware('auth.permission:monitoring.view')->name('overview');
        Route::get('/configurations', [$controller, 'configurations'])->middleware('auth.permission:monitoring.view')->name('configurations.index');
        Route::put('/configurations/{monitorKey}', [$controller, 'updateConfiguration'])
            ->where('monitorKey', '[a-z0-9_]+')->middleware('auth.permission:monitoring.manage')->name('configurations.update');
        Route::get('/checks', [$controller, 'checks'])->middleware('auth.permission:monitoring.view')->name('checks.index');
        Route::get('/alerts', [$controller, 'alerts'])->middleware('auth.permission:monitoring-alert.view')->name('alerts.index');
        Route::get('/alerts/{alertId}', [$controller, 'showAlert'])->whereUuid('alertId')->middleware('auth.permission:monitoring-alert.view')->name('alerts.show');
        Route::get('/alerts/{alertId}/events', [$controller, 'alertEvents'])->whereUuid('alertId')->middleware('auth.permission:monitoring-alert.view')->name('alerts.events');
        Route::post('/alerts/{alertId}/acknowledge', [$controller, 'acknowledge'])->whereUuid('alertId')->middleware('auth.permission:monitoring-alert.manage')->name('alerts.acknowledge');
        Route::post('/alerts/{alertId}/resolve', [$controller, 'resolve'])->whereUuid('alertId')->middleware('auth.permission:monitoring-alert.manage')->name('alerts.resolve');
    });

Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'tenant.membership', 'auth.permission:app.admin.access'])
    ->prefix('admin/monitoring/notification-deliveries')
    ->name('api.admin.monitoring.notification-deliveries.')
    ->group(static function (): void {
        Route::get('/', [\App\Http\Controllers\Admin\MonitoringOperationsController::class, 'deliveries'])
            ->middleware('auth.permission:notification.delivery.view')->name('index');
    });

// Tenant Integration Center — tenant-owned connection metadata and lifecycle.
// Platform provider registrations remain global; each tenant connection is
// separately persisted, authorized and audited against the resolved tenant.
// Exact-SHA A4 contract: route tests cover tenant membership, section read/manage
// permissions, retry idempotency, and server-resolved tenant isolation.
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'auth.permission:app.admin.access', 'tenant.membership'])
    ->prefix('tenant/integrations/connections')
    ->name('api.tenant.integrations.connections.')
    ->group(static function (): void {
        $controller = \App\Http\Controllers\Admin\TenantIntegrationConnectionController::class;
        Route::get('/', [$controller, 'index'])->middleware('auth.permission:integration.connection.view')->name('index');
        Route::post('/', [$controller, 'store'])->middleware('auth.permission:integration.connection.manage')->name('store');
        Route::get('/{id}', [$controller, 'show'])->whereNumber('id')
            ->middleware('auth.permission:integration.connection.view')->name('show');
        Route::patch('/{id}', [$controller, 'update'])->whereNumber('id')
            ->middleware('auth.permission:integration.connection.manage')->name('update');
        Route::post('/{id}/activate', [$controller, 'activate'])->whereNumber('id')
            ->middleware('auth.permission:integration.connection.manage')->name('activate');
        Route::post('/{id}/suspend', [$controller, 'suspend'])->whereNumber('id')
            ->middleware('auth.permission:integration.connection.manage')->name('suspend');
    });



// Tenant-owned webhook catalogue and delivery history. Every handler resolves
// tenant context server-side and scopes parent/child lookups to that tenant.
Route::middleware(['auth:sanctum', RequirePasswordChange::class, 'auth.permission:app.admin.access', 'tenant.membership'])
    ->prefix('tenant/integrations')
    ->name('api.tenant.integrations.')
    ->group(static function (): void {
        $controller = \App\Http\Controllers\Admin\TenantIntegrationOperationsController::class;
        Route::get('/webhooks', [$controller, 'webhooks'])->middleware('auth.permission:integration.webhook.view')->name('webhooks.index');
        Route::post('/webhooks', [$controller, 'createWebhook'])->middleware('auth.permission:integration.webhook.manage')->name('webhooks.store');
        Route::get('/webhooks/{id}', [$controller, 'webhook'])->whereNumber('id')->middleware('auth.permission:integration.webhook.view')->name('webhooks.show');
        Route::post('/webhooks/{id}/approve', [$controller, 'approveWebhook'])->whereNumber('id')->middleware('auth.permission:integration.webhook.manage')->name('webhooks.approve');
        Route::post('/webhooks/{id}/suspend', [$controller, 'suspendWebhook'])->whereNumber('id')->middleware('auth.permission:integration.webhook.manage')->name('webhooks.suspend');

        Route::get('/deliveries', [$controller, 'deliveries'])->middleware('auth.permission:integration.delivery.view')->name('deliveries.index');
        Route::get('/deliveries/{id}', [$controller, 'delivery'])->whereNumber('id')->middleware('auth.permission:integration.delivery.view')->name('deliveries.show');
        Route::post('/deliveries/{id}/retry', [$controller, 'retryDelivery'])->whereNumber('id')->middleware('auth.permission:integration.delivery.retry')->name('deliveries.retry');
    });


// Tenant-scoped Administration access management. Authority is resolved from
// TenantContextService; request payload tenant/actor fields are never trusted.
Route::middleware([
    'auth:sanctum',
    RequirePasswordChange::class,
    TenantAccessActiveAccount::class,
    'tenant.membership',
    'auth.permission:app.admin.access',
])
    ->prefix('admin/tenant-access')
    ->name('api.admin.tenant-access.')
    ->group(static function (): void {
        $controller = TenantAccessManagementController::class;

        Route::get('/groups', [$controller, 'groups'])
            ->middleware('auth.permission:platform.access.assignments.read')
            ->name('groups.index');
        Route::post('/groups', [$controller, 'storeGroup'])
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('groups.store');
        Route::get('/groups/{group}', [$controller, 'showGroup'])
            ->whereNumber('group')
            ->middleware('auth.permission:platform.access.assignments.read')
            ->name('groups.show');
        Route::patch('/groups/{group}', [$controller, 'updateGroup'])
            ->whereNumber('group')
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('groups.update');
        Route::post('/groups/{group}/members', [$controller, 'addMember'])
            ->whereNumber('group')
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('groups.members.store');
        Route::delete('/groups/{group}/members/{user}', [$controller, 'removeMember'])
            ->whereNumber('group')
            ->whereNumber('user')
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('groups.members.destroy');
        Route::post('/groups/{group}/roles', [$controller, 'addGroupRole'])
            ->whereNumber('group')
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('groups.roles.store');
        Route::post('/groups/{group}/permissions', [$controller, 'addGroupPermission'])
            ->whereNumber('group')
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('groups.permissions.store');
        Route::delete('/group-role-assignments/{assignment}', [$controller, 'revokeGroupRole'])
            ->whereNumber('assignment')
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('group-role-assignments.destroy');
        Route::get('/memberships', [$controller, 'memberships'])
            ->middleware('auth.permission:platform.access.assignments.read')
            ->name('memberships.index');
        Route::get('/users', [$controller, 'users'])
            ->middleware('auth.permission:platform.access.assignments.read')
            ->name('users.index');
        Route::get('/users/{user}', [$controller, 'showUser'])
            ->whereNumber('user')
            ->middleware('auth.permission:platform.access.assignments.read')
            ->name('users.show');
        Route::get('/users/{user}/assignments', [$controller, 'assignments'])
            ->whereNumber('user')
            ->middleware([
                'auth.permission:platform.access.assignments.read',
                'auth.permission:platform.access.audit.read',
            ])
            ->name('users.assignments');
        Route::get('/users/{user}/effective-access', [$controller, 'effectiveAccess'])
            ->whereNumber('user')
            ->middleware([
                'auth.permission:platform.access.assignments.read',
                'auth.permission:platform.access.audit.read',
            ])
            ->name('users.effective-access');
        Route::post('/users/{user}/membership/suspend', [$controller, 'suspendMembership'])
            ->whereNumber('user')
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('users.membership.suspend');
        Route::post('/users/{user}/membership/reactivate', [$controller, 'reactivateMembership'])
            ->whereNumber('user')
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('users.membership.reactivate');
        Route::post('/users/{user}/membership/revoke', [$controller, 'revokeMembership'])
            ->whereNumber('user')
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('users.membership.revoke');
        Route::post('/users/{user}/roles', [$controller, 'addUserRole'])
            ->whereNumber('user')
            ->middleware('auth.permission:platform.access.overrides.manage')
            ->name('users.roles.store');
        Route::post('/users/{user}/role-assignments/{assignment}/revoke', [$controller, 'revokeUserRoleAssignment'])
            ->whereNumber('user')->whereNumber('assignment')
            ->middleware('auth.permission:platform.access.overrides.manage')
            ->name('users.role-assignments.destroy');
        Route::post('/users/{user}/permission-assignments/{assignment}/revoke', [$controller, 'revokeUserPermissionAssignment'])
            ->whereNumber('user')->whereNumber('assignment')
            ->middleware('auth.permission:platform.access.overrides.manage')
            ->name('users.permission-assignments.destroy');
        Route::post('/users/{user}/permissions', [$controller, 'addUserPermission'])
            ->whereNumber('user')
            ->middleware('auth.permission:platform.access.overrides.manage')
            ->name('users.permissions.store');
        Route::post('/policies/roles', [$controller, 'policyRole'])
            ->middleware('auth.permission:platform.access.overrides.manage')
            ->name('policies.roles.store');
        Route::post('/policies/permissions', [$controller, 'policyPermission'])
            ->middleware('auth.permission:platform.access.overrides.manage')
            ->name('policies.permissions.store');
        Route::post('/roles', [$controller, 'storeRole'])
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('roles.store');
        Route::patch('/roles/{role}', [$controller, 'updateRole'])
            ->whereNumber('role')
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('roles.update');
        Route::get('/roles', [$controller, 'roles'])
            ->middleware('auth.permission:platform.access.assignments.read')
            ->name('roles.index');
        Route::get('/roles/{role}', [$controller, 'showRole'])
            ->whereNumber('role')
            ->middleware('auth.permission:platform.access.assignments.read')
            ->name('roles.show');
        Route::put('/roles/{role}/permissions', [$controller, 'syncRolePermissions'])
            ->whereNumber('role')
            ->middleware('auth.permission:platform.access.assignments.manage')
            ->name('roles.permissions.sync');
        Route::get('/permissions', [$controller, 'permissions'])
            ->middleware('auth.permission:platform.access.assignments.read')
            ->name('permissions.index');
    });

Route::fallback(static function (): never {
    throw new NotFoundHttpException('The requested endpoint does not exist.');
})->name('api.fallback');