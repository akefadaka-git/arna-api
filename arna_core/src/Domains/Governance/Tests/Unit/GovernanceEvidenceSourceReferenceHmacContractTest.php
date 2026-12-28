<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Tests\\Unit;

use MaaleArna\\Arna\\Core\\Domains\\Governance\\Services\\GovernanceEvidenceSourceReferenceMessage;
use PHPUnit\\Framework\\TestCase;

/**
 * Vault-independent normative HMAC contract vectors.
 *
 * These fixed keys are public test fixtures only. This suite does not add
 * application-side key custody or implement a production HMAC provider.
 */
final class GovernanceEvidenceSourceReferenceHmacContractTest extends TestCase
{
    private const TEST_KEY_V1 = 'ARNA-A3.6-TEST-ONLY-HMAC-KEY-v1';
    private const TEST_KEY_V2 = 'ARNA-A3.6-TEST-ONLY-HMAC-KEY-v2';
    private const TEST_PURPOSE_KEY = 'ARNA-A3.6-TEST-ONLY-PURPOSE-KEY';

    private GovernanceEvidenceSourceReferenceMessage $messages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->messages = new GovernanceEvidenceSourceReferenceMessage();
    }

    public function test_published_hmac_sha256_contract_vector_is_exact(): void
    {
        $message = $this->messages->frame(7, 'share_register', 'ABC-123');
        $token = hash_hmac('sha256', $message, self::TEST_KEY_V1);

        self::assertSame(
            'a2176dffa5166ce9cfed41277b2cd86ee682ea70c6de40e4ca04468af13a0e14',
            $token,
        );
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $token);
    }

    public function test_same_tenant_purpose_key_and_reference_are_deterministic(): void
    {
        $first = hash_hmac(
            'sha256',
            $this->messages->frame(7, 'share_register', 'ABC-123'),
            self::TEST_KEY_V1,
        );
        $second = hash_hmac(
            'sha256',
            $this->messages->frame(7, 'share_register', 'ABC-123'),
            self::TEST_KEY_V1,
        );

        self::assertSame($first, $second);
    }

    public function test_tenant_binding_changes_the_hmac_token(): void
    {
        $tenantSeven = hash_hmac(
            'sha256',
            $this->messages->frame(7, 'share_register', 'ABC-123'),
            self::TEST_KEY_V1,
        );
        $tenantEight = hash_hmac(
            'sha256',
            $this->messages->frame(8, 'share_register', 'ABC-123'),
            self::TEST_KEY_V1,
        );

        self::assertSame(
            'd3ea743f17f076c8c5ad16e8486f003785ec559de27eb9660e4cd6248d00aee4',
            $tenantEight,
        );
        self::assertNotSame($tenantSeven, $tenantEight);
    }

    public function test_source_system_and_purpose_key_separation_change_tokens(): void
    {
        $baseMessage = $this->messages->frame(7, 'share_register', 'ABC-123');
        $otherSourceMessage = $this->messages->frame(7, 'holder_reference', 'ABC-123');

        $base = hash_hmac('sha256', $baseMessage, self::TEST_KEY_V1);
        $otherSource = hash_hmac('sha256', $otherSourceMessage, self::TEST_KEY_V1);
        $otherPurposeKey = hash_hmac('sha256', $baseMessage, self::TEST_PURPOSE_KEY);

        self::assertSame(
            '81e05b82163fe3a60b0f248993315bd4688b0223dd72f765603e975279938825',
            $otherSource,
        );
        self::assertSame(
            '0ee77e99fe9f91914132c90faa287062e1db165499963c78c439736f866575f5',
            $otherPurposeKey,
        );
        self::assertNotSame($base, $otherSource);
        self::assertNotSame($base, $otherPurposeKey);
    }

    public function test_key_rotation_changes_new_token_and_keeps_version_label_explicit(): void
    {
        $message = $this->messages->frame(7, 'share_register', 'ABC-123');
        $historical = [
            'key_version' => 'test-v1',
            'token' => hash_hmac('sha256', $message, self::TEST_KEY_V1),
        ];
        $current = [
            'key_version' => 'test-v2',
            'token' => hash_hmac('sha256', $message, self::TEST_KEY_V2),
        ];

        self::assertSame('test-v1', $historical['key_version']);
        self::assertSame(
            'cf1add0dff16a5d452da3929ab4146d7696329cdc5c1eeee2a2105057cd7818d',
            $current['token'],
        );
        self::assertNotSame($historical['token'], $current['token']);
        self::assertSame(
            $historical['token'],
            hash_hmac('sha256', $message, self::TEST_KEY_V1),
        );
    }

    public function test_token_comparison_uses_constant_time_primitive(): void
    {
        $expected = hash_hmac(
            'sha256',
            $this->messages->frame(7, 'share_register', 'ABC-123'),
            self::TEST_KEY_V1,
        );

        self::assertTrue(hash_equals($expected, $expected));
        self::assertFalse(hash_equals($expected, str_repeat('0', 64)));
    }

    public function test_invalid_source_reference_is_rejected_before_hmac_input_exists(): void
    {
        $this->expectException(\\InvalidArgumentException::class);
        $this->messages->frame(7, 'share_register', "\\xB1");
    }
}
