<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Auth\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Failed-login event emitted before AuthenticationService denies authentication.
 * Carries primitive audit context only; passwords, User models, and request objects are excluded.
 * Email and attempted tenant remain available for correlation; SecurityEventService writes the security record.
 */
final class FailedLogin
{
    use Dispatchable;

    /**
     * The email address that was attempted.
     *
     * Always populated. This is the primary identifier used to correlate
     * failed-login attempts across audit entries.
     *
     * @var string
     */
    public readonly string $email;

    /**
     * The reason code for the failure.
     *
     * Machine-readable. See the class docblock for the suggested values.
     * Consumers should treat unrecognised values conservatively.
     *
     * @var string
     */
    public readonly string $reason;

    /**
     * The guard that handled the attempt.
     *
     * Always 'api' in ARNA — the platform is stateless and uses Sanctum
     * bearer tokens exclusively. Included for forward-compatibility with
     * any future secondary guard (e.g. an administrative web guard).
     *
     * @var string
     */
    public readonly string $guard;

    /**
     * The resolved user ID, if the email matched a real account.
     *
     * Null when the email did not resolve to any user (the common case).
     * Populated when the email matched an inactive account or a user who
     * failed tenant membership — situations where the failure mode is
     * still "login denied", but the identity is known to the system.
     *
     * @var int|null
     */
    public readonly ?int $userId;

    /**
     * The tenant context that the caller was attempting to authenticate
     * against, if any.
     *
     * Null when the caller did not specify a tenant.
     *
     * @var int|null
     */
    public readonly ?int $tenantId;

    /**
     * Create a new failed-login event instance.
     *
     * @param string   $email    The attempted email address.
     * @param string   $reason   Machine-readable reason code.
     * @param string   $guard    The guard name. Defaults to 'api'.
     * @param int|null $userId   The resolved user ID, if known.
     * @param int|null $tenantId The attempted tenant context, if any.
     */
    public function __construct(
        string $email,
        string $reason = 'invalid_credentials',
        string $guard = 'api',
        ?int $userId = null,
        ?int $tenantId = null,
    ) {
        $this->email    = $email;
        $this->reason   = $reason;
        $this->guard    = $guard;
        $this->userId   = $userId;
        $this->tenantId = $tenantId;
    }
}