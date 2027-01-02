<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Documents\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class BrowserOcrHandoffService
{
    private const TTL_SECONDS = 180;
    private const MAX_TEXT_BYTES = 2097152;
    private const MAX_PAGES = 20;

    /** @param array{file_id:int,tenant_id:int,version:int,mime_type:string,size:int,sha256:string} $source */
    public function issue(array $source, int $userId): array
    {
        $this->assertSource($source);
        if ($userId < 1) {
            throw new InvalidArgumentException('An authenticated user is required for browser OCR.');
        }

        $token = Str::random(64);
        $expiresAt = now()->addSeconds(self::TTL_SECONDS);
        Cache::put($this->key($token), [
            'source' => $source, 'user_id' => $userId, 'expires_at' => $expiresAt->timestamp,
        ], $expiresAt);

        return [
            'token' => $token, 'expires_at' => $expiresAt->toIso8601String(),
            'source' => $source, 'schema' => 'arna.document-extraction.v1',
        ];
    }

    /** @param array<string,mixed> $currentSource @param array<string,mixed> $result */
    public function consume(string $token, int $userId, array $currentSource, array $result): array
    {
        if ($token === '' || strlen($token) > 128 || $userId < 1) {
            throw new InvalidArgumentException('The browser OCR handoff is invalid.');
        }
        $this->assertSource($currentSource);
        $this->assertResult($result, $currentSource);

        // Pull consumes the bearer token once; the cache key stores only its hash.
        $handoff = Cache::pull($this->key($token));
        if (! is_array($handoff) || ! isset($handoff['source'], $handoff['user_id'], $handoff['expires_at'])) {
            throw new InvalidArgumentException('The browser OCR handoff is expired, unknown, or already used.');
        }

        $expected = hash('sha256', json_encode($handoff['source'], JSON_THROW_ON_ERROR));
        $actual = hash('sha256', json_encode($currentSource, JSON_THROW_ON_ERROR));
        if ((int) $handoff['expires_at'] < now()->timestamp
            || (int) $handoff['user_id'] !== $userId
            || ! hash_equals($expected, $actual)) {
            throw new InvalidArgumentException('The browser OCR handoff does not match the authenticated source.');
        }

        return [
            'status' => 'completed', 'mode' => 'browser_ocr', 'source' => $currentSource,
            'text' => $result['text'], 'pages' => $result['pages'],
            'languages' => $result['languages'], 'engine' => $result['engine'],
        ];
    }

    private function assertSource(array $source): void
    {
        foreach (['file_id', 'tenant_id', 'version', 'size'] as $field) {
            if (! isset($source[$field]) || ! is_int($source[$field]) || $source[$field] < 1) {
                throw new InvalidArgumentException('The browser OCR source identity is invalid.');
            }
        }
        if (! isset($source['mime_type']) || ! in_array($source['mime_type'], [
            'application/pdf', 'image/jpeg', 'image/png', 'image/tiff',
        ], true) || ! isset($source['sha256']) || preg_match('/^[a-f0-9]{64}$/', $source['sha256']) !== 1) {
            throw new InvalidArgumentException('The browser OCR source format or digest is invalid.');
        }
    }

    private function assertResult(array $result, array $source): void
    {
        if (($result['schema'] ?? null) !== 'arna.document-extraction.v1'
            || ($result['source'] ?? null) !== $source
            || ! is_string($result['text'] ?? null)
            || strlen($result['text']) > self::MAX_TEXT_BYTES
            || ! is_array($result['pages'] ?? null)
            || count($result['pages']) > self::MAX_PAGES
            || ! is_array($result['languages'] ?? null)
            || $result['languages'] === []
            || array_diff($result['languages'], ['amh', 'eng']) !== []
            || ! is_string($result['engine'] ?? null)
            || $result['engine'] === '' || strlen($result['engine']) > 64) {
            throw new InvalidArgumentException('The browser OCR result does not satisfy the result contract.');
        }

        $previousPage = 0;
        foreach ($result['pages'] as $page) {
            if (! is_array($page) || ! is_int($page['page'] ?? null)
                || $page['page'] <= $previousPage || $page['page'] > self::MAX_PAGES
                || ! is_string($page['text'] ?? null)
                || ! is_numeric($page['confidence'] ?? null)
                || (float) $page['confidence'] < 0 || (float) $page['confidence'] > 1) {
                throw new InvalidArgumentException('The browser OCR page result is malformed.');
            }
            $previousPage = $page['page'];
        }
    }

    private function key(string $token): string
    {
        return 'arna:document-ocr:handoff:' . hash('sha256', $token);
    }
}
