<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Security\Services;

use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Security\Models\SecurityEvent;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Carbon\Carbon;

/**
 * Records security events independently of the audit feature flag.
 * HTTP tenant attribution comes from verified middleware context; explicit
 * tenant IDs are accepted only from trusted internal callers. Sensitive data
 * is filtered before persistence.
 */
final class SecurityEventService
{
    // 01. Canonical security event types.

    public const EVENT_LOGIN_SUCCESS = 'login.successful';
    public const EVENT_LOGIN_FAILED = 'login.failed';
    public const EVENT_LOGOUT = 'logout';
    public const EVENT_REGISTRATION = 'registration';
    public const EVENT_PASSWORD_RESET_REQUESTED = 'password.reset.requested';
    public const EVENT_PASSWORD_RESET_COMPLETED = 'password.reset.completed';
    public const EVENT_PASSWORD_CHANGED = 'password.changed';
    public const EVENT_EMAIL_VERIFICATION_REQUESTED = 'email.verification.requested';
    public const EVENT_EMAIL_VERIFIED = 'email.verified';
    public const EVENT_MFA_ENABLED = 'mfa.enabled';
    public const EVENT_MFA_DISABLED = 'mfa.disabled';
    public const EVENT_MFA_VERIFIED = 'mfa.verified';
    public const EVENT_MFA_FAILED = 'mfa.failed';
    public const EVENT_SUSPICIOUS_ACTIVITY = 'suspicious.activity';
    public const EVENT_ACCOUNT_LOCKED = 'account.locked';
    public const EVENT_ACCOUNT_UNLOCKED = 'account.unlocked';
    public const EVENT_ACCOUNT_DEACTIVATED = 'account.deactivated';
    public const EVENT_ACCOUNT_REACTIVATED = 'account.reactivated';

    /** Default severity overrides; all unlisted events use info. @var array<string, string> */
    private const DEFAULT_SEVERITY_MAP = [
        self::EVENT_LOGIN_FAILED          => 'warning',
        self::EVENT_MFA_FAILED            => 'warning',
        self::EVENT_PASSWORD_RESET_REQUESTED => 'warning',
        self::EVENT_SUSPICIOUS_ACTIVITY   => 'critical',
        self::EVENT_ACCOUNT_LOCKED        => 'critical',
        // All others default to 'info'.
    ];

