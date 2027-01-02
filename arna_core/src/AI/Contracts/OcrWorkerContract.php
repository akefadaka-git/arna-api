<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Contracts;

use MaaleArna\Arna\Core\AI\Data\OcrExtractionRequest;
use MaaleArna\Arna\Core\AI\Data\OcrExtractionResult;

interface OcrWorkerContract
{
    /**
     * Execute outside the API process. The worker must re-resolve the immutable
     * tenant/file/version reference using a scoped service identity; it must
     * never accept caller-supplied filesystem paths or arbitrary URLs.
     */
    public function extract(OcrExtractionRequest $request): OcrExtractionResult;
}
