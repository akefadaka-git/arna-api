<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\AI\\Localization;

/**
 * Deterministic language metadata and capability availability for ARNA AI.
 *
 * This catalogue does not perform language identification, translation,
 * transliteration, OCR, speech, or model inference.
 */
final class LanguageCatalog
{
    public const DEFAULT_LANGUAGE = 'am';

    /**
     * @return array<string, array{label: string, script: string, direction: string}>
     */
    public static function supported(): array
    {
        return [
            'am' => [
                'label' => 'አማርኛ',
                'script' => 'Ethi',
                'direction' => 'ltr',
            ],
            'en' => [
                'label' => 'English',
                'script' => 'Latn',
                'direction' => 'ltr',
            ],
        ];
    }

    public static function supports(string $language): bool
    {
        return array_key_exists($language, self::supported());
    }

    /**
     * Model-dependent operations remain unavailable while the A3.4
     * execution and provider gates are closed.
     *
     * @return array<string, array{available: bool, reason: string}>
     */
    public static function capabilities(): array
    {
        return [
            'language_identification' => ['available' => false, 'reason' => 'model_execution_disabled'],
            'translation' => ['available' => false, 'reason' => 'model_execution_disabled'],
            'transliteration' => ['available' => false, 'reason' => 'model_execution_disabled'],
            'ocr' => ['available' => false, 'reason' => 'model_execution_disabled'],
            'speech' => ['available' => false, 'reason' => 'model_execution_disabled'],
            'summarization' => ['available' => false, 'reason' => 'model_execution_disabled'],
        ];
    }
}