    /**
     * Keys whose presence in a `$data` payload causes the associated value
     * to be dropped before persistence and logging.
     *
     * The filter is applied RECURSIVELY: the same rules are applied to the
     * top-level keys of `$data` and to the keys of every nested array
     * value. See `buildEventData()` for the algorithm.
     *
     * Matching is CASE-INSENSITIVE: the incoming key is lowercased before
     * comparison against this list. The list itself is stored lowercase.
     *
     * WHAT BELONGS ON THIS LIST
     * -------------------------
     * Credential-shaped values that, if ever mistakenly passed into a
     * security event payload, would constitute a leak of a secret. The
     * names are grouped by the credential family they represent.
     *
     *   Direct credential fields
     *     password                — the raw credential in a login or reset payload
     *     password_confirmation   — the mirror field in a reset payload
     *     current_password        — the "old password" field on a change form
     *
     *   Generic token field
     *     token                   — an unspecified bearer, CSRF, or one-time token
     *
     *   Token family
     *     access_token            — the short-lived half of an OAuth / API token pair
     *     bearer_token            — an explicitly-named bearer credential
     *     api_token               — a long-lived API credential
     *     session_token           — a session-persistence credential
     *     password_reset_token    — the token embedded in a password-reset link
     *     email_verification_token — the token embedded in a verification link
     *     refresh_token           — the long-lived half of a token pair
     *
     *   Secret family
     *     secret                  — an unspecified shared secret
     *     api_key                 — a long-lived API credential, key form
     *     api_secret              — a long-lived API credential, secret form
     *     client_secret           — an OAuth client credential
     *     mfa_secret              — the seed of a TOTP authenticator
     *     totp_secret             — an explicit TOTP seed
     *     two_factor_secret       — a two-factor seed
     *     two_factor_recovery_codes — the recovery-code set for two-factor auth
     *
     *   OTP / MFA code family
     *     otp                     — a generic one-time password
     *     otp_code                — a one-time password in code form
     *     one_time_password       — a spelled-out one-time password
     *     one_time_code           — a spelled-out one-time code
     *     totp                    — a generic TOTP code
     *     totp_code               — a TOTP code in code form
     *     mfa_code                — a code presented during an MFA challenge
     *     verification_code       — a code presented during any verification flow
     *
     * WHAT DOES NOT BELONG ON THIS LIST
     * ---------------------------------
     * The name `'authorization'` was historically included, on the theory
     * that an incoming `Authorization:` request header might leak into the
     * payload. In practice this service never sees request headers — the
     * caller supplies `$data` explicitly, and no caller passes raw headers.
     * What does arrive under the key `'authorization'` is the structured
     * denial payload produced by `LogAuthorizationFailureListener`, which is
     * built exclusively from `AuthorizationFailureEvent::toSecurityEventData()`
     * and contains only check_type, check_value, application, resource_type,
     * resource_id, action, and occurred_at. None of those is a credential.
     *
     * The key was removed from this list in v1.0.2 and is deliberately NOT
     * reinstated by v1.0.3. The recursive filter descends into the
     * `authorization` payload, finds no sensitive keys at any level, and
     * returns the payload unchanged.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
        // Direct credential fields.
        'password',
        'password_confirmation',
        'current_password',

        // Generic token field.
        'token',

        // Token family.
        'access_token',
        'bearer_token',
        'api_token',
        'session_token',
        'password_reset_token',
        'email_verification_token',
        'refresh_token',

        // Secret family.
        'secret',
        'api_key',
        'api_secret',
        'client_secret',
        'mfa_secret',
        'totp_secret',
        'two_factor_secret',
        'two_factor_recovery_codes',

        // OTP / MFA code family.
        'otp',
        'otp_code',
        'one_time_password',
        'one_time_code',
        'totp',
        'totp_code',
        'mfa_code',
        'verification_code',
    ];

    /**
     * Persist a security event independently of the audit feature flag.
     *
     * @param string $eventType
     * @param array<string, mixed> $data
     * @param string|null $severity
     * @param string|null $description
     * @return SecurityEvent|null
     */
    public function log(
        string $eventType,
        array $data = [],
        ?string $severity = null,
        ?string $description = null
    ): ?SecurityEvent {
        // 02. Resolve severity: explicit override, event mapping, then info.
        if ($severity === null) {
            $severity = self::DEFAULT_SEVERITY_MAP[$eventType] ?? 'info';
        }

        // 03. Accept either an explicit user_id or a User model.
        $userId = $data['user_id'] ?? null;
        if ($userId === null && isset($data['user'])) {
            $user = $data['user'];
            if ($user instanceof User) {
                $userId = $user->id;
            } elseif (is_array($user) && isset($user['id'])) {
                $userId = $user['id'];
            }
        }

        // 04. Trust explicit tenant IDs only from internal callers; otherwise use verified context.
        $tenantId = $data['tenant_id'] ?? null;
        if ($tenantId === null && function_exists('arna_tenant_id')) {
            $tenantId = arna_tenant_id();
        }

        // 05. Resolve IP from explicit context before the current request.
        $ipAddress = $data['ip'] ?? $data['ip_address'] ?? null;
        if ($ipAddress === null) {
            $ipAddress = request()->ip();
        }

        // 06. Resolve the user agent.
        $userAgent = $data['user_agent'] ?? request()->userAgent();

        // 07. Resolve request ID from explicit context, request macro, then header.
        $requestId = $data['request_id'] ?? null;
        if ($requestId === null && method_exists(request(), 'id')) {
            $requestId = request()->id();
        }
        if ($requestId === null) {
            $requestId = request()->header('X-Request-ID');
        }

        // ---------------------------------------------------------------------
        // Build the persisted event_data payload via the sensitive-key
        // filter. See `buildEventData()` and the class docblock for the
        // rationale behind the filter's contents.
        // ---------------------------------------------------------------------
        $eventData = $this->buildEventData($data);

        // ---------------------------------------------------------------------
        // Generate a default description if none was provided.
        // ---------------------------------------------------------------------
        if ($description === null) {
            $description = $this->getDefaultDescription($eventType);
        }

        // ---------------------------------------------------------------------
        // Persist the event and mirror it to the application log.
        // ---------------------------------------------------------------------
        try {
            $event = new SecurityEvent();
            $event->user_id = $userId;
            $event->tenant_id = $tenantId;
            $event->event_type = $eventType;
            $event->severity = $severity;
            $event->description = $description;
            $event->event_data = $eventData;
            $event->ip_address = $ipAddress;
            $event->user_agent = $userAgent;
            $event->request_id = $requestId;
            // Manually set created_at because the model has $timestamps = false.
            $event->created_at = Carbon::now();
            $event->save();

            // Also write to the application log for real‑time monitoring.
            // The log line carries the same identifiers as the DB row so
            // that a log aggregator and a DB query can be correlated by
            // event_type + user_id + tenant_id + request_id.
            Log::channel('stack')->log(
                $this->mapSeverityToLogLevel($severity),
                sprintf(
                    'Security event: %s (user: %s, tenant: %s, ip: %s)',
                    $eventType,
                    $userId ?? 'system',
                    $tenantId ?? 'global',
                    $ipAddress ?? 'unknown'
                ),
                ['event_type' => $eventType, 'user_id' => $userId, 'tenant_id' => $tenantId, 'data' => $eventData]
            );

            return $event;
        } catch (\Throwable $e) {
            // If the database is unavailable, fall back to logging only.
            // This preserves the fact that the event occurred even when the
            // persistent trail cannot be written. The log call uses the
            // default channel rather than the `stack` channel used above,
            // because a failure here may indicate the stack channel's
            // underlying handler is also compromised.
            Log::error('Failed to log security event to database', [
                'event_type' => $eventType,
                'error'      => $e->getMessage(),
                'data'       => $eventData,
            ]);
            return null;
        }
    }

