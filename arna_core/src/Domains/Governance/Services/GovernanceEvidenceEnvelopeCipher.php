<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Services;

use InvalidArgumentException;
use RuntimeException;

/**
 * Vault-independent AES-256-GCM envelope primitive.
 *
 * The caller supplies a transient 32-byte DEK and non-secret AAD. This class
 * never provisions, stores, wraps, logs, or retains key material. Production
 * key custody and DEK wrapping remain the responsibility of the approved
 * Vault Transit integration, which is intentionally not implemented here.
 */
final class GovernanceEvidenceEnvelopeCipher
{
    private const CIPHER = 'aes-256-gcm';
    private const KEY_BYTES = 32;
    private const NONCE_BYTES = 12;
    private const TAG_BYTES = 16;

    /**
     * @return array{ciphertext: string, nonce: string, tag: string, algorithm: string}
     */
    public function encrypt(string $plaintext, string $dataKey, string $aad): array
    {
        $this->assertKey($dataKey);
        $this->assertAad($aad);

        if (!function_exists('openssl_encrypt') || openssl_cipher_iv_length(self::CIPHER) !== self::NONCE_BYTES) {
            throw new RuntimeException('Required AES-256-GCM cryptographic support is unavailable.');
        }

        $nonce = random_bytes(self::NONCE_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $dataKey,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $aad,
            self::TAG_BYTES,
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
            throw new RuntimeException('Evidence encryption failed.');
        }

        return [
            'ciphertext' => $ciphertext,
            'nonce' => $nonce,
            'tag' => $tag,
            'algorithm' => 'AES-256-GCM',
        ];
    }

    public function decrypt(string $ciphertext, string $dataKey, string $nonce, string $tag, string $aad): string
    {
        $this->assertKey($dataKey);
        $this->assertAad($aad);

        if (strlen($nonce) !== self::NONCE_BYTES) {
            throw new InvalidArgumentException('Evidence encryption nonce must be exactly 96 bits.');
        }

        if (strlen($tag) !== self::TAG_BYTES) {
            throw new InvalidArgumentException('Evidence authentication tag must be exactly 128 bits.');
        }

        if (!function_exists('openssl_decrypt') || openssl_cipher_iv_length(self::CIPHER) !== self::NONCE_BYTES) {
            throw new RuntimeException('Required AES-256-GCM cryptographic support is unavailable.');
        }

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $dataKey,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $aad,
        );

        if ($plaintext === false) {
            throw new RuntimeException('Evidence authentication or decryption failed.');
        }

        return $plaintext;
    }

    private function assertKey(string $dataKey): void
    {
        if (strlen($dataKey) !== self::KEY_BYTES) {
            throw new InvalidArgumentException('Evidence data key must be exactly 256 bits.');
        }
    }

    private function assertAad(string $aad): void
    {
        if ($aad === '') {
            throw new InvalidArgumentException('Evidence authenticated associated data is required.');
        }
    }
}
