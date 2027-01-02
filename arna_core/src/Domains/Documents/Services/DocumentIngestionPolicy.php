<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Documents\\Services;

use InvalidArgumentException;
use MaaleArna\\Arna\\Core\\Domains\\FileManagement\\Models\\File;

/**
 * Fail-closed admission policy for source files entering Document Intelligence.
 *
 * This policy validates canonical File Management metadata only. It does not
 * trust extensions as proof of file contents; format-specific extractors must
 * independently validate the binary container before parsing it.
 */
final class DocumentIngestionPolicy
{
    /** @var array<string, array{format:string,extractor:string}> */
    private const FORMATS = [
        'application/pdf' => ['format' => 'pdf', 'extractor' => 'isolated_ocr'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => [
            'format' => 'docx',
            'extractor' => 'native_document',
        ],
        'image/jpeg' => ['format' => 'image', 'extractor' => 'isolated_ocr'],
        'image/png' => ['format' => 'image', 'extractor' => 'isolated_ocr'],
        'image/tiff' => ['format' => 'image', 'extractor' => 'isolated_ocr'],
    ];

    /** @var array<string, list<string>> */
    private const EXTENSIONS = [
        'application/pdf' => ['pdf'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/tiff' => ['tif', 'tiff'],
    ];

    /**
     * @return array{file_id:int,tenant_id:int,version:int,format:string,extractor:string,mime_type:string,size:int}
     */
    public function inspect(File $file, int $tenantId): array
    {
        if ($tenantId < 1 || (int) $file->tenant_id !== $tenantId) {
            throw new InvalidArgumentException('The source file is outside the active tenant scope.');
        }

        if ((int) $file->getKey() < 1 || (int) $file->version < 1) {
            throw new InvalidArgumentException('A persisted source file version is required.');
        }

        if (! is_string($file->path) || trim($file->path) === ''
            || str_contains($file->path, "\0")
            || str_starts_with($file->path, '/')
            || preg_match('~(^|[\\\\/])\\.\\.([\\\\/]|$)~', $file->path) === 1) {
            throw new InvalidArgumentException('The source file storage path is invalid.');
        }

        $mime = strtolower(trim((string) $file->mime_type));
        $extension = strtolower(ltrim((string) $file->extension, '.'));
        $format = self::FORMATS[$mime] ?? null;

        if ($format === null || ! in_array($extension, self::EXTENSIONS[$mime], true)) {
            throw new InvalidArgumentException('The source file format is not supported or its metadata is inconsistent.');
        }

        $size = (int) $file->size;
        $maximum = max(1, (int) config('arna_ai.documents.max_source_bytes', 26214400));
        if ($size < 1 || $size > $maximum) {
            throw new InvalidArgumentException('The source file size is outside the permitted ingestion limit.');
        }

        if (! is_string($file->disk) || trim($file->disk) === '') {
            throw new InvalidArgumentException('The source file storage disk is missing.');
        }

        return [
            'file_id' => (int) $file->getKey(),
            'tenant_id' => $tenantId,
            'version' => (int) $file->version,
            'format' => $format['format'],
            'extractor' => $format['extractor'],
            'mime_type' => $mime,
            'size' => $size,
        ];
    }
}
