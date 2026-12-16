<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Auth\Services;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use MaaleArna\Arna\Core\Auth\Events\FailedLogin;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Exceptions\AuthenticationException;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Security\Services\SecurityEventService;

/**
 * Stateless authentication, account lifecycle, and security-event service.
 * Tenant attribution prefers verified request context, then explicit input,
 * then the user's default tenant. Revocation uses DB deletion and a SHA-256 blacklist.
 */
final class AuthenticationService
{
    /**
     * Cache key prefix for revoked-token blacklist entries.
     */
    private const REVOKED_TOKEN_CACHE_PREFIX = 'revoked_token:';

    /**
     * Default blacklist TTL in seconds when Sanctum's expiration is null
     * (i.e., tokens never expire) or unset.
     */
    private const DEFAULT_BLACKLIST_TTL = 60 * 60 * 24 * 30; // 30 days

    /**
     * The security event service for logging authentication-related events.
     *
     * @var SecurityEventService|null
     */
    private ?SecurityEventService $securityEventService = null;

    /**
     * Create a new AuthenticationService instance.
     *
     * @param SecurityEventService|null $securityEventService
     */
    public function __construct(?SecurityEventService $securityEventService = null)
    {
        $this->securityEventService = $securityEventService;
    }
    // Authentication (Login, Logout, Token Refresh)

