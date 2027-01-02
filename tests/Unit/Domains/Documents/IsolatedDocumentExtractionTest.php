<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Documents;

use InvalidArgumentException;
use MaaleArna\Arna\Core\AI\Data\OcrExtractionRequest;
use MaaleArna\Arna\Core\AI\Services\AuthenticatedOcrWorker;
use MaaleArna\Arna\Core\AI\Data\OcrExtractionResult;
use MaaleArna\Arna\Core\AI\Contracts\OcrWorkerContract;
use MaaleArna\Arna\Core\Domains\Documents\Services\DocxStructureExtractor;
use MaaleArna\Arna\Core\Domains\Documents\Services\PleskDocumentExtractionAdapter;
use MaaleArna\Arna\Core\Domains\FileManagement\Models\File;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tests\TestCase;
use ZipArchive;

final class IsolatedDocumentExtractionTest extends TestCase
{
    private function source(string $bytes, array $overrides = []): File
    {
        $path = 'tenant/41/source.docx';
        \Illuminate\Support\Facades\Storage::fake('documents');
        \Illuminate\Support\Facades\Storage::disk('documents')->put($path, $bytes);
        $file = new File(array_merge([
            'tenant_id' => 41, 'original_name' => 'source.docx', 'name' => 'stored-source',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'extension' => 'docx', 'size' => strlen($bytes), 'path' => $path, 'disk' => 'documents', 'version' => 1,
        ], $overrides));
        $file->setAttribute('id', 812);
        return $file;
    }

