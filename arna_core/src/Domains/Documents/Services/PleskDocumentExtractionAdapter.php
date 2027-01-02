<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Documents\\Services;

use Illuminate\\Support\\Facades\\Storage;
use InvalidArgumentException;
use MaaleArna\\Arna\\Core\\Domains\\FileManagement\\Models\\File;
use RuntimeException;

/**
 * Plesk shared-hosting extraction boundary.
 *
 * DOCX is parsed in PHP. PDFs and raster images are handed to the browser OCR
 * runtime; no shell binaries, container, remote worker, or server-side OCR is
 * required. The browser result remains untrusted until the API revalidates the
 * tenant, immutable source version, and source digest.
 */
final class PleskDocumentExtractionAdapter
{
    private const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public function __construct(
        private readonly DocumentIngestionPolicy $policy,
        private readonly DocxStructureExtractor $docx,
    ) {}

    /** @return array<string, mixed> */
    public function extract(File $file, int $tenantId): array
    {
        $admission = $this->policy->inspect($file, $tenantId);
        $digest = $this->digest($file, $admission['size']);

        $source = [
            'file_id' => $admission['file_id'],
            'tenant_id' => $admission['tenant_id'],
            'version' => $admission['version'],
            'mime_type' => $admission['mime_type'],
            'size' => $admission['size'],
            'sha256' => $digest,
        ];

        if ($admission['format'] === 'docx' && $admission['mime_type'] === self::DOCX_MIME) {
            $result = $this->docx->extract($file, $tenantId);

            return [
                'status' => 'completed',
                'mode' => 'php_native',
                'source' => $source,
                'format' => $result['format'],
                'text' => $result['text'],
                'blocks' => $result['blocks'],
                'language_hint' => $result['language_hint'],
            ];
        }

        if ($admission['extractor'] !== 'browser_ocr') {
            throw new InvalidArgumentException('No Plesk-compatible extractor is registered for this source format.');
        }

        return [
            'status' => 'browser_ocr_required',
            'mode' => 'browser',
            'source' => $source,
            'browser' => [
                'languages' => config('arna_ai.documents.languages', ['amh', 'eng']),
                'max_pages' => 20,
                'dpi' => 200,
                'max_source_bytes' => (int) config('arna_ai.documents.max_source_bytes', 26214400),
                'result_schema' => 'arna.document-extraction.v1',
            ],
        ];
    }

    private function digest(File $file, int $expectedBytes): string
    {
        $stream = Storage::disk($file->disk)->readStream($file->path);
        if (! is_resource($stream)) {
            throw new RuntimeException('The admitted document could not be opened from private storage.');
        }

        $context = hash_init('sha256');
        $bytes = 0;
        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 1048576);
                if ($chunk === false) {
                    throw new RuntimeException('The private document stream could not be read.');
                }
                $bytes += strlen($chunk);
                if ($bytes > $expectedBytes || $bytes > (int) config('arna_ai.documents.max_source_bytes', 26214400)) {
                    throw new InvalidArgumentException('The document exceeded its admitted byte limit while hashing.');
                }
                if ($chunk !== '') {
                    hash_update($context, $chunk);
                }
            }
        } finally {
            fclose($stream);
        }

        if ($bytes !== $expectedBytes) {
            throw new InvalidArgumentException('The private document byte count no longer matches its immutable metadata.');
        }

        return hash_final($context);
    }
}
