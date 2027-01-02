<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Documents;

use InvalidArgumentException;
use MaaleArna\Arna\Core\Domains\Documents\Services\DocumentIngestionPolicy;
use MaaleArna\Arna\Core\Domains\FileManagement\Models\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class DocumentIngestionPolicyTest extends TestCase
{
    private function source(array $overrides = []): File
    {
        $file = new File(array_merge([
            'tenant_id' => 41,
            'original_name' => 'source.docx',
            'name' => 'stored-source',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'extension' => 'docx',
            'size' => 4096,
            'path' => 'tenant/41/source.docx',
            'disk' => 'local',
            'version' => 3,
        ], $overrides));
        $file->setAttribute('id', 812);

        return $file;
    }

    #[Test]
    public function it_admits_a_tenant_scoped_docx_version_for_native_extraction(): void
    {
        $result = (new DocumentIngestionPolicy())->inspect($this->source(), 41);

        self::assertSame([
            'file_id' => 812,
            'tenant_id' => 41,
            'version' => 3,
            'format' => 'docx',
            'extractor' => 'native_document',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'size' => 4096,
        ], $result);
    }

    #[Test]
    public function it_routes_pdf_and_images_to_the_browser_ocr_boundary(): void
    {
        $policy = new DocumentIngestionPolicy();

        self::assertSame('browser_ocr', $policy->inspect($this->source([
            'original_name' => 'scan.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
        ]), 41)['extractor']);

        self::assertSame('browser_ocr', $policy->inspect($this->source([
            'original_name' => 'scan.png',
            'mime_type' => 'image/png',
            'extension' => 'png',
        ]), 41)['extractor']);
    }

    #[Test]
    public function it_rejects_cross_tenant_sources(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new DocumentIngestionPolicy())->inspect($this->source(['tenant_id' => 42]), 41);
    }

    #[Test]
    public function it_rejects_mime_and_extension_mismatches(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new DocumentIngestionPolicy())->inspect($this->source(['extension' => 'pdf']), 41);
    }

    #[Test]
    public function it_rejects_unsupported_and_empty_files(): void
    {
        $policy = new DocumentIngestionPolicy();

        try {
            $policy->inspect($this->source([
                'mime_type' => 'application/msword',
                'extension' => 'doc',
            ]), 41);
            self::fail('Legacy binary DOC must not be admitted by the DOCX extractor.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        try {
            $policy->inspect($this->source(['mime_type' => 'image/tiff', 'extension' => 'tiff']), 41);
            self::fail('TIFF must not be admitted until the browser runtime supports it.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $policy->inspect($this->source(['size' => 0]), 41);
    }

    #[Test]
    public function it_rejects_oversized_sources_using_the_configured_limit(): void
    {
        config(['arna_ai.documents.max_source_bytes' => 1024]);

        $this->expectException(InvalidArgumentException::class);
        (new DocumentIngestionPolicy())->inspect($this->source(['size' => 1025]), 41);
    }

    #[Test]
    public function it_rejects_traversal_paths_and_missing_storage_disks(): void
    {
        $policy = new DocumentIngestionPolicy();

        try {
            $policy->inspect($this->source(['path' => 'tenant/41/../../private']), 41);
            self::fail('Traversal paths must be rejected.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $policy->inspect($this->source(['disk' => '']), 41);
    }
}
