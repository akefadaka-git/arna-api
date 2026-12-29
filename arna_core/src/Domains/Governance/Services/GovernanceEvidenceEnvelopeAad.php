<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Services;

use InvalidArgumentException;

/**
 * Builds stable, non-secret AES-GCM associated data for an evidence object.
 *
 * The result binds ciphertext to its tenant, evidence item, and format profile.
 * It contains identifiers only; callers must not add personal or source data.
 */
final class GovernanceEvidenceEnvelopeAad
{
    private const DOMAIN_TAG = 'arna:election:evidence-aad:v1';

    public function build(int $tenantId, int $evidenceItemId, string $formatVersion = 'arna-evidence-aad-v1'): string
    {
        if ($tenantId < 1 || $evidenceItemId < 1) {
            throw new InvalidArgumentException('Evidence AAD identifiers must be positive integers.');
        }

        if (preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $formatVersion) !== 1) {
            throw new InvalidArgumentException('Evidence AAD format version is invalid.');
        }

        $components = [(string) $tenantId, (string) $evidenceItemId, $formatVersion];
        $message = self::DOMAIN_TAG;

        foreach ($components as $component) {
            $message .= pack('N', strlen($component)) . $component;
        }

        return $message;
    }
}
