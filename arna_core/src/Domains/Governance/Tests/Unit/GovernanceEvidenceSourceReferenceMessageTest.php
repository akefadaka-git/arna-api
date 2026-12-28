<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Tests\\Unit;

use InvalidArgumentException;
use MaaleArna\\Arna\\Core\\Domains\\Governance\\Services\\GovernanceEvidenceSourceReferenceMessage;
use PHPUnit\\Framework\\TestCase;

final class GovernanceEvidenceSourceReferenceMessageTest extends TestCase
{
    private GovernanceEvidenceSourceReferenceMessage $builder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builder = new GovernanceEvidenceSourceReferenceMessage();
    }

    public function test_published_framing_vector_is_byte_exact(): void
    {
        $message = $this->builder->frame(7, 'share_register', 'ABC-123');

        self::assertSame(
            '61726e613a656c656374696f6e3a65766964656e63652d736f757263652d7265663a7631'
            . '0000000137'
            . '0000000e73686172655f7265676973746572'
            . '000000074142432d313233',
            bin2hex($message),
        );
        self::assertSame(
            '536a49efaa0cf3398399f31bbf49b663aab89aa775c445241f4a02973d7a18ab',
            hash('sha256', $message),
        );
    }

    public function test_tenant_and_source_system_are_bound_into_the_message(): void
    {
        $base = $this->builder->frame(7, 'share_register', 'ABC-123');

        self::assertNotSame($base, $this->builder->frame(8, 'share_register', 'ABC-123'));
        self::assertNotSame($base, $this->builder->frame(7, 'holder_reference', 'ABC-123'));
    }

    public function test_length_prefixing_prevents_component_boundary_collisions(): void
    {
        self::assertNotSame(
            $this->builder->frame(7, 'share_register', 'ab'),
            $this->builder->frame(7, 'share_registe', 'rab'),
        );
    }

    public function test_reference_bytes_are_preserved_without_normalization(): void
    {
        $composed = $this->builder->frame(7, 'share_register', 'é');
        $decomposed = $this->builder->frame(7, 'share_register', "é");

        self::assertNotSame($composed, $decomposed);
    }

    public function test_invalid_tenant_source_code_and_reference_are_rejected(): void
    {
        $cases = [
            fn () => $this->builder->frame(0, 'share_register', 'ABC-123'),
            fn () => $this->builder->frame(-1, 'share_register', 'ABC-123'),
            fn () => $this->builder->frame(7, 'Share Register', 'ABC-123'),
            fn () => $this->builder->frame(7, 'share_register', ''),
            fn () => $this->builder->frame(7, 'share_register', "\xB1"),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Invalid source-reference framing input must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_same_inputs_produce_identical_framed_bytes(): void
    {
        self::assertSame(
            $this->builder->frame(7, 'share_register', 'ABC-123'),
            $this->builder->frame(7, 'share_register', 'ABC-123'),
        );
    }
}
