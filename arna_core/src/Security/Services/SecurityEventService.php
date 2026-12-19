<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Security\Services;

use Illuminate\Support\Facades\Log;
use MaaleArna\Arna\Core\Security\Models\SecurityEvent;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Carbon\Carbon;

/** Persist security events independently of the audit flag, using trusted tenant context and filtered payloads. */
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
     * Sensitive keys are removed recursively and case-insensitively before logging or persistence.
     * Keep credential, token, MFA, private-key, and secret fields in this deny-list.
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
     * Persist security events regardless of the non-security audit feature flag.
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

        // 08. Filter sensitive values before persisting event_data.
        $eventData = $this->buildEventData($data);

        // 09. Resolve the event description.
        if ($description === null) {
            $description = $this->getDefaultDescription($eventType);
        }

        // 10. Persist and mirror the event to the application log.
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

            // Mirror event identifiers to the application log for correlation.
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
            // Preserve a log record if database persistence fails.
            Log::error('Failed to log security event to database', [
                'event_type' => $eventType,
                'error'      => $e->getMessage(),
                'data'       => $eventData,
            ]);
            return null;
        }
    }

    /** Record a successful login for a User model or scalar ID. */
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

    /** Record a failed login with its attempted email and reason code. */
    public function logLoginFailed(string $email, ?string $reason = null, array $data = []): ?SecurityEvent
    {
        return $this->log(
            self::EVENT_LOGIN_FAILED,
            array_merge($data, ['email' => $email, 'reason' => $reason]),
            'warning',
            sprintf('Login failed for email: %s', $email)
        );
    }

    /** Record a logout for a User model or scalar ID. */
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

    /** Record suspicious activity at critical severity with a caller-supplied description. */
    public function logSuspiciousActivity(string $description, array $data = []): ?SecurityEvent
    {
        return $this->log(
            self::EVENT_SUSPICIOUS_ACTIVITY,
            $data,
            'critical',
            $description
        );
    }

    /** Recursively filter sensitive keys and unsupported objects before persistence. */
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