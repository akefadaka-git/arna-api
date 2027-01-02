<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Contracts;

use MaaleArna\Arna\Core\AI\Data\OcrExtractionRequest;
use MaaleArna\Arna\Core\AI\Data\OcrExtractionResult;

interface OcrWorkerContract
{
    /**
     * The API broker must re-resolve the immutable tenant/file/version reference
     * under its tenant scope and apply DocumentIngestionPolicy before transfer.
     * The isolated worker authenticates that broker with a signed, digest-bound
     * request and must never accept caller-supplied filesystem paths or URLs.
     */
    public function extract(OcrExtractionRequest $request): OcrExtractionResult;
}
