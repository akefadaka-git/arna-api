<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Tests\\Unit;

use MaaleArna\\Arna\\Core\\Domains\\Governance\\Services\\GovernanceEvidenceEnvelopeAad;
use MaaleArna\\Arna\\Core\\Domains\\Governance\\Services\\GovernanceEvidenceEnvelopeCipher;
use InvalidArgumentException;
use PHPUnit\\Framework\\TestCase;
use RuntimeException;

final class GovernanceEvidenceEnvelopeCipherTest extends TestCase
{
    private const TEST_ONLY_DATA_KEY = 'ARNA-A3.6-TEST-ONLY-DEK-00000001';

    private GovernanceEvidenceEnvelopeAad $aad;
    private GovernanceEvidenceEnvelopeCipher $cipher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->aad = new GovernanceEvidenceEnvelopeAad();
        $this->cipher = new GovernanceEvidenceEnvelopeCipher();
    }

    public function test_aad_is_deterministic_and_binds_tenant_item_and_format_version(): void
    {
        $base = $this->aad->build(7, 42);
        self::assertSame($base, $this->aad->build(7, 42));
        self::assertNotSame($base, $this->aad->build(8, 42));
        self::assertNotSame($base, $this->aad->build(7, 43));
        self::assertNotSame($base, $this->aad->build(7, 42, 'arna-evidence-aad-v2'));
    }

    public function test_aad_rejects_non_positive_identifiers_and_invalid_version(): void
    {
        foreach ([[0, 42, 'arna-evidence-aad-v1'], [7, 0, 'arna-evidence-aad-v1'], [7, 42, 'bad version']] as [$tenant, $item, $version]) {
            try {
                $this->aad->build($tenant, $item, $version);
                self::fail('Invalid AAD inputs must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_encrypt_decrypt_round_trip_preserves_exact_binary_bytes(): void
    {
        $plaintext = "\x00ARNA evidence\xFF\nማሌ";
        $aad = $this->aad->build(7, 42);
        $envelope = $this->cipher->encrypt($plaintext, self::TEST_ONLY_DATA_KEY, $aad);

        self::assertSame('AES-256-GCM', $envelope['algorithm']);
        self::assertSame(12, strlen($envelope['nonce']));
        self::assertSame(16, strlen($envelope['tag']));
        self::assertNotSame($plaintext, $envelope['ciphertext']);
        self::assertSame(
            $plaintext,
            $this->cipher->decrypt($envelope['ciphertext'], self::TEST_ONLY_DATA_KEY, $envelope['nonce'], $envelope['tag'], $aad),
        );
    }

    public function test_each_encryption_uses_a_fresh_96_bit_nonce(): void
    {
        $aad = $this->aad->build(7, 42);
        $first = $this->cipher->encrypt('same payload', self::TEST_ONLY_DATA_KEY, $aad);
        $second = $this->cipher->encrypt('same payload', self::TEST_ONLY_DATA_KEY, $aad);

        self::assertSame(12, strlen($first['nonce']));
        self::assertSame(12, strlen($second['nonce']));
        self::assertNotSame($first['nonce'], $second['nonce']);
        self::assertNotSame($first['ciphertext'], $second['ciphertext']);
    }

    public function test_ciphertext_tampering_fails_authentication_without_plaintext(): void
    {
        $aad = $this->aad->build(7, 42);
        $envelope = $this->cipher->encrypt('sensitive bytes', self::TEST_ONLY_DATA_KEY, $aad);
        $tampered = $envelope['ciphertext'];
        $tampered[0] = chr(ord($tampered[0]) ^ 1);

        $this->expectException(RuntimeException::class);
        $this->cipher->decrypt($tampered, self::TEST_ONLY_DATA_KEY, $envelope['nonce'], $envelope['tag'], $aad);
    }

    public function test_authentication_tag_tampering_fails_closed(): void
    {
        $aad = $this->aad->build(7, 42);
        $envelope = $this->cipher->encrypt('sensitive bytes', self::TEST_ONLY_DATA_KEY, $aad);
        $tag = $envelope['tag'];
        $tag[0] = chr(ord($tag[0]) ^ 1);

        $this->expectException(RuntimeException::class);
        $this->cipher->decrypt($envelope['ciphertext'], self::TEST_ONLY_DATA_KEY, $envelope['nonce'], $tag, $aad);
    }

    public function test_wrong_aad_or_tenant_binding_fails_authentication(): void
    {
        $aad = $this->aad->build(7, 42);
        $envelope = $this->cipher->encrypt('sensitive bytes', self::TEST_ONLY_DATA_KEY, $aad);

        $this->expectException(RuntimeException::class);
        $this->cipher->decrypt($envelope['ciphertext'], self::TEST_ONLY_DATA_KEY, $envelope['nonce'], $envelope['tag'], $this->aad->build(8, 42));
    }

    public function test_wrong_data_key_fails_authentication(): void
    {
        $aad = $this->aad->build(7, 42);
        $envelope = $this->cipher->encrypt('sensitive bytes', self::TEST_ONLY_DATA_KEY, $aad);

        $this->expectException(RuntimeException::class);
        $this->cipher->decrypt($envelope['ciphertext'], str_repeat('x', 32), $envelope['nonce'], $envelope['tag'], $aad);
    }

    public function test_invalid_key_nonce_tag_and_empty_aad_are_rejected(): void
    {
        $aad = $this->aad->build(7, 42);
        $envelope = $this->cipher->encrypt('sensitive bytes', self::TEST_ONLY_DATA_KEY, $aad);

        $this->expectException(InvalidArgumentException::class);
        $this->cipher->encrypt('payload', 'short-key', $aad);
    }

    public function test_invalid_nonce_is_rejected_before_decryption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->cipher->decrypt('ciphertext', self::TEST_ONLY_DATA_KEY, 'short', str_repeat('t', 16), $this->aad->build(7, 42));
    }

    public function test_invalid_tag_is_rejected_before_decryption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->cipher->decrypt('ciphertext', self::TEST_ONLY_DATA_KEY, str_repeat('n', 12), 'short', $this->aad->build(7, 42));
    }

    public function test_empty_aad_is_rejected_before_encryption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->cipher->encrypt('payload', self::TEST_ONLY_DATA_KEY, '');
    }
}