        /**
     * Verify credentials and tenant membership, complete any supplied MFA challenge,
     * then issue a Sanctum token. Failure events are recorded before exceptions.
     *
     * Inactive and unknown accounts share AUTH_INVALID_CREDENTIALS to prevent
     * account enumeration; an explicit tenant mismatch returns HTTP 403.
     *
     * @param string $email
     * @param string $password
     * @param bool $remember
     * @param int|string|null $tenantId
     * @param string|null $mfaChallengeToken
     * @param string|null $mfaCode TOTP or one-time recovery code
     * @return array{user: User, token?: string, mfa_required?: bool, challenge_token?: string}
     * @throws AuthenticationException
     */
    public function login(
        string $email,
        string $password,
        bool $remember = false,
        int|string|null $tenantId = null,
        ?string $mfaChallengeToken = null,
        ?string $mfaCode = null
    ): array {
        // ---------------------------------------------------------------------
        // 1. Stateless credential verification.
        // ---------------------------------------------------------------------
        $user = User::query()
            ->where('email', $email)
            ->where('is_active', true)
            ->first();

        if (!$user instanceof User || !Hash::check($password, $user->password)) {
            // Persist both audit and security events before rendering the authentication failure.
            Event::dispatch(new FailedLogin(
                email:    $email,
                reason:   'invalid_credentials',
                guard:    'api',
                userId:   $user instanceof User ? $user->id : null,
                tenantId: is_int($tenantId) ? $tenantId : null,
            ));

            $this->logSecurityEvent('login.failed', [
                'email'      => $email,
                'reason'     => 'Invalid credentials or inactive account',
                'ip'         => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            throw new AuthenticationException(
                'Invalid email or password.',
                'AUTH_INVALID_CREDENTIALS',
                401
            );
        }

        // ---------------------------------------------------------------------
        // 2. Tenant membership validation.
        // ---------------------------------------------------------------------
        $effectiveTenantId = $tenantId ?? $user->default_tenant_id;

        if ($effectiveTenantId === null) {
            $eligibleTenantIds = $user->activeTenants()
                ->where('tenants.is_active', true)
                ->pluck('tenants.id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values();

            // Never issue a token when the account has no single, safe tenant
            // context. A user with multiple memberships must select a tenant.
            if ($eligibleTenantIds->count() !== 1) {
                Event::dispatch(new FailedLogin(
                    email: $email,
                    reason: 'tenant_context_missing_or_ambiguous',
                    guard: 'api',
                    userId: $user->id,
                    tenantId: null,
                ));

                $this->logSecurityEvent('login.failed', [
                    'email' => $email,
                    'reason' => 'Tenant context missing or ambiguous',
                    'ip' => request()->ip(),
                ]);

                throw new AuthenticationException(
                    'Invalid email or password.',
                    'AUTH_INVALID_CREDENTIALS',
                    401
                );
            }

            $effectiveTenantId = $eligibleTenantIds->first();
        }

        $effectiveTenantId = (int) $effectiveTenantId;
        $tenantIsActive = Tenant::query()
            ->whereKey($effectiveTenantId)
            ->where('is_active', true)
            ->exists();
        $isMember = $tenantIsActive
            && $user->activeTenants()->where('tenants.id', $effectiveTenantId)->exists();

        if (!$isMember) {
            Event::dispatch(new FailedLogin(
                email: $email,
                reason: 'tenant_mismatch',
                guard: 'api',
                userId: $user->id,
                tenantId: $effectiveTenantId,
            ));

            $this->logSecurityEvent('login.failed', [
                'email' => $email,
                'tenant_id' => $effectiveTenantId,
                'reason' => 'User is not a member of an active specified tenant',
                'ip' => request()->ip(),
            ]);

            // Preserve the explicit tenant-selection denial contract. If the
            // tenant was implicit, use the neutral credential failure instead.
            if ($tenantId !== null) {
                throw new AuthenticationException(
                    'User does not have access to the specified tenant.',
                    'AUTH_TENANT_ACCESS_DENIED',
                    403
                );
            }

            throw new AuthenticationException(
                'Invalid email or password.',
                'AUTH_INVALID_CREDENTIALS',
                401
            );
        }

        $tenantId = $effectiveTenantId;

        // 03. Complete an explicitly supplied legacy TOTP challenge; enrollment alone does not force MFA.
        $mfa = app(TotpMfaService::class);
        if ($mfaChallengeToken !== null || $mfaCode !== null) {
            if (
                $mfaChallengeToken === null
                || $mfaCode === null
                || ! $mfa->completeLoginChallenge($user, (int) $tenantId, $mfaChallengeToken, $mfaCode)
            ) {
                $this->logSecurityEvent('login.mfa_failed', [
                    'user_id' => $user->id,
                    'tenant_id' => $tenantId,
                    'ip' => request()->ip(),
                ]);

                throw new AuthenticationException(
                    'Invalid authentication code or expired challenge.',
                    'AUTH_MFA_INVALID',
                    401
                );
            }

            $this->logSecurityEvent('login.mfa_succeeded', [
                'user_id' => $user->id,
                'tenant_id' => $tenantId,
                'ip' => request()->ip(),
            ]);
        }

        // ---------------------------------------------------------------------
        // 4. Issue a Sanctum bearer token only after required MFA succeeds.
        // ---------------------------------------------------------------------
        $token = $user->createToken('auth_token', ['*'])->plainTextToken;

        Event::dispatch(new Login('api', $user, $remember));

        // 04. Attribute login events to verified context, explicit tenant, then the user's default tenant.
        $this->logSecurityEvent('login.successful', [
            'user_id'    => $user->id,
            'email'      => $user->email,
            'tenant_id'  => arna_tenant_id() ?? $tenantId ?? $user->default_tenant_id,
            'remember'   => $remember,
            'ip'         => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return [
            'user'  => $user,
            'token' => $token,
        ];
    }

    /**
     * Log the current or specified user out.
     *
     * Performs three steps in order:
     *   1. Add the incoming bearer token to the cache blacklist.
     *   2. Delete every token for the user from the database.
     *   3. Reset the auth guard cache so the next request re-resolves.
     *
     * @param User|null $user
     * @param bool      $revokeTokens
     *
     * @return void
     */
    public function logout(?User $user = null, bool $revokeTokens = true): void
    {
        $user = $user ?? Auth::user();

        if (!$user instanceof User) {
            return;
        }

        // Attribute logout to the user's default tenant; logout is not tenant-selected.
        $this->logSecurityEvent('logout', [
            'user_id'    => $user->id,
            'email'      => $user->email,
            'tenant_id'  => $user->default_tenant_id,
            'ip'         => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        // Step 1: blacklist the incoming token in the cache.
        $this->blacklistCurrentToken();

        // Step 2: revoke tokens from the database.
        if ($revokeTokens) {
            $this->revokeAllTokens($user);
        } else {
            try {
                $current = $user->currentAccessToken();
                if ($current !== null && method_exists($current, 'delete')) {
                    $current->delete();
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to revoke current access token', [
                    'user_id' => $user->id,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        Event::dispatch(new Logout('api', $user));

        // Defensive: clear web session if present (no-op for stateless API).
        try {
            if (Auth::guard('web')->check()) {
                Auth::guard('web')->logout();
            }
        } catch (\Throwable $e) {
            Log::debug('Session guard logout skipped', ['error' => $e->getMessage()]);
        }

        // Step 3: reset auth guard cache for the next request.
        $this->resetAuthGuards();
    }

    /**
     * Refresh the user's authentication token.
     *
     * Blacklists the incoming token in the cache, revokes every token in the
     * database, and issues a fresh one.
     *
     * @param User $user
     *
     * @return string The new plain-text token.
     */
    public function refreshToken(User $user): string
    {
        // Step 1: blacklist the incoming token in the cache.
        $this->blacklistCurrentToken();

        // Step 2: revoke every token from the database.
        $this->revokeAllTokens($user);

        $this->logSecurityEvent('token.refresh', [
            'user_id' => $user->id,
            'email'   => $user->email,
            'ip'      => request()->ip(),
        ]);

        $token = $user->createToken('auth_token', ['*'])->plainTextToken;

        // Step 3: reset the guard cache for the next request.
        $this->resetAuthGuards();

        return $token;
    }

    /**
     * Revoke every personal access token issued to the given user.
     *
     * @param User $user
     *
     * @return int Number of tokens removed by the bulk query.
     */
    public function revokeAllTokens(User $user): int
    {
        // Delete the transient current access token if present.
        try {
            $current = $user->currentAccessToken();
            if ($current !== null && method_exists($current, 'delete')) {
                $current->delete();
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to delete current access token', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
            ]);
        }

        // Bulk delete every remaining token for this user.
        $deleted = PersonalAccessToken::query()
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getKey())
            ->delete();

        Log::debug('Revoked personal access tokens', [
            'user_id'       => $user->id,
            'deleted_count' => $deleted,
        ]);

        return $deleted;
    }
    // Registration

        /**
     * Create a user with structured bilingual names or the legacy first-space fallback.
     * Never writes a `name` column; duplicate email raises AUTH_EMAIL_TAKEN (409).
     *
     * Structured fields in $additionalData take precedence; absent fields stay null.
     * The legacy $name is split only when no structured name field is supplied.
     *
     * @param string $name Legacy name, used only without structured name fields
     * @param string $email
     * @param string $password
     * @param array<string, mixed> $additionalData
     * @param int|string|null $tenantId
     * @return User
     * @throws AuthenticationException
     */
    public function register(
        string $name,
        string $email,
        string $password,
        array $additionalData = [],
        int|string|null $tenantId = null
    ): User {
        // ---------------------------------------------------------------------
        // 1. Duplicate email guard.
        // ---------------------------------------------------------------------
        if (User::where('email', $email)->exists()) {
            throw new AuthenticationException(
                'A user with this email already exists.',
                'AUTH_EMAIL_TAKEN',
                409
            );
        }

        // ---------------------------------------------------------------------
        // 2. Resolve the six bilingual name components.
        // ---------------------------------------------------------------------
        $names = $this->resolveNameComponents($name, $additionalData);

        // 03. Create the user row without the nonexistent `name` column.
        $user = User::create([
            'first_name_en'       => $names['first_name_en'],
            'first_name_am'       => $names['first_name_am'],
            'father_name_en'      => $names['father_name_en'],
            'father_name_am'      => $names['father_name_am'],
            'grandfather_name_en' => $names['grandfather_name_en'],
            'grandfather_name_am' => $names['grandfather_name_am'],
            'email'               => $email,
            'password'            => Hash::make($password),
            'locale'              => $additionalData['locale']
                                     ?? config('arna.localization.default_locale', 'am'),
            'is_active'           => $additionalData['is_active'] ?? true,
            'default_tenant_id'   => $tenantId,
            'email_verified_at'   => $additionalData['email_verified_at'] ?? null,
        ]);

        // ---------------------------------------------------------------------
        // 4. Tenant membership.
        // ---------------------------------------------------------------------
        if ($tenantId !== null) {
            $tenant = Tenant::find($tenantId);
            if ($tenant && $tenant->is_active) {
                $user->tenants()->attach($tenantId, ['joined_at' => now()]);

                if ($user->default_tenant_id === null) {
                    $user->default_tenant_id = (int) $tenantId;
                    $user->save();
                }
            }
        }

        Event::dispatch(new Registered($user));

        $this->logSecurityEvent('registration', [
            'user_id'    => $user->id,
            'email'      => $user->email,
            'tenant_id'  => $tenantId,
            'ip'         => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        return $user;
    }
    // Password Reset

    /**
     * Send a password reset link to the given email address.
     *
     * @param string $email
     *
     * @return string
     */
    public function sendPasswordResetLink(string $email): string
    {
        $status = Password::sendResetLink(['email' => $email]);

        $this->logSecurityEvent('password.reset.requested', [
            'email'  => $email,
            'status' => $status,
            'ip'     => request()->ip(),
        ]);

        return $status;
    }

    /**
     * Reset the user's password using a valid token.
     *
     * @param array<string, mixed> $credentials
     *
     * @return string
     */
    public function resetPassword(array $credentials): string
    {
        $status = Password::reset($credentials, function (User $user, string $password) {
            $user->password = Hash::make($password);
            $user->setRememberToken(Str::random(60));
            $user->save();

            Event::dispatch(new PasswordReset($user));

            $this->logSecurityEvent('password.reset.completed', [
                'user_id' => $user->id,
                'email'   => $user->email,
                'ip'      => request()->ip(),
            ]);
        });

        return $status;
    }
    // Email Verification

    /**
     * Verify a user's email address using the provided hash.
     *
     * @param User   $user
     * @param string $hash
     *
     * @return bool
     */
    public function verifyEmail(User $user, string $hash): bool
    {
        if (!hash_equals($hash, sha1($user->getEmailForVerification()))) {
            $this->logSecurityEvent('email.verification.failed', [
                'user_id' => $user->id,
                'email'   => $user->email,
                'reason'  => 'Invalid hash',
            ]);
            return false;
        }

        if ($user->hasVerifiedEmail()) {
            $this->logSecurityEvent('email.verification.already_verified', [
                'user_id' => $user->id,
                'email'   => $user->email,
            ]);
            return true;
        }

        $user->markEmailAsVerified();

        $this->logSecurityEvent('email.verification.successful', [
            'user_id' => $user->id,
            'email'   => $user->email,
        ]);

        return true;
    }

    /**
     * Resend the email verification notification to the user.
     *
     * @param User $user
     *
     * @return bool
     */
    public function resendVerificationEmail(User $user): bool
    {
        if ($user->hasVerifiedEmail()) {
            $this->logSecurityEvent('email.verification.resend.failed', [
                'user_id' => $user->id,
                'email'   => $user->email,
                'reason'  => 'Email already verified',
            ]);
            return false;
        }

        $user->sendEmailVerificationNotification();

        $this->logSecurityEvent('email.verification.resend.successful', [
            'user_id' => $user->id,
            'email'   => $user->email,
        ]);

        return true;
    }
    // Current User & Authentication State

    /**
     * Get the currently authenticated user.
     *
     * @return User|null
     */
    public function getCurrentUser(): ?User
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user;
    }

    /**
     * Check if the current request has an authenticated user.
     *
     * @return bool
     */
    public function isAuthenticated(): bool
    {
        return Auth::check();
    }
    // Private helpers

        /**
     * Resolve six bilingual name fields from structured data or the legacy name.
     * Structured values win; otherwise split once into first and father names.
     *
     * @param string $name
     * @param array<string, mixed> $additionalData
     * @return array{
     *     first_name_en: string|null,
     *     first_name_am: string|null,
     *     father_name_en: string|null,
     *     father_name_am: string|null,
     *     grandfather_name_en: string|null,
     *     grandfather_name_am: string|null,
     * }
     */
    private function resolveNameComponents(string $name, array $additionalData): array
    {
        // ---------------------------------------------------------------------
        // Priority 1 — structured fields from $additionalData.
        // ---------------------------------------------------------------------
        $structured = [
            'first_name_en'       => $additionalData['first_name_en']       ?? null,
            'first_name_am'       => $additionalData['first_name_am']       ?? null,
            'father_name_en'      => $additionalData['father_name_en']      ?? null,
            'father_name_am'      => $additionalData['father_name_am']      ?? null,
            'grandfather_name_en' => $additionalData['grandfather_name_en'] ?? null,
            'grandfather_name_am' => $additionalData['grandfather_name_am'] ?? null,
        ];

        // If any structured field was supplied, trust the caller's intent and
        // return the set as-is (including its nulls).
        if (array_filter($structured, static fn ($v) => $v !== null && $v !== '')) {
            return $structured;
        }

        // ---------------------------------------------------------------------
        // Priority 2 — legacy single-string name, split at the first space.
        // ---------------------------------------------------------------------
        $trimmed = trim($name);

        if ($trimmed === '') {
            return $structured; // all null
        }

        $spacePos = strpos($trimmed, ' ');

        if ($spacePos === false) {
            // No whitespace: the whole string is the first name.
            return [
                'first_name_en'       => $trimmed,
                'first_name_am'       => null,
                'father_name_en'      => null,
                'father_name_am'      => null,
                'grandfather_name_en' => null,
                'grandfather_name_am' => null,
            ];
        }

        $first = substr($trimmed, 0, $spacePos);
        $rest  = trim(substr($trimmed, $spacePos + 1));

        return [
            'first_name_en'       => $first !== '' ? $first : null,
            'first_name_am'       => null,
            'father_name_en'      => $rest !== '' ? $rest : null,
            'father_name_am'      => null,
            'grandfather_name_en' => null,
            'grandfather_name_am' => null,
        ];
    }

    /**
     * Add the incoming bearer token to the cache blacklist.
     *
     * The token is keyed by `revoked_token:{sha256(full_bearer)}`. The full
     * bearer value (i.e., `{id}|{plainText}`) is used because that is what
     * the client sends and what the test harness expects.
     *
     * @return void
     */
    private function blacklistCurrentToken(): void
    {
        $bearer = request()->bearerToken();

        if (!is_string($bearer) || $bearer === '') {
            return;
        }

        $hash = hash('sha256', $bearer);
        $cacheKey = self::REVOKED_TOKEN_CACHE_PREFIX . $hash;
        $ttl = $this->resolveBlacklistTtl();

        try {
            Cache::put($cacheKey, true, $ttl);

            Log::debug('Incoming bearer token blacklisted', [
                'hash_prefix' => substr($hash, 0, 8),
                'ttl_seconds' => $ttl,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to blacklist bearer token', [
                'hash_prefix' => substr($hash, 0, 8),
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * Resolve the TTL for the blacklist entry.
     *
     * If Sanctum's `expiration` config is set (in minutes), we mirror that
     * so the blacklist entry lives exactly as long as the token would have.
     * If not set, we use a conservative 30-day default.
     *
     * @return int TTL in seconds.
     */
    private function resolveBlacklistTtl(): int
    {
        $expirationMinutes = config('sanctum.expiration');

        if (is_numeric($expirationMinutes) && (int) $expirationMinutes > 0) {
            return (int) $expirationMinutes * 60;
        }

        return self::DEFAULT_BLACKLIST_TTL;
    }

    /**
     * Clear the cached auth guards so the next request in the same process
     * re-resolves the user from scratch.
     *
     * @return void
     */
    private function resetAuthGuards(): void
    {
        try {
            app('auth')->forgetGuards();
        } catch (\Throwable $e) {
            Log::debug('Failed to reset auth guards', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Log a security event using the injected security service.
     *
     * @param string               $eventType
     * @param array<string, mixed> $data
     *
     * @return void
     */
    private function logSecurityEvent(string $eventType, array $data): void
    {
        if ($this->securityEventService !== null) {
            $this->securityEventService->log($eventType, $data);
        } else {
            Log::debug('Security event not logged: SecurityEventService missing', [
                'event_type' => $eventType,
                'data'       => $data,
            ]);
        }
    }
}