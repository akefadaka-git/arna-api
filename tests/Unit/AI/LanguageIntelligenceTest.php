<?php

declare(strict_types=1);

namespace Tests\\Unit\\AI;

use InvalidArgumentException;
use LengthException;
use MaaleArna\\Arna\\Core\\AI\\Localization\\LanguageCatalog;
use MaaleArna\\Arna\\Core\\AI\\Localization\\UnicodeTextPolicy;
use PHPUnit\\Framework\\TestCase;

final class LanguageIntelligenceTest extends TestCase
{
    public function test_amharic_is_default_and_english_is_supported(): void
    {
        self::assertSame('am', LanguageCatalog::DEFAULT_LANGUAGE);
        self::assertTrue(LanguageCatalog::supports('am'));
        self::assertTrue(LanguageCatalog::supports('en'));
        self::assertFalse(LanguageCatalog::supports('fr'));
        self::assertSame('Ethi', LanguageCatalog::supported()['am']['script']);
    }

    public function test_model_dependent_language_capabilities_fail_closed(): void
    {
        foreach (LanguageCatalog::capabilities() as $capability) {
            self::assertFalse($capability['available']);
            self::assertSame('model_execution_disabled', $capability['reason']);
        }
    }

    public function test_ethiopic_and_mixed_script_text_is_preserved_byte_for_byte(): void
    {
        $text = "ማሌ ዓርና — ARNA ፲፪, 2026\nአክሲዮን ማኅበር";
        self::assertSame($text, (new UnicodeTextPolicy())->preserve($text));
    }

    public function test_combining_marks_and_punctuation_are_not_normalized(): void
    {
        $text = "አማርኛ፣ English — ።";
        self::assertSame($text, (new UnicodeTextPolicy())->preserve($text));
    }

    public function test_invalid_utf8_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new UnicodeTextPolicy())->preserve("\xC3\x28");
    }

    public function test_nul_bytes_are_rejected_without_rewriting_other_text(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new UnicodeTextPolicy())->preserve("አማ\0ርኛ");
    }

    public function test_character_limit_is_not_a_token_estimate(): void
    {
        $this->expectException(LengthException::class);
        (new UnicodeTextPolicy(3))->preserve('አማርኛ');
    }
}