    private function package(string $documentXml, array $extra = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'arna-docx-test-');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('word/document.xml', $documentXml);
        foreach ($extra as $name => $content) $zip->addFromString($name, $content);
        $zip->close();
        $bytes = file_get_contents($path);
        unlink($path);
        return $bytes;
    }

    #[Test]
    public function it_extracts_paragraphs_headings_and_table_cells_from_a_valid_docx(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Annual report</w:t></w:r></w:p><w:p><w:r><w:t>First paragraph</w:t></w:r><w:r><w:tab/><w:t>continued</w:t></w:r></w:p><w:tbl><w:tr><w:tc><w:p><w:r><w:t>Revenue</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>120</w:t></w:r></w:p></w:tc></w:tr></w:tbl><w:sectPr/></w:body></w:document>';
        $result = app(DocxStructureExtractor::class)->extract($this->source($this->package($xml)), 41);
        self::assertSame('docx', $result['format']);
        self::assertSame("Annual report\nFirst paragraph\tcontinued\nRevenue\t120", $result['text']);
        self::assertSame('Heading1', $result['blocks'][0]['style']);
        self::assertSame(['Revenue', '120'], $result['blocks'][2]['rows'][0]);
        self::assertSame('table', $result['blocks'][2]['type']);
    }

    #[Test]
    public function it_rejects_non_zip_and_malformed_ooxml_sources(): void
    {
        $extractor = app(DocxStructureExtractor::class);
        try { $extractor->extract($this->source('not a zip file'), 41); self::fail('Invalid ZIP content must not be parsed.'); }
        catch (InvalidArgumentException) { self::assertTrue(true); }
        $badXml = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p>';
        $this->expectException(InvalidArgumentException::class);
        $extractor->extract($this->source($this->package($badXml)), 41);
    }

    #[Test]
    public function it_rejects_xml_dtds_and_unsafe_zip_entry_paths(): void
    {
        $extractor = app(DocxStructureExtractor::class);
        $dtd = '<!DOCTYPE x [<!ENTITY x SYSTEM "file:///etc/passwd">]><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>';
        try { $extractor->extract($this->source($this->package($dtd)), 41); self::fail('DTD-bearing XML must be rejected.'); }
        catch (InvalidArgumentException) { self::assertTrue(true); }
        $safe = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>';
        $this->expectException(InvalidArgumentException::class);
        $extractor->extract($this->source($this->package($safe, ['../escape.txt' => 'x'])), 41);
    }

    #[Test]
    public function it_rejects_cross_tenant_docx_extraction(): void
    {
        $xml = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>';
        $this->expectException(InvalidArgumentException::class);
        app(DocxStructureExtractor::class)->extract($this->source($this->package($xml)), 42);
    }

    #[Test]
    public function ocr_request_enforces_tenant_version_language_and_resource_bounds(): void
    {
        $request = new OcrExtractionRequest(812, 41, 3, 'application/pdf', 'req-123');
        self::assertSame(['amh', 'eng'], $request->languages);
        self::assertSame(20, $request->maxPages);
        $this->expectException(InvalidArgumentException::class);
        new OcrExtractionRequest(812, 41, 3, 'application/pdf', 'req-124', ['amh', 'fra']);
    }

    #[Test]
    public function ocr_worker_is_fail_closed_when_runtime_is_not_enabled(): void
    {
        config(['arna_ai.documents.ocr.worker_enabled' => false]);
        $worker = app(OcrWorkerContract::class);
        $request = new OcrExtractionRequest(812, 41, 3, 'image/png', 'req-125');
        $this->expectException(ServiceUnavailableHttpException::class);
        $worker->extract($request);
    }

    #[Test]
    public function authenticated_worker_rejects_non_tls_endpoints_before_source_lookup(): void
    {
        config([
            'arna_ai.documents.ocr.worker_enabled' => true,
            'arna_ai.documents.ocr.endpoint' => 'http://ocr.internal',
            'arna_ai.documents.ocr.shared_secret' => str_repeat('s', 40),
        ]);
        $request = new OcrExtractionRequest(812, 41, 3, 'application/pdf', 'req-126');
        $this->expectException(ServiceUnavailableHttpException::class);
        (new AuthenticatedOcrWorker())->extract($request);
    }

    #[Test]
    public function ocr_result_rejects_invalid_confidence_and_unsupported_languages(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new OcrExtractionResult('text', [['page' => 1, 'text' => 'x', 'confidence' => 1.2]], ['amh'], 'worker-1');
    }

    #[Test]
    public function plesk_adapter_extracts_docx_in_php_and_binds_the_source_digest(): void
    {
        $xml = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Amharic document</w:t></w:r></w:p></w:body></w:document>';
        $bytes = $this->package($xml);
        $result = app(PleskDocumentExtractionAdapter::class)->extract($this->source($bytes), 41);

        self::assertSame('completed', $result['status']);
        self::assertSame('php_native', $result['mode']);
        self::assertSame(hash('sha256', $bytes), $result['source']['sha256']);
        self::assertSame(812, $result['source']['file_id']);
        self::assertSame(41, $result['source']['tenant_id']);
        self::assertSame('Amharic document', $result['text']);
    }

    #[Test]
    public function plesk_adapter_returns_a_bounded_browser_ocr_handoff_for_pdf(): void
    {
        $bytes = "%PDF-1.7\n% test fixture";
        $file = $this->source($bytes, [
            'original_name' => 'source.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
        ]);
        $result = app(PleskDocumentExtractionAdapter::class)->extract($file, 41);

        self::assertSame('browser_ocr_required', $result['status']);
        self::assertSame('browser', $result['mode']);
        self::assertSame(hash('sha256', $bytes), $result['source']['sha256']);
        self::assertSame(['amh', 'eng'], $result['browser']['languages']);
        self::assertSame(20, $result['browser']['max_pages']);
        self::assertSame(200, $result['browser']['dpi']);
        self::assertSame('arna.document-extraction.v1', $result['browser']['result_schema']);
    }

    #[Test]
    public function plesk_adapter_rejects_storage_bytes_that_differ_from_admitted_metadata(): void
    {
        $bytes = "%PDF-1.7\n% test fixture";
        $file = $this->source($bytes, [
            'original_name' => 'source.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size' => strlen($bytes) + 1,
        ]);

        $this->expectException(InvalidArgumentException::class);
        app(PleskDocumentExtractionAdapter::class)->extract($file, 41);
    }

}
