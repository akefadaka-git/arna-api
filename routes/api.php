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
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PhoneVerificationController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\TenantContextController;
use App\Http\Controllers\PublicCertificateVerificationController;
use App\Http\Controllers\PersonController;
use App\Http\Controllers\PublicContentController;
use App\Http\Controllers\CorporateSiteController;
use App\Http\Controllers\CorporateSiteEntryController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\LocalePreferenceController;
use App\Http\Controllers\CommunicationAnnouncementController;
use App\Http\Controllers\Admin\AdminControlPlaneController;
use App\Http\Controllers\Admin\TenantMembershipAdminController;
use App\Http\Controllers\Admin\TenantRoleOwnerApprovalController;
use MaaleArna\Arna\Core\Auth\Models\User;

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
Route::get('/public/site/home', [CorporateSiteController::class, 'home'])->middleware('throttle:60,1')->name('api.public.site.home');
Route::get('/public/site/pages', [CorporateSiteController::class, 'pages'])->middleware('throttle:60,1')->name('api.public.site.pages.index');
Route::get('/public/site/pages/{locale}/{slug}', [CorporateSiteController::class, 'page'])->whereIn('locale', ['am', 'en'])->middleware('throttle:60,1')->name('api.public.site.pages.show');
Route::get('/public/site/sitemap.xml', [CorporateSiteEntryController::class, 'sitemap'])->middleware('throttle:30,1')->name('api.public.site.sitemap');
Route::post('/public/site/inquiries', [CorporateSiteEntryController::class, 'submitInquiry'])->middleware('throttle:5,10')->name('api.public.site.inquiries.store');
Route::get('/public/site/content/{type}', [CorporateSiteEntryController::class, 'index'])->whereIn('type', ['news', 'announcement', 'publication', 'media', 'career', 'opportunity', 'business', 'service', 'advertisement', 'marketplace'])->middleware('throttle:60,1')->name('api.public.site.content.index');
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
    ->name('api.auth.verify-email');

/**
 * Resend Verification Email
 *
 * Sends a fresh verification link to an unverified user.
 */
Route::post('/verify-email/resend', [AuthController::class, 'resendVerificationEmail'])
    ->middleware('throttle:3,1')
    ->name('api.auth.verify-email.resend');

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

