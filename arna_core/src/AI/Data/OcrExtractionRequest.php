<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Data;

use InvalidArgumentException;

final readonly class OcrExtractionRequest
{
    /** @param list<string> $languages */
    public function __construct(
        public int $fileId,
        public int $tenantId,
        public int $version,
        public string $mimeType,
        public string $correlationId,
        public array $languages = ['amh', 'eng'],
        public int $maxPages = 20,
        public int $dpi = 200,
        public int $timeoutSeconds = 45,
    ) {
        if ($fileId < 1 || $tenantId < 1 || $version < 1) {
            throw new InvalidArgumentException('OCR requires a persisted file, tenant, and immutable version reference.');
        }
        if (! in_array($mimeType, ['application/pdf', 'image/jpeg', 'image/png', 'image/tiff'], true)) {
            throw new InvalidArgumentException('The OCR worker accepts PDF and supported raster images only.');
        }
        if ($correlationId === '' || strlen($correlationId) > 128 || preg_match('/^[A-Za-z0-9._:-]+$/', $correlationId) !== 1) {
            throw new InvalidArgumentException('A bounded opaque OCR correlation identifier is required.');
        }
        if ($languages === [] || count($languages) > 2
            || array_diff($languages, ['amh', 'eng']) !== []
            || count(array_unique($languages)) !== count($languages)) {
            throw new InvalidArgumentException('OCR languages must be a unique non-empty subset of amh and eng.');
        }
        if ($maxPages < 1 || $maxPages > 20 || $dpi < 100 || $dpi > 300
            || $timeoutSeconds < 5 || $timeoutSeconds > 60) {
            throw new InvalidArgumentException('OCR page, resolution, or execution limits exceed the approved worker bounds.');
        }
    }
}
