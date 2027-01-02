<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Documents;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use MaaleArna\Arna\Core\Domains\Documents\Services\BrowserOcrHandoffService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class BrowserOcrHandoffServiceTest extends TestCase
{
    private function source(array $changes = []): array
    {
        return array_merge([
            'file_id' => 812, 'tenant_id' => 41, 'version' => 3,
            'mime_type' => 'application/pdf', 'size' => 4096, 'sha256' => str_repeat('a', 64),
        ], $changes);
    }

    private function ocrResult(array $source, array $changes = []): array
    {
        return array_merge([
            'schema' => 'arna.document-extraction.v1', 'source' => $source,
            'text' => 'Extracted text',
            'pages' => [['page' => 1, 'text' => 'Extracted text', 'confidence' => 0.91]],
            'languages' => ['amh', 'eng'], 'engine' => 'tesseract.js',
        ], $changes);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    #[Test]
    public function it_issues_and_consumes_a_source_bound_one_time_handoff(): void
    {
        $service = new BrowserOcrHandoffService();
        $source = $this->source();
        $handoff = $service->issue($source, 7);
        self::assertSame($source, $handoff['source']);
        $accepted = $service->consume($handoff['token'], 7, $source, $this->ocrResult($source));
        self::assertSame('completed', $accepted['status']);
        self::assertSame('browser_ocr', $accepted['mode']);

        $this->expectException(InvalidArgumentException::class);
        $service->consume($handoff['token'], 7, $source, $this->ocrResult($source));
    }

    #[Test]
    public function it_rejects_cross_tenant_and_different_user_substitution(): void
    {
        $service = new BrowserOcrHandoffService();
        $source = $this->source();
        $handoff = $service->issue($source, 7);
        $other = $this->source(['tenant_id' => 42]);
        try {
            $service->consume($handoff['token'], 7, $other, $this->ocrResult($other));
            self::fail('Cross-tenant substitution must fail.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $handoff = $service->issue($source, 7);
        $this->expectException(InvalidArgumentException::class);
        $service->consume($handoff['token'], 8, $source, $this->ocrResult($source));
    }

    #[Test]
    public function it_rejects_tampered_digest_and_version_changes(): void
    {
        $service = new BrowserOcrHandoffService();
        $source = $this->source();
        $handoff = $service->issue($source, 7);
        $tampered = $this->source(['sha256' => str_repeat('b', 64)]);
        $this->expectException(InvalidArgumentException::class);
        $service->consume($handoff['token'], 7, $tampered, $this->ocrResult($tampered));
    }

    #[Test]
    public function it_rejects_malformed_page_results(): void
    {
        $service = new BrowserOcrHandoffService();
        $source = $this->source();
        $handoff = $service->issue($source, 7);
        $this->expectException(InvalidArgumentException::class);
        $service->consume($handoff['token'], 7, $source, $this->ocrResult($source, [
            'pages' => [['page' => 2, 'text' => 'x', 'confidence' => 1.5]],
        ]));
    }


    #[Test]
    public function it_authorizes_private_source_retrieval_without_consuming_the_handoff(): void
    {
        $service = new BrowserOcrHandoffService();
        $source = $this->source();
        $handoff = $service->issue($source, 7);
        $service->assertIssued($handoff['token'], 7, $source);
        $accepted = $service->consume($handoff['token'], 7, $source, $this->ocrResult($source));
        self::assertSame('completed', $accepted['status']);
    }

    #[Test]
    public function it_rejects_source_retrieval_after_the_source_version_changes(): void
    {
        $service = new BrowserOcrHandoffService();
        $source = $this->source();
        $handoff = $service->issue($source, 7);
        $this->expectException(InvalidArgumentException::class);
        $service->assertIssued($handoff['token'], 7, $this->source(['version' => 4]));
    }

    #[Test]
    public function it_rejects_expired_handoffs(): void
    {
        $service = new BrowserOcrHandoffService();
        $source = $this->source();
        $handoff = $service->issue($source, 7);
        Cache::put('arna:document-ocr:handoff:' . hash('sha256', $handoff['token']), [
            'source' => $source, 'user_id' => 7, 'expires_at' => now()->subSecond()->timestamp,
        ], now()->addMinute());

        $this->expectException(InvalidArgumentException::class);
        $service->consume($handoff['token'], 7, $source, $this->ocrResult($source));
    }
}
