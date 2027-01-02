<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use MaaleArna\Arna\Core\AI\Contracts\OcrWorkerContract;
use MaaleArna\Arna\Core\AI\Data\OcrExtractionRequest;
use MaaleArna\Arna\Core\AI\Data\OcrExtractionResult;
use RuntimeException;

final class UnavailableOcrWorker implements OcrWorkerContract
{
    public function extract(OcrExtractionRequest $request): OcrExtractionResult
    {
        throw new RuntimeException('The isolated OCR worker is not provisioned; OCR execution is disabled.');
    }
}