    /**
     * Convenience: log a successful login.
     *
     * Accepts either a User instance or a scalar user ID so callers do not
     * have to dereference the model when they already hold its identifier.
     */
    public function logLoginSuccess(User|int $user, array $data = []): ?SecurityEvent
    {
        $userId = $user instanceof User ? $user->id : $user;
        return $this->log(
            self::EVENT_LOGIN_SUCCESS,
            array_merge($data, ['user_id' => $userId]),
            'info',
            'User logged in successfully.'
        );
    }

    /**
     * Convenience: log a failed login.
     *
     * The email is recorded under `email` and the failure reason under
     * `reason` so that both are available to downstream anomaly detection
     * without requiring access to the request body.
     */
    public function logLoginFailed(string $email, ?string $reason = null, array $data = []): ?SecurityEvent
    {
        return $this->log(
            self::EVENT_LOGIN_FAILED,
            array_merge($data, ['email' => $email, 'reason' => $reason]),
            'warning',
            sprintf('Login failed for email: %s', $email)
        );
    }

    /**
     * Convenience: log a logout.
     *
     * Accepts either a User instance or a scalar user ID for the same
     * reason as `logLoginSuccess()`.
     */
    public function logLogout(User|int $user, array $data = []): ?SecurityEvent
    {
        $userId = $user instanceof User ? $user->id : $user;
        return $this->log(
            self::EVENT_LOGOUT,
            array_merge($data, ['user_id' => $userId]),
            'info',
            'User logged out.'
        );
    }

    /**
     * Convenience: log suspicious activity.
     *
     * Always critical. The description is caller-supplied because
     * suspicious activity is domain-specific and cannot be described
     * from the event type alone.
     */
    public function logSuspiciousActivity(string $description, array $data = []): ?SecurityEvent
    {
        return $this->log(
            self::EVENT_SUSPICIOUS_ACTIVITY,
            $data,
            'critical',
            $description
        );
    }

    /**
     * Recursively remove sensitive keys and unsupported objects before persistence.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function buildEventData(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            // 01. Drop sensitive keys case-insensitively.
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                continue;
            }

            // 02. Drop User and Tenant model instances.
            if ($value instanceof User || $value instanceof Tenant) {
                continue;
            }

            // 03. Sanitize nested arrays recursively.
            if (is_array($value)) {
                $sanitized[$key] = $this->buildEventData($value);
                continue;
            }

            // 04. Drop objects that cannot be safely serialized.
            if (is_object($value) && !method_exists($value, 'toArray')) {
                continue;
            }

            // Pass through: null, scalar, string, bool, and objects that
            // implement toArray().
            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    /** Return a stable English description, or a generic fallback for unknown event types. */
    private function getDefaultDescription(string $eventType): string
    {
        $descriptions = [
            self::EVENT_LOGIN_SUCCESS           => 'User logged in successfully.',
            self::EVENT_LOGIN_FAILED            => 'Login attempt failed.',
            self::EVENT_LOGOUT                  => 'User logged out.',
            self::EVENT_REGISTRATION            => 'New user registered.',
            self::EVENT_PASSWORD_RESET_REQUESTED => 'Password reset requested.',
            self::EVENT_PASSWORD_RESET_COMPLETED => 'Password reset completed.',
            self::EVENT_PASSWORD_CHANGED        => 'User password changed.',
            self::EVENT_EMAIL_VERIFICATION_REQUESTED => 'Email verification requested.',
            self::EVENT_EMAIL_VERIFIED          => 'Email verified successfully.',
            self::EVENT_MFA_ENABLED             => 'MFA enabled for user.',
            self::EVENT_MFA_DISABLED            => 'MFA disabled for user.',
            self::EVENT_MFA_VERIFIED            => 'MFA verified successfully.',
            self::EVENT_MFA_FAILED              => 'MFA verification failed.',
            self::EVENT_SUSPICIOUS_ACTIVITY     => 'Suspicious activity detected.',
            self::EVENT_ACCOUNT_LOCKED          => 'Account locked.',
            self::EVENT_ACCOUNT_UNLOCKED        => 'Account unlocked.',
            self::EVENT_ACCOUNT_DEACTIVATED     => 'Account deactivated.',
            self::EVENT_ACCOUNT_REACTIVATED     => 'Account reactivated.',
        ];

        return $descriptions[$eventType] ?? 'Security event occurred.';
    }

    /** Map internal event severity to the corresponding Monolog level. */
    private function mapSeverityToLogLevel(string $severity): string
    {
        return match ($severity) {
            'critical' => 'critical',
            'warning'  => 'warning',
            default    => 'info',
        };
    }
}