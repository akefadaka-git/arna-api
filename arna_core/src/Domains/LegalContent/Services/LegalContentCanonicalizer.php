<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\LegalContent\Services;

use Illuminate\Validation\ValidationException;

final class LegalContentCanonicalizer
{
    /**
     * Canonicalization v1 preserves UTF-8 code-point sequences (including
     * combining marks), trims titles/summaries, normalizes CRLF/CR to LF in
     * bodies, preserves body whitespace, and serializes locales in am/en order.
     *
     * @return array{locales:array<string,array<string,mixed>>,content_sha256:array<string,string>,manifest_sha256:string}
     */
    public static function canonicalize(array $input): array
    {
        $unsupportedLocales = array_values(array_diff(array_map('strval', array_keys($input)), ['am', 'en']));
        if ($unsupportedLocales !== []) {
            throw ValidationException::withMessages(['locales' => ['Only Amharic (am) and English (en) snapshots are supported.']]);
        }

        foreach (['am', 'en'] as $locale) {
            if (!isset($input[$locale]) || !is_array($input[$locale])
                || trim((string)($input[$locale]['title'] ?? '')) === ''
                || trim((string)($input[$locale]['body'] ?? '')) === '') {
                throw ValidationException::withMessages(['locales' => ['Both Amharic (am) and English (en) title/body snapshots are required.']]);
            }
        }

        $locales = [];
        $contentHashes = [];
        foreach (['am', 'en'] as $locale) {
            $snapshot = [
                'title' => trim((string)$input[$locale]['title']),
                'summary' => isset($input[$locale]['summary']) ? trim((string)$input[$locale]['summary']) : null,
                'body' => str_replace(["\r\n", "\r"], "\n", (string)$input[$locale]['body']),
                'format_version' => (string)($input[$locale]['format_version'] ?? 'plain-v1'),
            ];
            $locales[$locale] = $snapshot;
            $contentHashes[$locale] = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        $manifest = [
            'canonicalization' => 'arna-legal-json-v1',
            'locales' => $locales,
        ];

        return [
            'locales' => $locales,
            'content_sha256' => $contentHashes,
            'manifest_sha256' => hash('sha256', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
        ];
    }
}