Route::middleware(['auth:sanctum'])->group(static function (): void {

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
        $user->loadMissing(['tenants', 'roles.permissions', 'permissions']);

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
                'tenants'           => $user->tenants->pluck('slug'),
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
// Platform Admin Control Plane — global, independently permission-gated reads
// =============================================================================
Route::middleware(['auth:sanctum', 'auth.permission:platform.identity.read'])
    ->prefix('admin/platform/identity')
    ->name('api.admin.platform.identity.')
    ->group(static function (): void {
        Route::get('/users', [AdminControlPlaneController::class, 'users'])->name('users.index');
    });

Route::middleware(['auth:sanctum', 'auth.permission:platform.rbac.read'])
    ->prefix('admin/platform/rbac')
    ->name('api.admin.platform.rbac.')
    ->group(static function (): void {
        Route::get('/roles', [AdminControlPlaneController::class, 'roles'])->name('roles.index');
        Route::get('/permissions', [AdminControlPlaneController::class, 'permissions'])->name('permissions.index');
    });

Route::middleware(['auth:sanctum', 'auth.permission:platform.tenancy.read'])
    ->prefix('admin/platform/tenants')
    ->name('api.admin.platform.tenants.')
    ->group(static function (): void {
        Route::get('/', [AdminControlPlaneController::class, 'tenants'])->name('index');
        Route::get('/{tenant}/memberships', [AdminControlPlaneController::class, 'memberships'])
            ->whereNumber('tenant')->name('memberships.index');
    });

// =============================================================================
// Tenant Admin Control Plane — membership lifecycle under trusted tenant scope
// =============================================================================
Route::middleware(['auth:sanctum', 'tenant.membership', 'auth.permission:tenant.membership.manage'])
    ->prefix('admin/tenant/memberships/users')
    ->name('api.admin.tenant.memberships.users.')
    ->group(static function (): void {
        $controller = TenantMembershipAdminController::class;
        Route::post('/{user}', [$controller, 'attach'])->whereNumber('user')->name('attach');
        Route::post('/{user}/suspend', [$controller, 'suspend'])->whereNumber('user')->name('suspend');
        Route::post('/{user}/reactivate', [$controller, 'reactivate'])->whereNumber('user')->name('reactivate');
        Route::post('/{user}/revoke', [$controller, 'revoke'])->whereNumber('user')->name('revoke');
    });

// Consequential tenant role changes are challenge/execute only. The service
// verifies one-use Owner-signed evidence bound to the exact mutation payload.
Route::middleware(['auth:sanctum', 'tenant.membership', 'auth.permission:tenant.membership.manage'])
    ->prefix('admin/tenant/rbac')
    ->name('api.admin.tenant.rbac.')
    ->group(static function (): void {
        Route::post('/approval-challenges', [TenantRoleOwnerApprovalController::class, 'challenge'])
            ->name('approval-challenges.create');
        Route::post('/approval-challenges/{challenge}/execute', [TenantRoleOwnerApprovalController::class, 'execute'])
            ->whereUuid('challenge')->name('approval-challenges.execute');
    });

// =============================================================================
// Platform Control Plane — read-only overview, applications, audit and security
// =============================================================================
Route::get('/admin/platform/overview', \App\Http\Controllers\Admin\PlatformOverviewController::class)
    ->middleware(['auth:sanctum', 'auth.permission:platform.overview.read'])
    ->name('api.admin.platform.overview');

Route::get('/admin/platform/applications', [\App\Http\Controllers\Admin\PlatformApplicationsController::class, 'index'])
    ->middleware(['auth:sanctum', 'auth.permission:platform.applications.read'])
    ->name('api.admin.platform.applications.index');

// Platform-wide audit/security is deliberately distinct from tenant audit/security.
Route::get('/admin/platform/audit-logs', [\App\Http\Controllers\Admin\PlatformAuditSecurityController::class, 'auditLogs'])
    ->middleware(['auth:sanctum', 'auth.permission:platform.audit.read'])
    ->name('api.admin.platform.audit-logs.index');
Route::get('/admin/platform/security-events', [\App\Http\Controllers\Admin\PlatformAuditSecurityController::class, 'securityEvents'])
    ->middleware(['auth:sanctum', 'auth.permission:platform.security.read'])
    ->name('api.admin.platform.security-events.index');

// Platform domain registry: separate read, mutation and verification authority.
Route::get('/admin/platform/domains', [\App\Http\Controllers\Admin\PlatformDomainRegistryController::class, 'index'])
    ->middleware(['auth:sanctum', 'auth.permission:platform.domains.read'])
    ->name('api.admin.platform.domains.index');
Route::post('/admin/platform/domains', [\App\Http\Controllers\Admin\PlatformDomainRegistryController::class, 'store'])
    ->middleware(['auth:sanctum', 'auth.permission:platform.domains.manage'])
    ->name('api.admin.platform.domains.store');
Route::patch('/admin/platform/domains/{domain}', [\App\Http\Controllers\Admin\PlatformDomainRegistryController::class, 'update'])
    ->whereNumber('domain')->middleware(['auth:sanctum', 'auth.permission:platform.domains.manage'])
    ->name('api.admin.platform.domains.update');
Route::post('/admin/platform/domains/{domain}/verify', [\App\Http\Controllers\Admin\PlatformDomainRegistryController::class, 'verify'])
    ->whereNumber('domain')->middleware(['auth:sanctum', 'auth.permission:platform.domains.verify'])
    ->name('api.admin.platform.domains.verify');
Route::get('/admin/platform/domains/{domain}/history', [\App\Http\Controllers\Admin\PlatformDomainRegistryController::class, 'history'])
    ->whereNumber('domain')->middleware(['auth:sanctum', 'auth.permission:platform.domains.read'])
    ->name('api.admin.platform.domains.history');

// Settings/configuration use separate read/request/approve permissions.
Route::middleware('auth:sanctum')->prefix('admin/platform')->name('api.admin.platform.')->group(static function (): void {
    $controller = \App\Http\Controllers\Admin\PlatformSettingsController::class;

    Route::get('/settings', [$controller, 'settings'])
        ->middleware('auth.permission:platform.settings.read')->name('settings.index');
    Route::get('/settings/change-requests', [$controller, 'settingRequests'])
        ->middleware('auth.permission:platform.settings.approve')->name('settings.requests.index');
    Route::post('/settings/change-requests', [$controller, 'requestSettingChange'])
        ->middleware('auth.permission:platform.settings.manage')->name('settings.requests.store');
    Route::post('/settings/change-requests/{changeRequest}/approve', [$controller, 'approveSettingChange'])
        ->whereNumber('changeRequest')->middleware('auth.permission:platform.settings.approve')->name('settings.requests.approve');
    Route::post('/settings/change-requests/{changeRequest}/reject', [$controller, 'rejectSettingChange'])
        ->whereNumber('changeRequest')->middleware('auth.permission:platform.settings.approve')->name('settings.requests.reject');

    Route::get('/configuration', [$controller, 'configuration'])
        ->middleware('auth.permission:platform.configuration.read')->name('configuration.index');
    Route::get('/configuration/change-requests', [$controller, 'configurationRequests'])
        ->middleware('auth.permission:platform.configuration.approve')->name('configuration.requests.index');
    Route::post('/configuration/change-requests', [$controller, 'requestConfigurationChange'])
        ->middleware('auth.permission:platform.configuration.manage')->name('configuration.requests.store');
    Route::post('/configuration/change-requests/{changeRequest}/approve', [$controller, 'approveConfigurationChange'])
        ->whereNumber('changeRequest')->middleware('auth.permission:platform.configuration.approve')->name('configuration.requests.approve');
    Route::post('/configuration/change-requests/{changeRequest}/reject', [$controller, 'rejectConfigurationChange'])
        ->whereNumber('changeRequest')->middleware('auth.permission:platform.configuration.approve')->name('configuration.requests.reject');
});

// Provider and operations inventory remains read-only until an action is separately approved.
Route::get('/admin/platform/integrations', [\App\Http\Controllers\Admin\PlatformOperationsController::class, 'integrations'])
    ->middleware(['auth:sanctum', 'auth.permission:platform.integrations.read'])
    ->name('api.admin.platform.integrations.index');
Route::get('/admin/platform/operations/health', [\App\Http\Controllers\Admin\PlatformOperationsController::class, 'health'])
    ->middleware(['auth:sanctum', 'auth.permission:platform.operations.read'])
    ->name('api.admin.platform.operations.health');
Route::get('/admin/platform/operations/observations', [\App\Http\Controllers\Admin\PlatformOperationsController::class, 'observations'])
    ->middleware(['auth:sanctum', 'auth.permission:platform.operations.read'])
    ->name('api.admin.platform.operations.observations');

// Provider action requests have distinct request/approve/Owner-authorize gates.
Route::middleware('auth:sanctum')->prefix('admin/platform/provider-actions')->name('api.admin.platform.provider-actions.')->group(static function (): void {
    $controller = \App\Http\Controllers\Admin\PlatformProviderActionsController::class;

    Route::get('/', [$controller, 'index'])
        ->middleware('auth.permission:platform.providers.actions.read')->name('index');
    Route::post('/', [$controller, 'store'])
        ->middleware('auth.permission:platform.providers.actions.request')->name('store');
    Route::get('/{publicId}/history', [$controller, 'history'])
        ->whereUuid('publicId')->middleware('auth.permission:platform.providers.actions.read')->name('history');
    Route::post('/{publicId}/approve', [$controller, 'approve'])
        ->whereUuid('publicId')->middleware('auth.permission:platform.providers.actions.approve')->name('approve');
    Route::post('/{publicId}/reject', [$controller, 'reject'])
        ->whereUuid('publicId')->middleware('auth.permission:platform.providers.actions.approve')->name('reject');
    Route::post('/{publicId}/owner-authorization', [$controller, 'ownerAuthorize'])
        ->whereUuid('publicId')->middleware('auth.permission:platform.providers.actions.owner-authorize')->name('owner-authorize');
});

// =============================================================================
// Corporate Site CMS Administration — platform-wide, permission-gated
// =============================================================================
Route::middleware(['auth:sanctum', 'auth.permission:public-content.review'])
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


// Corporate editorial entries and contact-inquiry administration.
Route::middleware(['auth:sanctum', 'auth.permission:public-content.review'])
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
Route::middleware(['auth:sanctum', 'auth.permission:public-content.review'])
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

Route::middleware(['auth:sanctum', 'tenant.membership'])->group(static function (): void {

    // Read-only Executive Overview; the controller enforces the frozen role audience
    // and independently authorizes each Finance widget against the current tenant.
    Route::get('/dashboard/v1/overview', [\App\Http\Controllers\ExecutiveOverviewController::class, 'show'])
        ->middleware(['throttle:60,1'])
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
    Route::prefix('/notifications')->name('api.notifications.')->group(static function (): void {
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

    // File Management
    // -------------------------------------------------------------------------

    Route::prefix('/files')->name('api.files.')->group(static function (): void {

        /** Upload a file (multipart/form-data). */
        Route::post('/upload', [FileController::class, 'upload'])
            ->name('upload');

        /** List files for the current tenant (paginated, filterable). */
        Route::get('/', [FileController::class, 'index'])
            ->name('index');

        /** Get file metadata (no content). */
        Route::get('/{id}', [FileController::class, 'show'])
            ->name('show');

        /** Download file content (streamed). */
        Route::get('/{id}/download', [FileController::class, 'download'])
            ->name('download');

        /** Update file metadata or replace content (creates a new version). */
        Route::put('/{id}', [FileController::class, 'update'])
            ->name('update');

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

        /** Get the latest version of a file. */
        Route::get('/{id}/latest', [FileController::class, 'latestVersion'])
            ->name('latest');
    });
});


/**
 * Organization domain — tenant membership is necessary but not sufficient;
 * each operation also checks an explicit domain permission and tenant boundary.
 */
Route::middleware(['auth:sanctum', 'tenant.membership'])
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
Route::middleware(['auth:sanctum', 'auth.permission:app.admin.access', 'tenant.membership'])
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
Route::middleware(['auth:sanctum', 'tenant.membership'])->prefix('/tasks')->name('api.tasks.')->group(static function (): void {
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
Route::middleware(['auth:sanctum', 'tenant.membership'])->group(static function (): void {
    // Calendar — tenant membership plus explicit Calendar capability checks.
    Route::prefix('/calendar')->name('api.calendar.')->group(static function (): void {
        $controller = \MaaleArna\Arna\Core\Calendar\Http\Controllers\CalendarController::class;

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

Route::fallback(static function (): never {
    throw new NotFoundHttpException('The requested endpoint does not exist.');
})->name('api.fallback');