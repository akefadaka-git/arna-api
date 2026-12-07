<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Exceptions;

use Throwable;

/**
 * TenantException
 *
 * Represents tenant resolution, isolation, and membership failures.
 *
 * @package MaaleArna\Arna\Core\Exceptions
 */
final class TenantException extends CoreException
{
    public const ERROR_TENANT_NOT_FOUND = 'TENANT_NOT_FOUND';
    public const ERROR_TENANT_REQUIRED = 'TENANT_REQUIRED';
    public const ERROR_TENANT_MISMATCH = 'TENANT_MISMATCH';
    public const ERROR_TENANT_INACTIVE = 'TENANT_INACTIVE';
    public const ERROR_TENANT_ISOLATION = 'TENANT_ISOLATION_VIOLATION';
    public const ERROR_TENANT_ACCESS_DENIED = 'TENANT_ACCESS_DENIED';
    public const ERROR_TENANT_CONTEXT_UNAVAILABLE = 'TENANT_CONTEXT_UNAVAILABLE';

    public function __construct(
        string $message = 'Tenant error occurred.',
        string $errorCode = 'TENANT_ERROR',
        int $httpStatusCode = 400,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        // CoreException's second constructor argument is an integer exception
        // code, not the public ARNA error identifier. Preserve both correctly.
        parent::__construct($message, $code, $previous);
        $this->setErrorCode($errorCode);
        $this->setHttpStatusCode($httpStatusCode);
    }

    public static function notFound(string $tenantId): self
    {
        return new self(
            sprintf('Tenant "%s" not found or inactive.', $tenantId),
            self::ERROR_TENANT_NOT_FOUND,
            404,
        );
    }

    public static function required(): self
    {
        return new self(
            'Tenant context is required for this request.',
            self::ERROR_TENANT_REQUIRED,
            400,
        );
    }

    public static function mismatch(string $expected, string $actual): self
    {
        return new self(
            sprintf('Tenant mismatch: expected "%s" but got "%s".', $expected, $actual),
            self::ERROR_TENANT_MISMATCH,
            403,
        );
    }

    public static function isolationViolation(string $context = ''): self
    {
        $message = 'Tenant isolation violation detected.';
        if ($context !== '') {
            $message .= ' ' . $context;
        }

        return new self($message, self::ERROR_TENANT_ISOLATION, 403);
    }

    public static function accessDenied(string $reason = ''): self
    {
        $message = 'Access denied for this tenant.';
        if ($reason !== '') {
            $message .= ' ' . $reason;
        }

        $exception = new self($message, self::ERROR_TENANT_ACCESS_DENIED, 403);

        if ($reason !== '') {
            $exception->addContext('reason', $reason);
        }

        return $exception;
    }
}
