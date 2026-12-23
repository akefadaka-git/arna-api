<?php

declare(strict_types=1);

namespace Tests\Unit;

use MaaleArna\Arna\Core\Domains\LegalContent\Services\LegalContentCanonicalizer;
use PHPUnit\Framework\TestCase;

final class LegalContentCanonicalizerTest extends TestCase
{
    private function sample(string $bodyAm = 'ሕጋዊ ይዘት', string $bodyEn = 'Legal content'): array
    {
        return [
            'am' => ['title' => '  ርዕስ  ', 'summary' => '  ማጠቃለያ ', 'body' => $bodyAm],
            'en' => ['title' => ' Title ', 'summary' => ' Summary ', 'body' => $bodyEn],
        ];
    }

    public function test_line_endings_are_canonicalized_and_locale_order_is_stable(): void
    {
        $a = $this->sample("መስመር 1\r\nመስመር 2", "Line 1\rLine 2");
        $b = $this->sample("መስመር 1\nመስመር 2", "Line 1\nLine 2");
        $reversed = ['en' => $b['en'], 'am' => $b['am']];

        self::assertSame(
            LegalContentCanonicalizer::canonicalize($a)['manifest_sha256'],
            LegalContentCanonicalizer::canonicalize($reversed)['manifest_sha256'],
        );
    }

    public function test_body_whitespace_is_preserved_and_affects_the_hash(): void
    {
        $normal = LegalContentCanonicalizer::canonicalize($this->sample('አንድ ሁለት'));
        $changed = LegalContentCanonicalizer::canonicalize($this->sample('አንድ  ሁለት'));

        self::assertNotSame($normal['manifest_sha256'], $changed['manifest_sha256']);
    }

    public function test_combining_code_points_are_preserved_without_implicit_unicode_rewriting(): void
    {
        $precomposed = LegalContentCanonicalizer::canonicalize($this->sample("é"));
        $decomposed = LegalContentCanonicalizer::canonicalize($this->sample("e\u{0301}"));

        self::assertNotSame($precomposed['manifest_sha256'], $decomposed['manifest_sha256']);
    }

    public function test_json_quotes_backslashes_and_amharic_are_stable(): void
    {
        $input = $this->sample('“ሕግ” \\\\ መረጃ', 'A "quoted" \\\\ path');
        $first = LegalContentCanonicalizer::canonicalize($input);
        $second = LegalContentCanonicalizer::canonicalize($input);

        self::assertSame($first['manifest_sha256'], $second['manifest_sha256']);
        self::assertSame(64, strlen($first['manifest_sha256']));
        self::assertSame(64, strlen($first['content_sha256']['am']));
        self::assertSame(64, strlen($first['content_sha256']['en']));
    }
}
