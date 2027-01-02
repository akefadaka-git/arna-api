<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use MaaleArna\Arna\Core\AI\Contracts\OcrWorkerContract;
use MaaleArna\Arna\Core\AI\Data\OcrExtractionRequest;
use MaaleArna\Arna\Core\AI\Data\OcrExtractionResult;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class UnavailableOcrWorker implements OcrWorkerContract
{
    public function extract(OcrExtractionRequest $request): OcrExtractionResult
    {
        throw new ServiceUnavailableHttpException(null, 'The isolated OCR worker is not configured; OCR execution is disabled.');
    }
}
