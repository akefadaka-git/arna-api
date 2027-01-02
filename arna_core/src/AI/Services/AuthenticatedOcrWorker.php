<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use MaaleArna\Arna\Core\AI\Contracts\OcrWorkerContract;
use MaaleArna\Arna\Core\AI\Data\OcrExtractionRequest;
use MaaleArna\Arna\Core\AI\Data\OcrExtractionResult;
use MaaleArna\Arna\Core\Domains\Documents\Services\DocumentIngestionPolicy;
use MaaleArna\Arna\Core\Domains\FileManagement\Models\File;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class AuthenticatedOcrWorker implements OcrWorkerContract
{
    private const PATH = '/v1/ocr/extract';

    public function extract(OcrExtractionRequest $request): OcrExtractionResult
    {
        if (! (bool) config('arna_ai.documents.ocr.worker_enabled', false)) {
            throw new ServiceUnavailableHttpException(null, 'OCR execution is disabled.');
        }

        $endpoint = rtrim((string) config('arna_ai.documents.ocr.endpoint', ''), '/');
        $secret = (string) config('arna_ai.documents.ocr.shared_secret', '');
        $parts = parse_url($endpoint);
        $scheme = is_array($parts) ? ($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        $hasCredentialsOrSuffix = is_array($parts)
            && (isset($parts['user']) || isset($parts['pass']) || isset($parts['query'])
                || isset($parts['fragment']) || (isset($parts['path']) && ! in_array($parts['path'], ['', '/'], true)));
        $localHttp = app()->environment(['local', 'testing']) && $scheme === 'http'
            && in_array($host, ['127.0.0.1', 'localhost'], true);
        if ($host === '' || $hasCredentialsOrSuffix || (! $localHttp && $scheme !== 'https')
            || strlen($secret) < 32) {
            throw new ServiceUnavailableHttpException(null, 'The isolated OCR worker endpoint or authentication key is not safely configured.');
        }

        // Re-resolve the source under the requested tenant and immutable version.
        $file = File::query()
            ->whereKey($request->fileId)
            ->where('tenant_id', $request->tenantId)
            ->where('version', $request->version)
            ->first();

        if (! $file) {
            throw new RuntimeException('The requested OCR source is not available in this tenant/version scope.');
        }

        $admission = app(DocumentIngestionPolicy::class)->inspect($file, $request->tenantId);
        if ($admission['extractor'] !== 'isolated_ocr' || $admission['mime_type'] !== $request->mimeType) {
            throw new RuntimeException('The OCR request does not match the admitted source file.');
        }

        $stream = Storage::disk($file->disk)->readStream($file->path);
        if (! is_resource($stream)) {
            throw new RuntimeException('The admitted OCR source could not be opened.');
        }

        try {
            $bytes = stream_get_contents($stream, $admission['size'] + 1);
        } finally {
            fclose($stream);
        }

        if (! is_string($bytes) || strlen($bytes) !== $admission['size']
            || strlen($bytes) > (int) config('arna_ai.documents.max_source_bytes', 26214400)) {
            throw new RuntimeException('The OCR source size changed or exceeds the admitted limit.');
        }

        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $digest = hash('sha256', $bytes);
        $languages = implode(',', $request->languages);
        $canonical = implode("\n", [
            'POST', self::PATH, $timestamp, $nonce, (string) $request->tenantId,
            (string) $request->fileId, (string) $request->version, $request->mimeType,
            $digest, $languages, (string) $request->maxPages, (string) $request->dpi,
            (string) $request->timeoutSeconds, $request->correlationId,
        ]);
        $signature = hash_hmac('sha256', $canonical, $secret);

        $response = Http::connectTimeout(5)
            ->timeout($request->timeoutSeconds + 10)
            ->withOptions(['allow_redirects' => false])
            ->withHeaders([
                'X-Arna-Timestamp' => $timestamp,
                'X-Arna-Nonce' => $nonce,
                'X-Arna-Tenant' => (string) $request->tenantId,
                'X-Arna-File' => (string) $request->fileId,
                'X-Arna-Version' => (string) $request->version,
                'X-Arna-Mime' => $request->mimeType,
                'X-Arna-SHA256' => $digest,
                'X-Arna-Languages' => $languages,
                'X-Arna-Max-Pages' => (string) $request->maxPages,
                'X-Arna-DPI' => (string) $request->dpi,
                'X-Arna-Timeout' => (string) $request->timeoutSeconds,
                'X-Arna-Correlation' => $request->correlationId,
                'X-Arna-Signature' => $signature,
            ])
            ->withBody($bytes, $request->mimeType)
            ->post($endpoint . self::PATH);

        if (! $response->successful()) {
            throw new RuntimeException('The isolated OCR worker rejected or failed the extraction request.');
        }

        $payload = $response->json();
        if (! is_array($payload) || ! isset($payload['text'], $payload['pages'], $payload['languages'], $payload['worker_version'])
            || ! is_string($payload['text']) || strlen($payload['text']) > 10485760
            || ! is_array($payload['pages']) || count($payload['pages']) > $request->maxPages
            || ! is_array($payload['languages']) || ! is_string($payload['worker_version'])) {
            throw new RuntimeException('The isolated OCR worker returned an invalid or oversized response envelope.');
        }

        return new OcrExtractionResult($payload['text'], $payload['pages'], $payload['languages'], $payload['worker_version']);
    }
}
