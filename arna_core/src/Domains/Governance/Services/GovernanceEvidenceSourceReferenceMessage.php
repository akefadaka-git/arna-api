<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Services;

use InvalidArgumentException;

/**
 * Builds the versioned, unambiguous message for an A3.6 source-reference HMAC.
 *
 * This class deliberately does not calculate HMACs or access key material.
 * The returned bytes contain the sensitive source reference and must remain
 * transient: callers must never log, persist, or expose them.
 */
final class GovernanceEvidenceSourceReferenceMessage
{
    private const DOMAIN_TAG = 'arna:election:evidence-source-ref:v1';
    private const MAX_COMPONENT_LENGTH = 0xFFFFFFFF;

    public function frame(int $tenantId, string $sourceSystemCode, string $reference): string
    {
        if ($tenantId < 1) {
            throw new InvalidArgumentException('Tenant identifier must be a positive integer.');
        }

        if (preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $sourceSystemCode) !== 1) {
            throw new InvalidArgumentException('Source-system code must use the documented ASCII code format.');
        }

        if ($reference === '' || preg_match('//u', $reference) !== 1) {
            throw new InvalidArgumentException('Source reference must be non-empty valid UTF-8.');
        }

        $tenant = (string) $tenantId;
        $this->assertLength($tenant);
        $this->assertLength($sourceSystemCode);
        $this->assertLength($reference);

        return self::DOMAIN_TAG
            . $this->lengthPrefix($tenant) . $tenant
            . $this->lengthPrefix($sourceSystemCode) . $sourceSystemCode
            . $this->lengthPrefix($reference) . $reference;
    }

    private function lengthPrefix(string $value): string
    {
        return pack('N', strlen($value));
    }

    private function assertLength(string $value): void
    {
        if (strlen($value) > self::MAX_COMPONENT_LENGTH) {
            throw new InvalidArgumentException('Source-reference message component exceeds the unsigned 32-bit framing limit.');
        }
    }
}
