<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\AI\\Localization;

use InvalidArgumentException;
use LengthException;

/**
 * Validates AI text input without transliteration or Unicode normalization.
 *
 * The configured character ceiling is an input-safety limit, not a token
 * count, model context estimate, or billing calculation.
 */
final class UnicodeTextPolicy
{
    public function __construct(private readonly int $maxCharacters = 20000)
    {
        if ($maxCharacters < 1) {
            throw new InvalidArgumentException('The maximum character count must be positive.');
        }
    }

    public function preserve(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Text must be valid UTF-8.');
        }

        if (str_contains($text, "\0")) {
            throw new InvalidArgumentException('Text must not contain a NUL byte.');
        }

        if (mb_strlen($text, 'UTF-8') > $this->maxCharacters) {
            throw new LengthException('Text exceeds the configured character limit.');
        }

        // Deliberately return the original byte sequence: no normalization,
        // transliteration, punctuation replacement, or whitespace rewriting.
        return $text;
    }
}
